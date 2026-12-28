<?php

declare(strict_types=1);

namespace Crosswind\WordPress;

/** Persist verified Cloud CSS on the WordPress host before advancing delivery. */
final class ManagedDelivery
{
  private const MAX_CSS_BYTES = 1048576;
  private const SEQUENCE = 'crosswind_managed_sequence';

  public function __construct(
    private readonly string $site,
    private readonly string $assetBase,
    private readonly string $secret,
  ) {}

  public function register(): void
  {
    add_action('rest_api_init', function (): void {
      register_rest_route('crosswind', '/catalog/delivery/(?P<release>[a-zA-Z0-9][a-zA-Z0-9_-]{0,95})', [
        [
          'methods' => 'GET',
          'callback' => $this->read(...),
          'permission_callback' => $this->authorized(...),
        ],
        [
          'methods' => 'POST',
          'callback' => $this->publish(...),
          'permission_callback' => $this->authorized(...),
        ],
      ]);
    });
  }

  public function authorized(\WP_REST_Request $request): bool
  {
    return strlen($this->secret) >= 32 && hash_equals($this->secret, (string) $request->get_header('X-Crosswind-Token'));
  }

  public function read(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
  {
    global $wpdb;
    $key = $this->manifestKey($request->get_url_params()['release']);
    // Read both values in one database snapshot and bypass the option cache.
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)",
      self::SEQUENCE,
      $key,
    ), OBJECT_K);
    $sequence = $rows[self::SEQUENCE]->option_value ?? '';
    if (!ctype_digit($sequence)) return new \WP_Error('crosswind_sequence_unavailable', 'The CMS revision is unavailable.', ['status' => 503]);
    $manifest = json_decode($rows[$key]->option_value ?? '', true);
    $response = rest_ensure_response([
      'revision' => 'managed-' . $sequence,
      'manifest' => $manifest,
      'assetBase' => $this->assetDirectory()['url'],
    ]);
    $response->header('Cache-Control', 'no-store');
    return $response;
  }

  public function publish(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
  {
    $release = $request->get_url_params()['release'];
    if (strlen($request->get_body()) > 4096) {
      return new \WP_Error('crosswind_publication_too_large', 'The CSS publication is too large.', ['status' => 413]);
    }
    $manifest = $request->get_json_params();
    $hash = $manifest['hash'] ?? '';
    $bytes = $manifest['bytes'] ?? 0;
    $revision = $manifest['contentRevision'] ?? '';
    if (($manifest['version'] ?? null) !== 1 || ($manifest['site'] ?? '') !== $this->site
      || ($manifest['release'] ?? '') !== $release
      || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
      || !is_int($bytes) || $bytes < 1 || $bytes > self::MAX_CSS_BYTES
      || !is_int($manifest['publication'] ?? null) || $manifest['publication'] < 1
      || !is_int($manifest['generation'] ?? null) || $manifest['generation'] < 1
      || !is_string($revision) || !preg_match('/^managed-[1-9][0-9]{0,15}$/D', $revision)
      || ($manifest['cssUrl'] ?? '') !== "{$this->assetBase}/{$release}/{$hash}.css") {
      return new \WP_Error('invalid_crosswind_publication', 'Invalid Crosswind publication.', ['status' => 400]);
    }

    $directory = $this->assetDirectory()['path'] . '/' . $release;
    $file = $directory . '/' . $hash . '.css';
    if (!is_file($file) || filesize($file) !== $bytes || hash_file('sha256', $file) !== $hash) {
      $response = wp_remote_get($manifest['cssUrl'], [
        'timeout' => 5,
        'redirection' => 0,
        'limit_response_size' => $bytes + 1,
      ]);
      $css = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);
      if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
        || !preg_match('/^text\/css(?:\s*;|$)/i', (string) wp_remote_retrieve_header($response, 'content-type'))
        || strlen($css) !== $bytes || hash('sha256', $css) !== $hash) {
        return new \WP_Error('crosswind_css_unavailable', 'The CSS could not be verified.', ['status' => 503]);
      }
      if (!wp_mkdir_p($directory) || !$this->writeAsset($file, $css)) {
        return new \WP_Error('crosswind_mirror_unavailable', 'The CSS could not be stored.', ['status' => 503]);
      }
    }

    // Confirm the bytes are reachable through the public web server before updating the pointer.
    $publicUrl = $this->assetDirectory()['url'] . "/{$release}/{$hash}.css";
    $response = wp_remote_get($publicUrl, [
      'timeout' => 5,
      'redirection' => 0,
      'limit_response_size' => $bytes + 1,
    ]);
    $public = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
      || !preg_match('/^text\/css(?:\s*;|$)/i', (string) wp_remote_retrieve_header($response, 'content-type'))
      || strlen($public) !== $bytes || hash('sha256', $public) !== $hash) {
      return new \WP_Error('crosswind_mirror_unavailable', 'The public CSS copy could not be verified.', ['status' => 503]);
    }

    global $wpdb;
    $key = $this->manifestKey($release);
    $manifestJson = wp_json_encode($manifest);
    // MySQL serializes writes to the option row. Older callbacks may finish downloading last.
    $saved = $wpdb->query($wpdb->prepare(
      "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')
       ON DUPLICATE KEY UPDATE option_value = IF(
         CAST(JSON_UNQUOTE(JSON_EXTRACT(option_value, '$.publication')) AS UNSIGNED) < %d,
         %s, option_value)",
      $key,
      $manifestJson,
      $manifest['publication'],
      $manifestJson,
    ));
    if ($saved === false) return new \WP_Error('crosswind_pointer_unavailable', 'The CSS pointer could not be saved.', ['status' => 503]);
    return $this->read($request);
  }

  private function assetDirectory(): array
  {
    $uploads = wp_get_upload_dir();
    return ['path' => $uploads['basedir'] . '/crosswind-managed', 'url' => $uploads['baseurl'] . '/crosswind-managed'];
  }

  private function manifestKey(string $release): string
  {
    return 'crosswind_delivery_' . hash('sha256', $release);
  }

  private function writeAsset(string $file, string $css): bool
  {
    $temporary = dirname($file) . '/.crosswind-' . bin2hex(random_bytes(16));
    try {
      return file_put_contents($temporary, $css, LOCK_EX) === strlen($css)
        && chmod($temporary, 0644) && rename($temporary, $file);
    } finally {
      if (is_file($temporary)) unlink($temporary);
    }
  }
}

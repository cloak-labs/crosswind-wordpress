<?php

declare(strict_types=1);

namespace Crosswind\WordPress;

/**
 * Explicitly registered content inventory + save notification for a CSS worker.
 * No hooks or endpoints are installed unless register() is called on this site.
 */
class Catalog
{
  private string $workerUrl = '';
  private string $token = '';
  private ?array $postTypes = null;
  private bool $dirty = false;
  private bool $registered = false;
  private string $site = '';
  private bool $publishing = false;
  /** Explicit managed pull delivery. Credentials belong in server environment settings. */
  private ?array $managed = null;
  private int $notificationTimeout = 30;
  /** @var null|callable(object): array */
  private $blocks = null;
  private const RETRY_HOOK = 'crosswind_catalog_retry';
  private const OUTBOX_KEY = 'crosswind_catalog_pending';

  public function site(string $site): self
  {
    $this->assertConfigurable();
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$/D', $site)) throw new \InvalidArgumentException('Invalid catalog site identifier.');
    $this->site = $site;
    return $this;
  }

  /** Opt in to durable manifests and publication-before-ISR coordination. */
  public function publishing(bool $enabled = true): self { $this->assertConfigurable(); $this->publishing = $enabled; return $this; }

  public static function make(): static { return new static(); }

  public function workerUrl(string $url): self
  {
    $this->assertConfigurable();
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
      || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
      || parse_url($url, PHP_URL_FRAGMENT) !== null) {
      throw new \InvalidArgumentException('An absolute HTTP worker URL is required.');
    }
    $this->workerUrl = $url;
    return $this;
  }

  public function token(string $token): self { $this->assertConfigurable(); $this->token = $token; return $this; }
  public function managed(string $apiUrl, string $org, string $environment, string $contentToken, string $expectedHomeUrl, bool $allowLocalHttp = false): self
  {
    $this->assertConfigurable();
    foreach ([$org, $environment] as $identifier) {
      if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,95}$/D', $identifier)) throw new \InvalidArgumentException('Invalid managed scope.');
    }
    if ($this->site === '' || !preg_match('/^cw_[a-f0-9]{32}\.[A-Za-z0-9_-]{43}$/D', $contentToken)) throw new \InvalidArgumentException('Set the site and a scoped content credential first.');
    foreach ([$apiUrl, $expectedHomeUrl] as $url) {
      $localHttp = $allowLocalHttp && function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local'
        && parse_url($url, PHP_URL_SCHEME) === 'http' && parse_url($url, PHP_URL_HOST) === '127.0.0.1';
      if (!filter_var($url, FILTER_VALIDATE_URL) || (parse_url($url, PHP_URL_SCHEME) !== 'https' && !$localHttp)
        || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
        || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) {
        throw new \InvalidArgumentException('Managed URLs require HTTPS, or explicitly enabled local HTTP on 127.0.0.1, without credentials or query parameters.');
      }
    }
    $this->workerUrl(rtrim($apiUrl, '/') . '/v1/orgs/' . $org . '/sites/' . $this->site . '/environments/' . $environment . '/events');
    $this->managed = ['token' => $contentToken, 'home' => rtrim($expectedHomeUrl, '/')];
    $this->notificationTimeout = 5;
    return $this;
  }
  /** A queued service acknowledges quickly; legacy synchronous compilers can retain 30 seconds. */
  public function notificationTimeout(int $seconds): self
  {
    $this->assertConfigurable();
    if ($seconds < 1 || $seconds > 30) throw new \InvalidArgumentException('Notification timeout must be 1–30 seconds.');
    $this->notificationTimeout = $seconds;
    return $this;
  }
  public function postTypes(array $types): self { $this->assertConfigurable(); $this->postTypes = $types; return $this; }

  /** Receives a post and returns its blocks. The default is parse_blocks(). */
  public function blockParser(callable $parser): self
  {
    $this->assertConfigurable();
    $this->blocks = $parser;
    return $this;
  }

  public function authorized(?string $token): bool
  {
    return $this->token !== '' && $token !== null && hash_equals($this->token, $token);
  }

  public function register(): self
  {
    if ($this->managed !== null) {
      $this->assertManagedSite();
      if (strlen($this->token) < 32) throw new \LogicException('Use a separate catalog read secret of at least 32 characters.');
      add_option('crosswind_managed_sequence', '1', '', false);
    }
    if ($this->workerUrl === '' || $this->token === '') {
      throw new \LogicException('Configure a worker URL and token before registering the content style catalog.');
    }
    if ($this->publishing && $this->site === '') throw new \LogicException('Publishing requires a site identifier.');
    if ($this->registered) return $this;
    $this->registered = true;
    add_action('rest_api_init', function (): void {
      register_rest_route('crosswind', '/catalog', [
        'methods' => 'GET',
        'callback' => fn($request) => rest_ensure_response($this->snapshot(
          filter_var($request->get_param('include_unpublished'), FILTER_VALIDATE_BOOL),
        )),
        'permission_callback' => fn($request) => $this->authorized($request->get_header('X-Crosswind-Token')),
      ]);
      if ($this->publishing) {
        register_rest_route('crosswind', '/catalog/invalidate', [
          'methods' => 'POST',
          'callback' => fn($request) => $this->invalidate($request->get_json_params() ?? []),
          'permission_callback' => fn($request) => $this->authorized($request->get_header('X-Crosswind-Token')),
        ]);
        register_rest_route('crosswind', '/catalog/manifest', [
          [
            'methods' => 'GET',
            'callback' => fn($request) => $this->manifest((string) $request->get_param('release')),
            'permission_callback' => fn($request) => $this->authorized($request->get_header('X-Crosswind-Token')),
          ],
          [
            'methods' => 'POST',
            'callback' => fn($request) => $this->publish($request->get_json_params() ?? []),
            'permission_callback' => fn($request) => $this->authorized($request->get_header('X-Crosswind-Token')),
          ],
        ]);
      }
    });
    if ($this->publishing) {
      // The worker invalidates the frontend only after the new CSS and manifest
      // are available. Native on-save ISR would race the CSS build.
      add_filter('cloakwp/decoupled/revalidate_on_save', '__return_false');
    }
    add_action('wp_after_insert_post', [$this, 'changed'], 100, 1);
    add_action('deleted_post', [$this, 'changed'], 100, 1);
    // ACF and REST meta updates have completed by shutdown. Coalesce repeated saves.
    add_action('acf/save_post', [$this, 'changed'], 100, 1);
    add_action('shutdown', [$this, 'notify'], 20);
    add_action(self::RETRY_HOOK, [$this, 'retry']);
    return $this;
  }

  public function changed(mixed $postId): void
  {
    if (!is_numeric($postId) || wp_is_post_revision((int) $postId) || wp_is_post_autosave((int) $postId)) return;
    if ($this->managed !== null) $this->advanceManagedSequence();
    $this->dirty = true;
    if ($this->publishing) update_option('crosswind_content_revision', bin2hex(random_bytes(16)), false);
    // Keep a site-scoped outbox until the service durably accepts the event.
    update_option(self::OUTBOX_KEY, bin2hex(random_bytes(16)), false);
    if (!wp_next_scheduled(self::RETRY_HOOK)) wp_schedule_single_event(time() + 60, self::RETRY_HOOK);
  }

  /** Bulk database copies do not run post-save hooks. The caller queues publication. */
  public function invalidate(array $input): mixed
  {
    $operation = $input['operation'] ?? '';
    if (!$this->publishing || ($input['site'] ?? null) !== $this->site
      || ($input['siteId'] ?? null) !== get_current_blog_id()
      || !is_string($operation) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $operation)) {
      return new \WP_Error('invalid_publication', 'Invalid content publication scope.', ['status' => 400]);
    }
    // Repeated delivery must not supersede a build started by the same operation.
    // An editor save still advances the revision and takes precedence on retry.
    if (get_option('crosswind_bulk_operation', '') !== $operation) {
      $revision = bin2hex(random_bytes(16));
      update_option('crosswind_content_revision', $revision, false);
      if (get_option('crosswind_content_revision') !== $revision) {
        return new \WP_Error('publication_not_saved', 'The content revision could not be saved.', ['status' => 500]);
      }
      update_option('crosswind_bulk_operation', $operation, false);
    }
    $response = rest_ensure_response([
      'ok' => true, 'site' => $this->site, 'siteId' => get_current_blog_id(),
      'contentRevision' => (string) get_option('crosswind_content_revision'),
    ]);
    $response->header('Cache-Control', 'no-store');
    return $response;
  }

  public function snapshot(bool $includeUnpublished = false): array
  {
    if ($this->managed !== null) {
      $this->assertManagedSite();
      if ($includeUnpublished) throw new \LogicException('Managed catalogs export published content only.');
    }
    $sourceSequence = $this->managed !== null ? $this->managedSequence() : null;
    // Capture the revision before reading content. A concurrent save must not
    // label an older inventory with the newer revision and pass publication checks.
    $revision = (string) get_option('crosswind_content_revision', 'initial');
    $types = $this->postTypes ?? array_values(array_unique([
      ...array_values(get_post_types(['public' => true])),
      ...($includeUnpublished ? ['wp_block', 'template-partial'] : []),
    ]));
    $types = array_values(array_diff($types, ['attachment']));
    $parse = $this->blocks ?? static fn (object $post): array => parse_blocks($post->post_content);
    $documents = [];
    // The parser expands referenced reusable blocks. Unreferenced patterns have
    // no public route; only development/editor previews need those as roots.
    $statuses = $includeUnpublished ? ['publish', 'draft', 'pending', 'future', 'private'] : ['publish'];
    foreach (get_posts(['post_type' => $types, 'post_status' => $statuses, 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']) as $post) {
      if (!has_blocks($post->post_content)) continue;
      $documents[] = ['id' => $post->ID, 'type' => $post->post_type, 'blocks' => $parse($post)];
    }
    $uploads = wp_upload_dir();
    $publicRoot = rtrim(dirname(ABSPATH), '/');
    $snapshot = [
      'version' => 1,
      'siteId' => get_current_blog_id(),
      'site' => $this->site,
      'contentRevision' => $revision,
      'publishing' => $this->publishing,
      'documents' => $documents,
      'uploads' => ['path' => ltrim(substr($uploads['basedir'], strlen($publicRoot)), '/'), 'url' => $uploads['baseurl']],
    ];
    if ($sourceSequence !== null) {
      if ($sourceSequence !== $this->managedSequence()) throw new \RuntimeException('Content changed during snapshot collection. Retry.');
      $snapshot['sourceSequence'] = $sourceSequence;
      $snapshot['contentRevision'] = 'managed-' . $sourceSequence;
    }
    return $snapshot;
  }

  public function manifest(string $release): mixed
  {
    if (!$this->validIdentifier($release)) return new \WP_Error('invalid_release', 'Invalid CSS release.', ['status' => 400]);
    $manifest = get_option($this->manifestKey($release), null);
    if (!is_array($manifest)) return new \WP_Error('missing_styles', 'This frontend release has no published CSS.', ['status' => 404]);
    $response = rest_ensure_response($manifest);
    $response->header('Cache-Control', 'no-store');
    return $response;
  }

  public function publish(array $manifest): mixed
  {
    $release = $manifest['release'] ?? '';
    $url = $manifest['cssUrl'] ?? '';
    if (!$this->publishing || ($manifest['version'] ?? null) !== 1 || ($manifest['site'] ?? null) !== $this->site
      || !is_string($release) || !$this->validIdentifier($release)
      || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
      || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
      || parse_url($url, PHP_URL_FRAGMENT) !== null
      || !is_string($manifest['hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $manifest['hash'])
      || !is_int($manifest['bytes'] ?? null) || $manifest['bytes'] < 0
      || !is_int($manifest['gzipBytes'] ?? null) || $manifest['gzipBytes'] < 0) {
      return new \WP_Error('invalid_styles', 'Invalid CSS publication.', ['status' => 400]);
    }
    if (($manifest['contentRevision'] ?? '') !== (string) get_option('crosswind_content_revision', 'initial')) {
      return new \WP_Error('stale_styles', 'Content changed during compilation. Fetch the inventory and retry.', ['status' => 409]);
    }
    // Feature data, scoped to this multisite blog and frontend release; no
    // credentials, storage configuration, or source code are persisted here.
    $key = $this->manifestKey($release);
    update_option($key, $manifest, false);
    if (get_option($key) !== $manifest) return new \WP_Error('style_storage_failed', 'The CSS manifest could not be persisted.', ['status' => 500]);
    return rest_ensure_response(['ok' => true]);
  }

  private function validIdentifier(string $value): bool { return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$/D', $value); }
  private function manifestKey(string $release): string { return 'crosswind_manifest_' . hash('sha256', $release); }
  private function assertConfigurable(): void
  {
    if ($this->registered) throw new \LogicException('A registered content style catalog cannot be reconfigured.');
  }

  public function notify(): void
  {
    if (!$this->dirty) return;
    $this->dirty = false;
    $pending = get_option(self::OUTBOX_KEY, false);
    if ($this->managed !== null) {
      $this->assertManagedSite();
      $headers = ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->managed['token']];
      $body = ['sequence' => $this->managedSequence()];
    } else {
      $headers = ['Content-Type' => 'application/json', 'X-Crosswind-Token' => $this->token];
      $body = ['version' => 1, 'siteId' => get_current_blog_id(), 'event' => 'content-changed'];
    }
    $response = wp_remote_post($this->workerUrl, [
      'timeout' => $this->notificationTimeout,
      'redirection' => 0,
      'headers' => $headers,
      // Fetch the inventory in a REST request, where ACF's block formatters are
      // registered. Admin and WP-CLI save contexts do not have the same parser.
      'body' => wp_json_encode($body),
    ]);
    $accepted = !is_wp_error($response)
      && in_array(wp_remote_retrieve_response_code($response), [200, 202], true)
      && ($this->managed !== null
        ? is_int(json_decode(wp_remote_retrieve_body($response), true)['generation'] ?? null)
        : (json_decode(wp_remote_retrieve_body($response), true)['ok'] ?? false) === true);
    if (!$accepted) {
      error_log('Content style catalog worker failed; the previous stylesheet remains active.');
      if (!wp_next_scheduled(self::RETRY_HOOK)) wp_schedule_single_event(time() + 60, self::RETRY_HOOK);
    } elseif (is_string($pending)) {
      // Compare and delete in one database operation. get_option() can retain a
      // request-local cached value while another save replaces the outbox entry.
      global $wpdb;
      $wpdb->delete($wpdb->options, ['option_name' => self::OUTBOX_KEY, 'option_value' => $pending], ['%s', '%s']);
      wp_cache_delete(self::OUTBOX_KEY, 'options');
    }
  }

  public function retry(): void
  {
    if (get_option(self::OUTBOX_KEY, false) === false) return;
    $this->dirty = true;
    $this->notify();
  }

  private function assertManagedSite(): void
  {
    if ($this->managed !== null && rtrim(home_url(), '/') !== $this->managed['home']) {
      throw new \LogicException('Managed publishing is disabled: the CMS URL differs from its server-side binding. Check this environment after a database copy.');
    }
  }

  private function managedSequence(): int
  {
    // Read the database, not a request-local option cache, for concurrent saves.
    global $wpdb;
    $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'crosswind_managed_sequence'));
    if (!is_string($value) || !ctype_digit($value) || (float) $value < 1 || (float) $value > 9007199254740991) throw new \RuntimeException('Invalid managed source sequence. Restore or resync this source before publishing.');
    return (int) $value;
  }

  private function advanceManagedSequence(int $minimum = 1): void
  {
    $this->assertManagedSite();
    global $wpdb;
    $result = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS UNSIGNED) + 1, %d)", 'crosswind_managed_sequence', (string) $minimum, $minimum));
    wp_cache_delete('crosswind_managed_sequence', 'options');
    if ($result === false) throw new \RuntimeException('The managed source sequence could not be saved.');
  }

  /** After a database restore, choose a sequence above the cloud's accepted sequence. */
  public function resync(int $minimumSequence): void
  {
    if ($this->managed === null || $minimumSequence < 1 || $minimumSequence > 9007199254740990) throw new \InvalidArgumentException('A managed connection and valid minimum sequence are required.');
    $this->advanceManagedSequence($minimumSequence);
    $this->dirty = true;
    update_option(self::OUTBOX_KEY, bin2hex(random_bytes(16)), false);
    if (!wp_next_scheduled(self::RETRY_HOOK)) wp_schedule_single_event(time() + 60, self::RETRY_HOOK);
  }
}

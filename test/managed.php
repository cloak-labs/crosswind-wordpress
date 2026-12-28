<?php
declare(strict_types=1);
// Standalone contract checks; no real WordPress content or outbound requests.
require __DIR__ . '/../src/Catalog.php';
use Crosswind\WordPress\Catalog;
$options = []; $requests = []; $home = 'https://cms.example.com'; $hooks = [];
function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function home_url(): string { return $GLOBALS['home']; }
function wp_get_environment_type(): string { return $GLOBALS['environment'] ?? 'production'; }
function add_option($name, $value, ...$rest) { if (isset($GLOBALS['options'][$name])) return false; $GLOBALS['options'][$name] = $value; return true; }
function update_option($name, $value, ...$rest) { $GLOBALS['options'][$name] = $value; }
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function add_action(...$args) { $GLOBALS['hooks'][] = $args; }
function add_filter(...$args) { $GLOBALS['hooks'][] = $args; }
function wp_is_post_revision($id) { return false; }
function wp_is_post_autosave($id) { return false; }
function wp_next_scheduled($hook) { return false; }
function wp_schedule_single_event(...$args) {}
function get_post_types(...$args) { return ['page']; }
function get_posts(...$args) { return [(object) ['ID' => 1, 'post_type' => 'page', 'post_content' => '<!-- wp:paragraph -->']]; }
function has_blocks($content) { return true; }
function parse_blocks($content) { return [['blockName' => 'core/paragraph', 'attrs' => ['className' => 'p-8']]]; }
function get_current_blog_id() { return 7; }
function wp_upload_dir() { return ['basedir' => '/srv/public/uploads', 'baseurl' => 'https://cms.example.com/uploads']; }
function wp_cache_delete(...$args) {}
function wp_json_encode($value) { return json_encode($value); }
function wp_remote_post($url, $args) { $GLOBALS['requests'][] = [$url, $args]; return ['response' => ['code' => 202], 'body' => '{"generation":1}']; }
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($response) { return false; }
define('ABSPATH', '/srv/public/wp/');
$wpdb = new class {
  public string $options = 'wp_options';
  public function prepare($query, ...$args) { return [$query, $args]; }
  public function get_var($query) { return (string) ($GLOBALS['options'][$query[1][0]] ?? ''); }
  public function query($query) { [$sql, $args] = $query; $name = $args[0]; $GLOBALS['options'][$name] = (string) max((int) ($GLOBALS['options'][$name] ?? 0) + 1, $args[2]); return 1; }
  public function delete($table, $where, $formats) { if (($GLOBALS['options'][$where['option_name']] ?? null) === $where['option_value']) unset($GLOBALS['options'][$where['option_name']]); }
};
$contentToken = 'cw_' . str_repeat('a', 32) . '.' . str_repeat('b', 43);
foreach ([['production', 'http://127.0.0.1:4311', true], ['local', 'http://127.0.0.1:4311', false], ['local', 'http://example.com', true]] as [$environment, $url, $optIn]) {
  $GLOBALS['environment'] = $environment;
  try { Catalog::make()->site('example')->managed($url, 'org', 'staging', $contentToken, 'https://cms.example.com', $optIn); throw new RuntimeException('Insecure managed URL was accepted.'); }
  catch (InvalidArgumentException $expected) {}
}
$GLOBALS['environment'] = 'local';
Catalog::make()->site('example')->managed('http://127.0.0.1:4311', 'org', 'staging', $contentToken, 'http://127.0.0.1:8087', true);
$GLOBALS['environment'] = 'production';
$catalog = Catalog::make()->site('example')->token(str_repeat('r', 48))->managed('https://api.example.com', 'org', 'staging', $contentToken, $home)->register();
$first = $catalog->snapshot();
check($first['sourceSequence'] === 1 && $first['contentRevision'] === 'managed-1', 'Initial complete snapshot has a persistent sequence.');
check($first['documents'][0]['blocks'][0]['attrs']['className'] === 'p-8', 'Block inventory is preserved.');
$catalog->changed(1); $next = $catalog->snapshot();
check($next['sourceSequence'] === 2 && $next['contentRevision'] === 'managed-2', 'A save advances revision and sequence together.');
$catalog->notify();
[$url, $args] = $requests[0];
check($url === 'https://api.example.com/v1/orgs/org/sites/example/environments/staging/events', 'Managed event path is scoped.');
check($args['headers']['Authorization'] === 'Bearer ' . $contentToken && !isset($args['headers']['X-Crosswind-Token']), 'Content authority is separate from catalog reads.');
check($args['redirection'] === 0, 'Credentials cannot follow redirects.');
check(json_decode($args['body'], true)['sequence'] === 2, 'Event carries the persistent sequence.');
check(!isset($options['crosswind_catalog_pending']), 'Durable acceptance clears the matching outbox entry.');
$catalog->resync(100); check($catalog->snapshot()['sourceSequence'] === 100, 'Restore resync can advance above cloud state.');
$home = 'https://different.example.com';
try { $catalog->snapshot(); throw new RuntimeException('A changed site binding must fail.'); }
catch (LogicException $error) { check(str_contains($error->getMessage(), 'server-side binding'), 'Database-copy guard fails closed.'); }
check(!array_filter($hooks, fn($hook) => ($hook[0] ?? '') === 'cloakwp/decoupled/revalidate_on_save'), 'Managed connection does not disable existing revalidation.');
echo "WordPress managed adapter checks passed.\n";

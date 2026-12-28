# crosswind/wordpress

This package is the WordPress adapter for Crosswind.
The PHP namespace is `Crosswind\WordPress`.
Call `Catalog::make()` and then `register()` on the site that should publish CSS.
No route is added until you call `register()`.

Set a worker URL and a token before you register.
Set a site id when publishing is on.
`blockParser()` receives a post and returns its blocks.
The default parser is `parse_blocks()`.
Pass the CMS block parser when reusable blocks must match the frontend.

The REST namespace is `crosswind`.
The routes are `/catalog`, `/catalog/invalidate`, and `/catalog/manifest`.
Send the token in the `X-Crosswind-Token` header.
Option keys start with `crosswind_`.

```sh
composer require crosswind/wordpress
```

Apache-2.0. See [LICENSE](LICENSE). PHP 8.2 or newer.

## Managed service: explicit pull adapter

The cloud dashboard is CMS-neutral. Install this Composer library in your own
WordPress deployment and register it in your bootstrap:

```php
Crosswind\WordPress\Catalog::make()
  ->site('example')
  ->token(getenv('CROSSWIND_CATALOG_SECRET'))
  ->managed(
    getenv('CROSSWIND_API_URL'), 'agency', 'staging',
    getenv('CROSSWIND_CONTENT_TOKEN'), getenv('CROSSWIND_CMS_URL')
  )
  ->register();
```

Use a random catalog read secret of at least 32 characters. The content token is a
separate environment-scoped `content` credential. Store both and the exact CMS
home URL in server environment settings outside the copied WordPress database.
The expected CMS URL must match `home_url()`, including the multisite subsite path.
A changed binding disables the managed integration.

In Crosswind Settings, enroll the real `/wp-json/crosswind/catalog` URL, choose
`X-Crosswind-Token`, and supply the catalog read secret. Run
`crosswind doctor --check content` to check the complete snapshot without publishing.
Private/local endpoints cannot be pulled by the cloud. Upload a local sample via
the CLI instead; a sample is not a live CMS connection.

For a disposable local Cloud and WordPress installation on the same machine only,
pass `true` as the sixth argument to `managed(...)` and set WordPress's environment
type to `local`. This permits HTTP exclusively for `127.0.0.1` URLs. Real Cloud
and CMS environments still require HTTPS; never enable this for a deployed site.

The managed mode adds a site-local persistent sourceSequence and stable revision,
sends scoped Bearer `/events` requests after saves, and retains the outbox until
API acceptance. It disables HTTP redirects when sending credentials. Configure a
real cron runner for retry delivery; traffic-dependent WP-Cron can stall on idle
sites. Managed mode keeps the existing on-save revalidation behavior. Enable
`publishing(true)` only at your deliberate cutover when publication-before-ISR is
required; it disables CloakWP's competing on-save revalidation.

Supply `blockParser()` when the raw WordPress block inventory is not the shape
expected by your selector. Test custom/reusable blocks with your own integration.
Managed exports contain published content only. A check cannot infer selector
coverage from the CMS name.

Database restores can rewind source sequences. After verifying the target binding,
call `$catalog->resync($minimumSequence)` with a value above the cloud's current
accepted sequence, then let shutdown/retry send the event. This creates a fresh
complete revision; it does not rewind cloud state. Never copy production server
credentials into a development or staging environment.

Run `php test/managed.php` for standalone adapter contract checks.

# Upgrade guide

## From 3.0 to 3.1

No breaking changes. Adds the `esolution-email` notification channel (README "Notifications").

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.1 (pulled in by composer), PHP ^8.3, Laravel 12 or 13.

### Config

The `laravel_email` fallback is removed. A published `config/laravel_email.php` (pre-2.2 name) is no longer merged
into `esolution_email`; it throws `LegacyConfigException` on HTTP requests, in queue workers and in every other
artisan command (`route:cache`, `config:cache`, `migrate`, the package commands, ...) until it is gone. Maintenance commands (`package:discover`,
`vendor:publish`, `config:clear`, `cache:clear`, `optimize:clear`, `route:clear`, `about`, `list`, `help`,
`laravel-email:install`) only warn, so you can fix the app.

```diff
- config/laravel_email.php        (old key, merged on top until 2.x)
+ config/esolution_email.php      (move your values here, then delete laravel_email.php)
```
Also replace any `config('laravel_email...')` call in your app with `config('esolution_email...')`.

New optional key (default keeps today's behaviour):
```diff
  'routes' => [
+     'enabled' => true,          // false: the package registers no routes
      'prefix' => 'laravel-email',
      'middleware' => ['api', 'auth:api'],
      ...
  ],
```
URLs, route names (`laravel_email.*`), middleware, publish tags and env vars are unchanged.

### Responses (optional)

Unchanged by default. With `ELGIBOR_RESPONSE_ENVELOPE=true` the admin routes answer the laravel-support envelope:
```diff
- {"queued": 2}
+ {"status": 200, "message": "OK", "data": {"queued": 2}, "errors": null}
- {"current_page": 1, "data": [...], "first_page_url": "...", ..., "total": 1}
+ {"status": 200, "message": "OK", "data": [...], "errors": null, "meta": {"current_page": 1, "per_page": 50, "total": 1, "last_page": 1}}
- {"message": "Broadcast already started."}                                   (409)
+ {"status": 409, "message": "Broadcast already started.", "data": null, "errors": null}
```
Created templates/broadcasts/suppressions are `data` with status `201`; errors on admin routes (401, 403, 404,
422, 500) render as the envelope. The SendGrid webhook, the open pixel and the unsubscribe pages keep their
formats.

### Commands

New `php artisan laravel-email:install {--force}`: publishes `laravel-email-config`, lists the permissions and
next steps. Never migrates and never edits `.env`.

### Events / Tenancy

No changes (the package fires no events and has no tenant handling).

## From 2.1 to 2.2

- The config key and file are renamed `laravel_email` → `esolution_email` (`config/esolution_email.php`).
  `vendor:publish --tag=laravel-email-config` now writes `config/esolution_email.php`.
- **Deprecated, still works until 3.0**: an already published `config/laravel_email.php` is merged on top of
  `esolution_email` at boot (nested keys override; lists such as `routes.middleware` replace the default list),
  so nothing changes for existing apps. To migrate: rename your file to `config/esolution_email.php` and change any
  `config('laravel_email...')` calls in your app to `config('esolution_email...')`. Don't keep both files: the old one wins.
- If both `config/laravel_email.php` and `config/esolution_email.php` exist, a deprecation warning is logged once per boot.
- Route names (`laravel_email.track`, `laravel_email.unsubscribe`, ...), the URL prefix, publish tags and env vars are unchanged.

## From 2.0 to 2.1

- Run `php artisan migrate` (re-publish migrations if you publish them). The migration collapses duplicate
  recipients per broadcast (keeps the sent row, else the oldest; moves their events; the merged rows' tokens
  stay valid via `le_broadcast_recipient_token_aliases`, so unsubscribe/tracking links in sent emails keep working), then adds the unique
  index and the `status` / `error` columns. Already-sent rows get `status = sent`.
- `POST /broadcasts/{id}/recipients` returns `added` = rows actually inserted (duplicates are ignored, not updated).

## From 1.x to 2.0

- Requires PHP 8.2+ and Laravel 12 or 13.
- Run `php artisan migrate` (adds `le_email_events.sg_event_id` + unique index; re-publish migrations if you publish them).
- Admin routes now require authentication (`auth:api`) and the permissions above. Create them, or change
  `routes.middleware` / define Gates. To relax, publish the config and edit `routes.middleware`.
- The SendGrid webhook now requires a valid signature: set `SENDGRID_WEBHOOK_PUBLIC_KEY`.
- Unsubscribe links (`GET /u/{token}`, also in already-sent emails) now show a confirm page; the user clicks once more.
  Mail clients using `List-Unsubscribe-Post` still unsubscribe in one step.
- `POST /broadcasts` rejects reserved or malformed custom header names (422).
- `POST /broadcasts/{id}/start` returns `409` for a broadcast that is not `draft`.
- `SendGridDriver::send()` throws `RuntimeException` on failure instead of returning a null message id.
- Removed unused config keys `webhook.route`, `routes.track`, `routes.unsubscribe`; added `routes.*`,
  `permissions`, `webhook.*`, `max_recipients_per_request`, provider `timeout`/`connect_timeout`/`host`.
  Re-publish or merge your published config.

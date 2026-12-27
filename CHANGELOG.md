# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [3.1.0] - 2026-12-27

### Added
- Laravel notification channel `esolution-email` (`ESolution\LaravelEmail\Notifications\EmailChannel`): a notification's
  `toEsolutionEmail()` returns an `EmailMessage` that is sent through the package's SendGrid sender, so event webhooks and the
  suppression list apply. Suppressed addresses are skipped; invalid addresses and header injection are rejected with the same
  header rules as the broadcast API and stricter address validation (`email:rfc,filter`); array routes send one message
  per address. Every failure dispatches `NotificationFailed` with a code. Permanent ones (`EMAIL_INVALID_ADDRESS`,
  `EMAIL_INVALID_MESSAGE`, `EMAIL_HEADER_REJECTED`, `EMAIL_SEND_REJECTED` = other SendGrid 4xx / SDK input errors) are
  not thrown; transient ones (`EMAIL_SEND_FAILED` = 5xx, 429, 401/403, timeout/connection error) throw
  `EmailNotificationException` so the queue retries.
- `SendGridFake::assertNotificationSent()`, `assertNotificationNotSent()`, `notificationSends()`.

### Changed
- `SendGridDriver` rejections carry the HTTP status as the `RuntimeException` code (message unchanged).
- The broadcast API's header-name allow-list moved to `Support\HeaderGuard` (shared with the channel; same rules).

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30).
- Requires `elgibor-solution/laravel-support` ^1.1 and PHP ^8.3 (Laravel 12 or 13, unchanged).
- Removed the `laravel_email` config shim: a published `config/laravel_email.php` is no longer merged; it now throws
  `LegacyConfigException` (HTTP, queue workers, `route:cache`, `config:cache`, package commands) until its values are
  moved to `config/esolution_email.php` and the file is deleted. Maintenance commands (`package:discover`,
  `vendor:publish`, `config:clear`, `laravel-email:install`, ...) only warn.
- Routes register through laravel-support `PackageRoutes`: admin routes are `api()` routes (envelope errors when
  enabled), the SendGrid webhook, open pixel and unsubscribe routes are `webhooks()` routes (never enveloped).
  URLs, route names and middleware are unchanged.

### Added
- `routes.enabled` (default `true`): `false` registers no routes.
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`, laravel-support): admin API answers
  `{status, message, data, errors}` (+ `meta` on the two lists) and renders errors as the envelope. Off by default:
  responses are byte-identical to 2.4.0 (golden tests in `tests/Fixtures/legacy`).
- `php artisan laravel-email:install {--force}`: publishes `laravel-email-config` (keeps edited files unless
  `--force`), lists the permissions and next steps.
- PHPStan level 5 (+ baseline) via `composer analyse` and README headings lint in CI; CI runs PHP
  8.3/8.4 x Laravel 12/13; `.github/dependabot.yml`, `.github/CODEOWNERS`, `UPGRADE.md`.

## [2.4.0] - 2026-12-26

### Added
- `Testing\SendGridFake`: in-memory SendGrid transport for app tests (`fake()`, `failNext()`, `assertSent()`,
  `assertNotSent()`, `assertSentCount()`, `assertNothingSent()`); driver, job and persistence code still run.
- `Testing\SendGridWebhook`: builds ECDSA-signed SendGrid Event Webhook requests (`toRequest()`, `send($test)`).
- `SendGridFake::fake()` throws outside the `testing` environment; the active fake lives in the container, so
  `SendGridWebhook` without `fake()` in the current app throws instead of reusing an earlier test's key.
- Model factories for `EmailTemplate`, `Broadcast`, `BroadcastRecipient` (`Model::factory()`).
- `SendGridDriver` accepts an optional transport closure (second constructor argument; test seam, default unchanged).

## [2.3.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every route (request/response schemas, `x-permission` per admin route,
  SendGrid signature headers on the webhook), generated with dedoc/scramble via `composer openapi`;
  `composer openapi:check` fails on drift and runs in CI (PHP 8.4/Laravel 13 cell).
- PHPDoc summaries and Scramble attributes (`HeaderParameter`, `Response`) on controllers for the spec;
  attributes are inert at runtime (scramble is a dev dependency only).

### Removed
- Postman collection (`ESolution Laravel Email.postman_collection.json`); use `docs/openapi.json` (importable into Postman).

## [2.2.0] - 2026-12-26

### Fixed
- SendGrid webhook returned `500` (and SendGrid retried forever) on PostgreSQL when an event carried a
  `recipient_id` or `broadcast_id` whose row had been deleted (foreign-key violation). Such ids are now stored as
  `null`; the event is kept and the webhook answers `200`.

### Changed
- Config key/file renamed `laravel_email` → `esolution_email` (`config/esolution_email.php`); the
  `laravel-email-config` tag now publishes the new file. Package code reads only `esolution_email`.

### Deprecated
- Config key `laravel_email` / `config/laravel_email.php`: a published old file is still merged on top of
  `esolution_email` at boot (lists replace wholesale). Removed in 3.0; rename your file. See README "Upgrading to 2.2".
  If both files are published, a warning is logged once per boot (old file's values win).

## [2.1.1] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt` describing the package for developers and AI agents.
- README: quick start for the HTTP API, configuration and table reference, SendGrid webhook setup, testing in apps.

### Fixed
- README "Ekstensi Driver" said a custom driver only needs a `providers` entry; `MailManager` resolves only
  `sendgrid`, so a custom driver also needs a `MailManager` subclass overriding `resolve()`. Docs only.

## [2.1.0] - 2026-12-26

### Fixed
- A recipient could receive the same broadcast twice (duplicate rows, re-dispatched or overlapping jobs).
  New migration de-duplicates existing rows (merged rows' tokens stay valid for unsubscribe, tracking and
  webhooks via a new `le_broadcast_recipient_token_aliases` table; safe to re-run after a partial failure) and adds a unique `(broadcast_id, email)` index; recipients are
  inserted with insert-or-ignore; the send job atomically claims a recipient (`queued` -> `sending`) before sending.
- A transient send error left recipients unsent with no status. Jobs now retry (3 tries, backoff 60s/300s) and,
  when retries run out, mark the recipient `failed` with the error message.

### Added
- Recipient `status` (`queued|sending|sent|failed|skipped`) and `error` columns.
- `laravel-email:requeue-stuck {--minutes=60}` command to re-dispatch lost jobs; also lists recipients stuck in `sending` (not re-sent).

## [2.0.0] - 2026-12-25

### Security
- Admin routes require `auth:api` and per-route permissions (`Email.Templates.*`, `Email.Broadcasts.*`, `Email.Suppressions.*`).
- SendGrid event webhook verifies the ECDSA signature and timestamp before storing anything; fails closed without a key.
- Mass-send endpoints are rate limited; a broadcast can only be started once.
- Webhook events are de-duplicated by `sg_event_id` (new migration adds a unique column); SendGrid retries are no-ops.
- Broadcast custom headers: name allow-list, reserved addressing/content headers blocked, CR/LF rejected.
- Template `subject`/`from_name`/`from_email` and recipient `name`/`email` reject CR/LF (header injection).
- `GET /u/{token}` shows a confirm page; only `POST` unsubscribes (prefetch-safe).
- Recipient name/email are HTML-escaped when merged into the HTML body.
- Send jobs are never retried and skip already-sent recipients; SendGrid failures are no longer swallowed.
- SendGrid HTTP calls have connect/request timeouts.

### Added
- RFC 8058 one-click unsubscribe (`POST /u/{token}`, `List-Unsubscribe-Post` header).
- Configurable route prefix/middleware, permission names, recipients-per-request limit, SendGrid host.
- Testbench test suite, GitHub Actions CI.

### Fixed
- `provider_message_id` was never captured (headers read in the wrong format).
- `composer.json` license now matches LICENSE (Apache-2.0).

### Changed
- Requires PHP ^8.2 and Laravel ^12.0|^13.0.

# elgibor-solution/laravel-email

Broadcast email for Laravel over SendGrid: templates, queued per-recipient sends, signed event webhook,
open tracking, one-click unsubscribe and a global suppression list.

## Install

```bash
composer require elgibor-solution/laravel-email
php artisan laravel-email:install                            # optional; publishes config/esolution_email.php
php artisan migrate                                          # migrations are auto-loaded
php artisan queue:work                                       # sends run as queued jobs
```

- Provider `ESolution\LaravelEmail\LaravelEmailServiceProvider` is auto-discovered; it loads migrations, and routes unless `routes.enabled` is false.
- Requires `elgibor-solution/laravel-support` ^1.1 (`PackageRoutes`, `ApiResponse`, `LegacyConfig`, `InstallsPackage`).
- Publish tags: `laravel-email-config`, `laravel-email-migrations` (optional copies; migrations are auto-loaded).
- Env: `SENDGRID_API_KEY`, `SENDGRID_WEBHOOK_PUBLIC_KEY` (webhook rejects all without it), `MAIL_FROM_ADDRESS`,
  `MAIL_FROM_NAME`; optional `LAREMAIL_STRATEGY`, `LAREMAIL_DEFAULT`, `LAREMAIL_RPM`, `LAREMAIL_SEND_THROTTLE`,
  `SENDGRID_SANDBOX`, `SENDGRID_TIMEOUT`, `SENDGRID_CONNECT_TIMEOUT`, `SENDGRID_WEBHOOK_VERIFY`, `SENDGRID_WEBHOOK_TOLERANCE`.

## Public API

- `ESolution\LaravelEmail\Support\MailManager` (singleton): `driver(?string $name = null): MailDriver` — named provider or strategy pick.
  Only `driver => 'sendgrid'` is resolved; new drivers need a subclass overriding protected `resolve(string $name): MailDriver`.
- `ESolution\LaravelEmail\Contracts\MailDriver`: `send(array $message): array` — `$message` keys `from`, `to`, `subject`, `html`,
  `text`, `headers`, `custom_args`; returns `['provider_message_id' => ?string]`; throws on failure.
- `ESolution\LaravelEmail\Drivers\SendGridDriver` — SendGrid v3 via `sendgrid/sendgrid`; throws `RuntimeException` on non-2xx.
- Notification channel `esolution-email` (registered on `ChannelManager` via `extend`; the class name works too):
  `ESolution\LaravelEmail\Notifications\EmailChannel::send(object $notifiable, Notification $n): ?array`. The notification's
  `toEsolutionEmail($notifiable): EmailMessage` (`subject()`, `html()`, `text()`, `from($email, ?$name)`, `header($n, $v)`,
  `customArgs(array)`, `provider($key)`). Address: `routeNotificationFor('esolution-email')`, else the `mail` route. Validates
  addresses (`email:rfc,filter`, no CR/LF; array routes = one message per address, one bad address rejects all), content
  (html or text required), subject/names/header values (no CR/LF) and header names (`Support\HeaderGuard::allowedName`,
  shared with the broadcast API); skips suppressed addresses; sends via `MailManager::driver($message->provider)` with
  custom arg `notification` = class (overrides a user-supplied one). Returns `array<address, response>` or null. Every failure dispatches `NotificationFailed` (`data` code/message/exception/transient).
  Permanent (`EMAIL_INVALID_ADDRESS`, `EMAIL_INVALID_MESSAGE`, `EMAIL_HEADER_REJECTED` 422; `EMAIL_SEND_REJECTED` 502 = other
  SendGrid 4xx, unknown provider, any non-RuntimeException from the driver/SDK) are never thrown. Transient
  (`EMAIL_SEND_FAILED` 502 = 5xx/429/401/403/transport error) throw (after the remaining addresses are tried)
  `Notifications\EmailNotificationException` (`ApiException`, `transient()`) so the queue retries. `SendGridDriver`
  rejections carry the HTTP status as the exception code (0 = transport error).
- `ESolution\LaravelEmail\Jobs\SendEmailJob(int $broadcastId, int $recipientId)` — claims, renders and sends one recipient; 3 tries, backoff 60s/300s.
- Models (`ESolution\LaravelEmail\Models`): `EmailTemplate` (`le_email_templates`), `Broadcast` (`le_broadcasts`),
  `BroadcastRecipient` (`le_broadcast_recipients`, `idForToken(?string $token): ?int` resolves aliased tokens),
  `EmailEvent` (`le_email_events`), `Suppression` (`le_suppressions`).
- Command `laravel-email:requeue-stuck {--minutes=60}` — re-dispatches `queued` recipients of running broadcasts; lists, never re-sends, `sending` ones.
- Command `laravel-email:install {--force}` — publishes `laravel-email-config` (skips an existing file unless `--force`), prints permissions and next steps.
- Template placeholders: `{{name}}`, `{{email}}`, `{{unsubscribe_url}}` (HTML-escaped in html, raw in text), `{{tracking_pixel}}` (html only).

Routes (prefix `routes.prefix`, default `laravel-email`; full spec with request/response schemas in `docs/openapi.json`):

| Method | Path | Ability | Purpose |
|---|---|---|---|
| GET | `/templates` | `Email.Templates.View` | List templates (paginated 50) |
| POST | `/templates` | `Email.Templates.Create` | Create template |
| POST | `/broadcasts` | `Email.Broadcasts.Create` | Create draft broadcast |
| POST | `/broadcasts/{id}/recipients` | `Email.Broadcasts.Edit` | Add recipients (insert-or-ignore; throttled) |
| POST | `/broadcasts/{id}/start` | `Email.Broadcasts.Send` | Queue sends once (`409` if not draft; throttled) |
| GET | `/suppressions` | `Email.Suppressions.View` | List suppressions (`?q=` filter) |
| POST | `/suppressions` | `Email.Suppressions.Create` | Add/update suppression |
| DELETE | `/suppressions/{id}` | `Email.Suppressions.Delete` | Remove suppression |
| POST | `/webhook/sendgrid` | none (ECDSA signature) | SendGrid event webhook (`laravel_email.webhook.sendgrid`) |
| GET | `/t/{token}` | none (recipient token) | Open pixel (`laravel_email.track`) |
| GET | `/u/{token}` | none (recipient token) | Unsubscribe confirm page, no change (`laravel_email.unsubscribe.confirm`) |
| POST | `/u/{token}` | none (recipient token) | Unsubscribe, RFC 8058 one-click (`laravel_email.unsubscribe`) |

Admin routes are `PackageRoutes::api('esolution_email', ...)` with `routes.middleware` (`['api', 'auth:api']`); webhook
`PackageRoutes::webhooks()` with `routes.webhook_middleware` (`['api']`); pixel/unsubscribe `webhooks()` with
`routes.public_middleware` (`['api', 'throttle:120,1']`).

Responses: both envelope modes are supported and tested. `ELGIBOR_RESPONSE_ENVELOPE` off (default) = byte-identical
2.4.0 bodies (`tests/Fixtures/legacy/responses.json`, `LegacyResponsesTest`); on = `ApiResponse::success|created|paginated|error`
on the admin routes (old body -> `data`). Webhook, pixel and unsubscribe responses never change.

## Config

`config/esolution_email.php` (config key `esolution_email`). The old `laravel_email` key was removed in 3.0: if it is
set (a published `config/laravel_email.php`), boot raises `LegacyConfigException` (maintenance commands only warn).

| Key | Meaning |
|---|---|
| `strategy` | `round_robin` or `fixed` provider selection. |
| `default_provider` | Provider key for `fixed`. |
| `providers` | Named accounts: `driver`, `api_key`, `from_email`, `from_name`, `sandbox_mode`, `host`, `timeout`, `connect_timeout`. |
| `routes` | `enabled`, `prefix`, `middleware`, `send_throttle`, `webhook_middleware`, `public_middleware`. |
| `permissions` | Route key => ability name (renameable). |
| `webhook` | `sendgrid_public_key`, `verify`, `tolerance` (seconds). |
| `rate_limit_per_minute` | Delay spacing of send jobs on start. |
| `max_recipients_per_request` | Recipients per add call (1000). |
| `list_unsubscribe` | Add `List-Unsubscribe` / `List-Unsubscribe-Post` headers. |

## Permissions

From `config('esolution_email.permissions')`: `Email.Templates.View`, `Email.Templates.Create`, `Email.Broadcasts.Create`,
`Email.Broadcasts.Edit`, `Email.Broadcasts.Send`, `Email.Suppressions.View`, `Email.Suppressions.Create`,
`Email.Suppressions.Delete`. Routes check them as `can:<value>`.

## Events

The package fires no events of its own; the notification channel dispatches Laravel's `NotificationFailed`. Delivery state lives in `le_broadcast_recipients` (`status`, `sent_at`, `opened_at`,
`unsubscribed_at`, `bounced_at`, `provider_message_id`, `error`) and `le_email_events`.

SendGrid webhook: ECDSA P-256/SHA-256 signature over `timestamp . raw body` (headers
`X-Twilio-Email-Event-Webhook-Signature` / `-Timestamp`) and timestamp within `webhook.tolerance`, checked before
anything is stored; no key = reject all. Events are idempotent on `sg_event_id` (insert-or-ignore). Recipients are
matched by `recipient_token` custom arg (aliases included), else `recipient_id`. A `recipient_id`/`broadcast_id`
with no matching row is stored as `null` (no FK error, still `200`). `bounce`/`dropped` → suppression
`bounce` + `bounced_at`; `spamreport` → `spam` + `unsubscribed_at`; `unsubscribe` → `unsubscribe` + `unsubscribed_at`.

## Testing in apps

- `ESolution\LaravelEmail\Testing\SendGridFake::fake(array $overrides = []): static` swaps the `MailManager`
  singleton so SendGrid drivers use an in-memory transport (SDK curl, not Laravel Http, so `Http::fake` can't see it).
  Real driver/job/persistence code runs; success = `202` + `X-Message-Id`. Also sets a generated P-256
  `webhook.sendgrid_public_key` and `webhook.verify=true`. Testing env only (throws otherwise). The fake manager reads
  `esolution_email` config when first resolved after `fake()`; later config changes need `fake()` again or `$overrides`. `failNext(int|Throwable)` queues a rejection/transport error.
  Assertions: `assertSent(string $to, ?callable $fn)` (`$fn(array $v3Payload, string $provider)`), `assertNotSent`,
  `assertSentCount`, `assertNothingSent`; `sent()`. Notification channel: `assertNotificationSent(string $class, ?string $to = null)`,
  `assertNotificationNotSent(...)`, `notificationSends(string $class, ?string $to = null): list` (sends tagged with custom arg `notification`).
- `SendGridWebhook::{processed,delivered,deferred,bounce,dropped,open,click,spamreport,unsubscribe}(BroadcastRecipient|string, array $attrs = [])`
  or `::event($type, ...)`; `->add(...)`, `->signedAt(int)`, `->withInvalidSignature()`, `->unsigned()`,
  `->toRequest(): array{method,uri,body,headers}`, `->send($testCase): TestResponse`. Signs with the fake's key.
- Factories: `EmailTemplate::factory()`, `Broadcast::factory()`, `BroadcastRecipient::factory()` (queued, no faker).
- Example: `tests/Feature/TestingFakesTest.php`. Use `app()->call([$job, 'handle'])` for a single worker attempt;
  `dispatch_sync` also runs `failed()` on error.

## Invariants (do not break)

- A recipient is sent at most once per broadcast: unique `(broadcast_id, email)`, insert-or-ignore, atomic claim
  `queued` → `sending` in the job, atomic `draft` → `queued` on start.
- Webhook signature + timestamp verified before any write; events de-duplicated by `sg_event_id`; dangling ids never 500.
- `GET /u/{token}` never unsubscribes (prefetch-safe); only `POST` does.
- Header-bound fields (subject, from, recipient name/email, custom header values) reject CR/LF; reserved header names blocked.
- Recipient values are HTML-escaped in HTML bodies; template HTML is trusted input.
- Suppressed addresses are skipped (`skipped`) before sending.
- API key never logged or put in exception messages; SendGrid calls have timeouts.
- Tokens of merged duplicate recipients stay valid (`le_broadcast_recipient_token_aliases`).
- Both envelope modes: `ELGIBOR_RESPONSE_ENVELOPE` off = byte-identical legacy bodies (golden test); on = laravel-support envelope on admin routes only.
- Released migrations are immutable: new migration for schema changes, with rerun-safe guards (`hasTable`/`hasColumn`/`hasIndex`).

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Orchestra Testbench). Tests in `tests/Feature`.
- `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings, don't baseline them); `vendor/bin/esol-lint readme README.md`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13; openapi:check, analyse and README lint in the 8.4/13 cell.
- Golden fixtures: re-record only on purpose (`RECORD_LEGACY=1`, never in CI).
- CHANGELOG.md (Keep a Changelog) entry per release; SemVer; git tags without prefix (`2.1.0`).

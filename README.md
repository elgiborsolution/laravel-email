# ESolution Laravel Email

Package Laravel untuk broadcast email multi-provider (SendGrid-ready) dengan template, tracking event, **global suppression list**, dan optimasi deliverability.

## Install
```bash
composer require elgibor-solution/laravel-email
php artisan vendor:publish --tag=laravel-email-config
php artisan vendor:publish --tag=laravel-email-migrations
php artisan migrate
```
Tambahkan ENV:
```env
SENDGRID_API_KEY=SG_xxx
LAREMAIL_STRATEGY=round_robin
LAREMAIL_DEFAULT=sendgrid_1
LAREMAIL_RPM=600
SENDGRID_WEBHOOK_PUBLIC_KEY=MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE...   # Signed Event Webhook verification key
# optional
SENDGRID_TIMEOUT=30
SENDGRID_CONNECT_TIMEOUT=10
LAREMAIL_SEND_THROTTLE=10,1        # max calls/minute per user to the mass-send endpoints
SENDGRID_WEBHOOK_TOLERANCE=300     # max age (s) of the signed webhook timestamp
```
Jalankan queue:
```bash
php artisan queue:work
```

Migrations are also auto-loaded by the service provider, so publishing them is optional (publish only if you
want copies in your app). Publish tags: `laravel-email-config`, `laravel-email-migrations`.

## Quick start (HTTP API)

All admin calls go to `/laravel-email/...` with an authenticated user (`auth:api`) holding the permission
listed in the routes table below.

1. Create a template (`Email.Templates.Create`):

   ```http
   POST /laravel-email/templates
   {"name": "promo-dec", "subject": "Promo Desember", "html": "<p>Hi {{name}}</p>{{tracking_pixel}}<a href=\"{{unsubscribe_url}}\">Unsubscribe</a>", "text": "Hi {{name}}. Unsubscribe: {{unsubscribe_url}}", "from_email": "promo@example.com", "from_name": "Example"}
   ```

   `name` must be unique; `subject` required; `html`, `text`, `from_email`, `from_name` optional
   (`from_*` falls back to `mail.from.*`).

2. Create a draft broadcast (`Email.Broadcasts.Create`):

   ```http
   POST /laravel-email/broadcasts
   {"name": "Promo Desember", "template_id": 1, "provider_key": null, "headers": {"X-Campaign": "dec"}, "custom_args": {"campaign": "dec"}}
   ```

   `provider_key` picks a key from `providers` (null = strategy). `custom_args` are sent to SendGrid with each
   message, next to `broadcast_id`, `recipient_id` and `recipient_token` added by the package.

3. Add recipients (`Email.Broadcasts.Edit`, up to `max_recipients_per_request` per call; repeat for more):

   ```http
   POST /laravel-email/broadcasts/1/recipients
   {"recipients": [{"email": "a@example.com", "name": "A"}, {"email": "b@example.com"}]}
   ```

   Response `{"added": n}` counts rows actually inserted. Emails are lower-cased; duplicates are ignored.

4. Start (`Email.Broadcasts.Send`): `POST /laravel-email/broadcasts/1/start` → `{"queued": n}`. The broadcast
   moves `draft` → `queued` → `sending`; one `SendEmailJob` per recipient is dispatched, spaced by
   `60 / rate_limit_per_minute` seconds. A second call returns `409`.

Check progress in `le_broadcast_recipients.status` (`queued`, `sending`, `sent`, `failed`, `skipped`) and the
`sent_at`, `opened_at`, `unsubscribed_at`, `bounced_at`, `provider_message_id`, `error` columns. The package
has no read endpoint for broadcasts or recipients: query the models (`ESolution\LaravelEmail\Models\*`) directly.

## Configuration (`config/esolution_email.php`, key `esolution_email`)

| Key | Meaning |
|---|---|
| `strategy` | `round_robin` (rotate over `providers` per send, within a worker process) or `fixed` (`default_provider`). |
| `default_provider` | Provider key used by `fixed`. |
| `providers` | Named accounts: `driver` (`sendgrid`), `api_key`, `from_email`, `from_name`, `sandbox_mode`, optional `host`, `timeout`, `connect_timeout`. |
| `routes` | `prefix`, admin `middleware`, `send_throttle`, `webhook_middleware`, `public_middleware`. |
| `permissions` | Ability name per admin route (see table below). |
| `webhook` | `sendgrid_public_key`, `verify`, `tolerance`. |
| `rate_limit_per_minute` | Spacing of send jobs when a broadcast starts. |
| `max_recipients_per_request` | Max recipients per add-recipients call (default 1000). |
| `list_unsubscribe` | Add `List-Unsubscribe` + `List-Unsubscribe-Post` headers (default `true`). |

## Tables

| Table | Model | Content |
|---|---|---|
| `le_email_templates` | `EmailTemplate` | name, subject, html, text, from_email, from_name |
| `le_broadcasts` | `Broadcast` | name, template_id, provider_key, status, headers, custom_args |
| `le_broadcast_recipients` | `BroadcastRecipient` | one row per (broadcast, email): token, status, error, timestamps |
| `le_broadcast_recipient_token_aliases` | – | tokens of duplicate rows merged by the 2.1 migration |
| `le_email_events` | `EmailEvent` | raw SendGrid webhook events (unique `sg_event_id`) |
| `le_suppressions` | `Suppression` | email (unique), reason `unsubscribe` / `bounce` / `spam` / `manual` |

## SendGrid webhook setup

Point the SendGrid Event Webhook to `https://your-app/laravel-email/webhook/sendgrid`, enable *Signed Event
Webhook* and copy its verification key to `SENDGRID_WEBHOOK_PUBLIC_KEY`. Each event is stored in
`le_email_events`; events are matched to recipients through the `recipient_token` / `recipient_id` custom args.
A `recipient_id` / `broadcast_id` that no longer exists (row deleted) is stored as `null` and the webhook still
answers `200`, so SendGrid does not retry it.
`bounce`, `dropped`, `spamreport` and `unsubscribe` add the address to the suppression list and set
`bounced_at` / `unsubscribed_at` on the recipient. The package fires no Laravel events; read `le_email_events`
or the recipient columns.

## Fitur
- Multi-account provider (round-robin/fixed)
- Driver **SendGrid** (bisa ditambah driver baru via interface)
- Template dengan placeholder: `{{name}}`, `{{email}}`, `{{unsubscribe_url}}`, `{{tracking_pixel}}`
- Broadcast + throttling berdasarkan RPM
- Tracking event via webhook (open, bounce, unsubscribe, spamreport, dropped, ...)
- **Global suppression list** (unsubscribe/bounce/spam/manual)
- Auto `List-Unsubscribe` header + link unsubscribe per penerima

## Routes & permissions (prefix `/laravel-email`)

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`; paths use the default prefix).

Admin routes use `routes.middleware` (default `['api', 'auth:api']`) plus a `can:` permission check.
Permission names live in `config('esolution_email.permissions')` and can be renamed.

| Method & path | Permission | Allows |
|---|---|---|
| `GET /templates` | `Email.Templates.View` | list templates |
| `POST /templates` | `Email.Templates.Create` | create a template |
| `POST /broadcasts` | `Email.Broadcasts.Create` | create a draft broadcast |
| `POST /broadcasts/{id}/recipients` | `Email.Broadcasts.Edit` | add recipients (max 1000 per call, throttled) |
| `POST /broadcasts/{id}/start` | `Email.Broadcasts.Send` | queue the mass send (once per broadcast, throttled) |
| `GET /suppressions` | `Email.Suppressions.View` | list suppressions |
| `POST /suppressions` | `Email.Suppressions.Create` | add/update a suppression |
| `DELETE /suppressions/{id}` | `Email.Suppressions.Delete` | remove a suppression |
| `POST /webhook/sendgrid` | none: SendGrid ECDSA signature | event webhook |
| `GET /t/{token}` | none: random per-recipient token | 1x1 open pixel |
| `GET /u/{token}` | none: random per-recipient token | unsubscribe confirmation page (changes nothing) |
| `POST /u/{token}` | none: random per-recipient token | unsubscribe (confirm form and RFC 8058 one-click) |

Create the permissions (with elgibor-solution/laravel-authentication v2):

```bash
php artisan authentication:sync-permissions Email.Templates.View Email.Templates.Create \
  Email.Broadcasts.Create Email.Broadcasts.Edit Email.Broadcasts.Send \
  Email.Suppressions.View Email.Suppressions.Create Email.Suppressions.Delete
```

Apps without laravel-authentication must define Gates with these names.

## Security notes

- **Webhook**: enable *Signed Event Webhook* in SendGrid (Settings > Mail Settings > Event Webhook) and set
  `SENDGRID_WEBHOOK_PUBLIC_KEY`. Requests without a valid signature, or with a timestamp older than
  `webhook.tolerance`, get `401` before anything is stored. With no key configured the webhook rejects
  everything; `SENDGRID_WEBHOOK_VERIFY=false` disables verification (local development only).
  Events are de-duplicated by `sg_event_id`: a retried delivery stores nothing and changes nothing.
- **Mass send**: `start` needs `Email.Broadcasts.Send`, is rate limited (`routes.send_throttle`) and only
  works on a `draft` broadcast (repeat calls get `409`), so recipients are never queued twice.
- **No double delivery**: recipients are unique per broadcast (`broadcast_id`, `email`); adding an address twice is
  ignored. Each send job atomically claims its recipient (`status` `queued` -> `sending`), so duplicate jobs or
  overlapping workers send at most once.
- **Failures**: `SendEmailJob` retries 3 times (backoff 60s, 300s). Between attempts the recipient returns to
  `queued`; after the last attempt it is `failed` with the error message in `error`. Recipient `status` is one of
  `queued`, `sending`, `sent`, `failed`, `skipped` (suppressed). Note: a timeout after SendGrid accepted the
  request can lead to a retry delivering twice; set `$tries` lower in a subclass if that matters more than loss.
- **Lost jobs**: `php artisan laravel-email:requeue-stuck --minutes=60` re-dispatches recipients of running
  broadcasts still `queued` after N minutes (safe with pending jobs thanks to the claim). Rows stuck in `sending`
  longer than N minutes are listed but not re-sent (they may already be delivered); resolve them manually.
- **HTML escaping**: `{{name}}`, `{{email}}`, `{{unsubscribe_url}}` are HTML-escaped in the HTML body (plain-text
  body stays raw). Template HTML itself is trusted: only give `Email.Templates.Create` to trusted users.
- **Custom headers** on broadcasts: names must match `^[A-Za-z0-9-]+$`; addressing/content headers (`From`, `To`, `Cc`,
  `Bcc`, `Reply-To`, `Subject`, `Content-*`, `MIME-Version`, `Return-Path`, `Sender`, and `List-Unsubscribe*` while
  `list_unsubscribe` is on) are rejected case-insensitively; values must not contain CR/LF.
- **Header-bound fields** (template `subject`, `from_name`, `from_email`; recipient `name`, `email`) reject CR/LF (422).
- **Unsubscribe**: `GET` only shows a confirm page so link scanners cannot unsubscribe people; `POST` unsubscribes.
- Outbound SendGrid calls use connect/request timeouts (`providers.*.timeout`, `connect_timeout`).
  The API key is never logged or included in exception messages.

## Upgrading to 2.2

- The config key and file are renamed `laravel_email` → `esolution_email` (`config/esolution_email.php`).
  `vendor:publish --tag=laravel-email-config` now writes `config/esolution_email.php`.
- **Deprecated, still works until 3.0**: an already published `config/laravel_email.php` is merged on top of
  `esolution_email` at boot (nested keys override; lists such as `routes.middleware` replace the default list),
  so nothing changes for existing apps. To migrate: rename your file to `config/esolution_email.php` and change any
  `config('laravel_email...')` calls in your app to `config('esolution_email...')`. Don't keep both files: the old one wins.
- If both `config/laravel_email.php` and `config/esolution_email.php` exist, a deprecation warning is logged once per boot.
- Route names (`laravel_email.track`, `laravel_email.unsubscribe`, ...), the URL prefix, publish tags and env vars are unchanged.

## Upgrading to 2.1

- Run `php artisan migrate` (re-publish migrations if you publish them). The migration collapses duplicate
  recipients per broadcast (keeps the sent row, else the oldest; moves their events; the merged rows' tokens
  stay valid via `le_broadcast_recipient_token_aliases`, so unsubscribe/tracking links in sent emails keep working), then adds the unique
  index and the `status` / `error` columns. Already-sent rows get `status = sent`.
- `POST /broadcasts/{id}/recipients` returns `added` = rows actually inserted (duplicates are ignored, not updated).

## Upgrading to 2.0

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

## Testing

```bash
composer test
```

## Global Suppression List
- Tabel: `le_suppressions (email UNIQUE, reason ENUM)`
- Otomatis terisi dari webhook: `unsubscribe`, `bounce/dropped` → reason=bounce, `spamreport` → reason=spam
- Dicek sebelum pengiriman di `SendEmailJob` → email diskip jika ada di suppression list

## Tips Deliverability
- Setup SPF/DKIM, warm-up domain/IP, kirim ke segment engaged, gunakan custom tracking domain jika ada.
- Hindari spam trigger words, tambah plain-text version, dan pertahankan ratio teks/HTML yang sehat.

## Ekstensi Driver
`ESolution\LaravelEmail\Support\MailManager` only resolves `driver => 'sendgrid'` out of the box. To add a
provider, implement `ESolution\LaravelEmail\Contracts\MailDriver` (`send(array $message): array`, return
`['provider_message_id' => ?string]`, throw on failure), extend `MailManager` overriding the protected
`resolve(string $name): MailDriver`, bind your subclass as the `MailManager` singleton in your app's service
provider, and add the provider under `providers` in `config/esolution_email.php`.

`$message` contains `from` (`email`, `name`), `to` (list of `email`, `name`), `subject`, `html`, `text`,
`headers` and `custom_args`.

## Testing in your app

`ESolution\LaravelEmail\Testing\SendGridFake` replaces only the SendGrid HTTP call (the SDK uses its own curl
client, so `Http::fake()` cannot intercept it): the driver, `SendEmailJob` claim/retry and persistence all run.
Accepted sends return a real-shaped `202` with an `X-Message-Id`, stored as `provider_message_id`.
`fake()` also configures a generated P-256 webhook key, so `SendGridWebhook` builds correctly signed
Event Webhook requests. Factories: `EmailTemplate::factory()`, `Broadcast::factory()`, `BroadcastRecipient::factory()`.

```php
use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Testing\{SendGridFake, SendGridWebhook};

$fake = SendGridFake::fake();                       // ->failNext(503) / ->failNext(new \RuntimeException('timeout'))
$rcpt = BroadcastRecipient::factory()->create(['email' => 'ana@example.com']);
dispatch_sync(new SendEmailJob($rcpt->broadcast_id, $rcpt->id));
$fake->assertSent('ana@example.com', fn (array $payload) => $payload['subject'] !== '');
SendGridWebhook::bounce($rcpt->fresh())->send($this)->assertOk();   // also delivered/open/click/spamreport/...
$this->assertDatabaseHas('le_suppressions', ['email' => 'ana@example.com', 'reason' => 'bounce']);
```

- `SendGridFake::fake(array $overrides = [])`: `$overrides` are `esolution_email` config values (dot keys).
  Assertions: `assertSent($to, ?fn(array $payload, string $provider))`, `assertNotSent`, `assertSentCount`,
  `assertNothingSent`; `sent()` returns the v3 `/mail/send` JSON bodies. Nothing is faked unless `fake()` is called; it throws outside the `testing`
  environment. The fake `MailManager` reads config when first resolved after `fake()`: set config before that
  (or via `$overrides`), or call `fake()` again.
- `SendGridWebhook::<event>($recipient, $attributes = [])` (recipient model or email string; a model adds the
  `broadcast_id`/`recipient_id`/`recipient_token` custom args), `->add(...)` for batches, `->signedAt($ts)`,
  `->withInvalidSignature()`, `->unsigned()`, `->toRequest()` (`method`, `uri`, `body`, `headers`), `->send($this)`.

## License
Apache-2.0, see [LICENSE](LICENSE).

# ESolution Laravel Email

Package Laravel untuk broadcast email multi-provider (SendGrid-ready) dengan template, tracking event, **global suppression list**, dan optimasi deliverability.

## Installation
```bash
composer require elgibor-solution/laravel-email
php artisan laravel-email:install     # publishes config/esolution_email.php (keeps an edited file; --force overwrites)
php artisan migrate
```
Requires PHP 8.3+, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed automatically).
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

## Configuration

File `config/esolution_email.php`, config key `esolution_email`.

| Key | Meaning |
|---|---|
| `strategy` | `round_robin` (rotate over `providers` per send, within a worker process) or `fixed` (`default_provider`). |
| `default_provider` | Provider key used by `fixed`. |
| `providers` | Named accounts: `driver` (`sendgrid`), `api_key`, `from_email`, `from_name`, `sandbox_mode`, optional `host`, `timeout`, `connect_timeout`. |
| `routes` | `enabled` (`false` = no routes), `prefix`, admin `middleware`, `send_throttle`, `webhook_middleware`, `public_middleware`. |
| `permissions` | Ability name per admin route (see table below). |
| `webhook` | `sendgrid_public_key`, `verify`, `tolerance`. |
| `rate_limit_per_minute` | Spacing of send jobs when a broadcast starts. |
| `max_recipients_per_request` | Max recipients per add-recipients call (default 1000). |
| `list_unsubscribe` | Add `List-Unsubscribe` + `List-Unsubscribe-Post` headers (default `true`). |

### Response envelope (`ELGIBOR_RESPONSE_ENVELOPE`)

Off by default: the admin API answers exactly as in 2.x (raw models, Laravel paginators, `{"added": n}`,
`{"queued": n}`, `{"deleted": true}`, `{"message": ...}` on `409`, Laravel's default error bodies).
With `ELGIBOR_RESPONSE_ENVELOPE=true` (laravel-support, one switch per app) the admin routes answer
`{status, message, data, errors}`: the old body becomes `data`, the two lists become `data` + `meta`
(`current_page`, `per_page`, `total`, `last_page`), and errors (401, 403, 404 `Not found.`, 409, 422, 500
`Server error.`) render as the envelope:

```json
{"status": 200, "message": "OK", "data": {"queued": 2}, "errors": null}
{"status": 409, "message": "Broadcast already started.", "data": null, "errors": null}
```

The SendGrid webhook, open pixel and unsubscribe pages keep their formats in both modes.

## Permissions

Every admin route checks a `can:` ability from `config('esolution_email.permissions')` (renameable):
`Email.Templates.View`, `Email.Templates.Create`, `Email.Broadcasts.Create`, `Email.Broadcasts.Edit`,
`Email.Broadcasts.Send`, `Email.Suppressions.View`, `Email.Suppressions.Create`, `Email.Suppressions.Delete`.
What each allows and how to create them: see [Routes & permissions](#routes--permissions-prefix-laravel-email).

## Events

The package fires no events of its own: read delivery state from `le_broadcast_recipients` and
`le_email_events` (see [SendGrid webhook setup](#sendgrid-webhook-setup)). The notification channel dispatches
Laravel's `Illuminate\Notifications\Events\NotificationFailed` on failure (see [Notifications](#notifications)).

## Notifications

Send Laravel notifications through the package's SendGrid sender with the `esolution-email` channel (or
`ESolution\LaravelEmail\Notifications\EmailChannel::class`). Event webhooks and the global suppression list apply;
the open pixel and unsubscribe links are broadcast-only.

```php
use ESolution\LaravelEmail\Notifications\EmailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class InvoiceReady extends Notification implements ShouldQueue   // queue it: no SendGrid call in the request
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['esolution-email'];
    }

    public function toEsolutionEmail(object $notifiable): EmailMessage
    {
        return (new EmailMessage)
            ->subject('Invoice INV-1 is ready')
            ->html('<p>Your invoice is ready.</p>')      // you escape your own HTML
            ->text('Your invoice is ready.')
            ->header('X-Invoice', 'INV-1');              // optional: from($email, $name), customArgs([...]), provider('sg2')
    }
}

$user->notify(new InvoiceReady());
Notification::route('esolution-email', 'ana@example.com')->notify(new InvoiceReady());
```

- **Address:** `routeNotificationForEsolutionEmail()` on the notifiable (a string, or an array like
  `['ana@example.com' => 'Ana', 'bob@example.com']`), else its `mail` route (the `Notifiable` default is the `email`
  attribute). Lower-cased; every address gets its own message (recipients never see each other). The channel returns
  the provider responses keyed by address, or `null` when nothing was sent.
- **Sender:** `from()` or `config('mail.from')`; provider = `provider()` or the configured strategy.
- **Validation:** recipient and sender must be valid addresses (`email:rfc,filter`: no `a@localhost`, dotless domains or
  quoted local parts) without line breaks; one invalid address rejects the whole notification; the message needs html
  or text content; subject, names and header values
  must not contain line breaks; custom headers follow the same allow-list as the broadcast API (no `From`, `To`,
  `Bcc`, `Reply-To`, `Subject`, `Content-*`, ...).
- **Suppressed addresses** (`le_suppressions`, e.g. after a bounce) are skipped: nothing is sent, no error.
- **Failures:** every failure dispatches `NotificationFailed` (channel `esolution-email`, `data`: `code`, `message`,
  `exception` (`ESolution\LaravelEmail\Notifications\EmailNotificationException`), `transient`).
  - Permanent, not thrown (retrying cannot help): `EMAIL_INVALID_ADDRESS`, `EMAIL_INVALID_MESSAGE`,
    `EMAIL_HEADER_REJECTED`, `EMAIL_SEND_REJECTED` (other SendGrid 4xx, an unknown provider key, or an SDK input error).
    Laravel then still fires `NotificationSent`, with a `null` response.
  - Transient, thrown so the queue retries with its backoff: `EMAIL_SEND_FAILED` (SendGrid 5xx, 429, 401/403 =
    API key or permission problem, timeout, connection error). With several addresses the others are still sent and
    the first transient failure is thrown afterwards, so a retry can repeat the addresses that succeeded.
  - Alert on it: listen to `NotificationFailed` where `channel === 'esolution-email'` and page on `EMAIL_SEND_FAILED`
    (`transient: true`; repeated 401/403 means the SendGrid key is wrong or revoked) and on a spike of
    `EMAIL_SEND_REJECTED`; log `EMAIL_INVALID_*` / `EMAIL_HEADER_REJECTED` as data problems.
- Each send carries the SendGrid custom arg `notification` (class name), returned on event webhooks.
- **Testing:** `SendGridFake::fake()` then `->assertNotificationSent(InvoiceReady::class, 'ana@example.com')`,
  `->assertNotificationNotSent(...)` (recipient optional), `->notificationSends($class, ?$to)`. Laravel's
  `Notification::fake()` keeps working for apps that only check `via()`.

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

## Testing

```bash
composer test
```

Testing in your app (SendGrid fake, signed webhook builder, factories): see [below](#testing-in-your-app).

## Upgrading

3.0 removes the `laravel_email` config fallback (a leftover `config/laravel_email.php` now fails loudly until it
is merged into `config/esolution_email.php` and deleted), adds `routes.enabled`, the optional response envelope
and `laravel-email:install`, and requires PHP 8.3 + laravel-support. Step-by-step notes for every major:
[UPGRADE.md](UPGRADE.md).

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
  `assertNothingSent`, `assertNotificationSent($notificationClass, ?$to)`, `assertNotificationNotSent` (notification channel); `sent()` returns the v3 `/mail/send` JSON bodies. Nothing is faked unless `fake()` is called; it throws outside the `testing`
  environment. The fake `MailManager` reads config when first resolved after `fake()`: set config before that
  (or via `$overrides`), or call `fake()` again.
- `SendGridWebhook::<event>($recipient, $attributes = [])` (recipient model or email string; a model adds the
  `broadcast_id`/`recipient_id`/`recipient_token` custom args), `->add(...)` for batches, `->signedAt($ts)`,
  `->withInvalidSignature()`, `->unsigned()`, `->toRequest()` (`method`, `uri`, `body`, `headers`), `->send($this)`.

## License
Apache-2.0, see [LICENSE](LICENSE).

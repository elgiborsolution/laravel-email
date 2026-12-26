# ESolution Laravel Email (v2.0)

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

## Fitur
- Multi-account provider (round-robin/fixed)
- Driver **SendGrid** (bisa ditambah driver baru via interface)
- Template dengan placeholder: `{{name}}`, `{{email}}`, `{{unsubscribe_url}}`, `{{tracking_pixel}}`
- Broadcast + throttling berdasarkan RPM
- Tracking event via webhook (open, bounce, unsubscribe, spamreport, dropped, ...)
- **Global suppression list** (unsubscribe/bounce/spam/manual)
- Auto `List-Unsubscribe` header + link unsubscribe per penerima

## Routes & permissions (prefix `/laravel-email`)

Admin routes use `routes.middleware` (default `['api', 'auth:api']`) plus a `can:` permission check.
Permission names live in `config('laravel_email.permissions')` and can be renamed.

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
Implement `ESolution\LaravelEmail\Contracts\MailDriver`, daftarkan di `config/laravel_email.php` → `providers`.

## License
Apache-2.0, see [LICENSE](LICENSE).

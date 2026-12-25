# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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

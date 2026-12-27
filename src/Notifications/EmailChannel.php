<?php

namespace ESolution\LaravelEmail\Notifications;

use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Support\HeaderGuard;
use ESolution\LaravelEmail\Support\MailManager;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Validator;

/**
 * Laravel notification channel `esolution-email`: sends toEsolutionEmail($notifiable) through the package's
 * MailManager (SendGrid driver), so event webhooks and the suppression list apply. Address: the notifiable's
 * routeNotificationForEsolutionEmail(), else its `mail` route (Notifiable default: the `email` attribute).
 * Every failure dispatches NotificationFailed (data: code, message, exception, transient). Permanent failures (invalid
 * address, rejected header, unknown provider, provider 4xx except 429) then return null: retrying cannot help.
 * Transient failures (5xx, 429, timeouts/connection errors) throw EmailNotificationException so the queue retries.
 * Suppressed addresses are skipped silently.
 */
class EmailChannel
{
    public const NAME = 'esolution-email';

    public function __construct(private Dispatcher $events) {}

    /** @return array{provider_message_id: ?string}|null null when the address is suppressed or the failure is permanent */
    public function send(object $notifiable, Notification $notification): ?array
    {
        try {
            $to = $this->address($notifiable, $notification);
            if (Suppression::where('email', $to['email'])->exists()) {
                return null;
            }

            /** @var EmailMessage $message */
            $message = $notification->toEsolutionEmail($notifiable); // @phpstan-ignore method.notFound (the notification's contract)

            return $this->deliver($to, $message, $notification);
        } catch (EmailNotificationException $e) {
            $this->events->dispatch(new NotificationFailed($notifiable, $notification, self::NAME, [
                'code' => $e->errorCode(), 'message' => $e->getMessage(), 'exception' => $e, 'transient' => $e->transient(),
            ]));

            if ($e->transient()) {
                throw $e;
            }

            return null;
        }
    }

    /** @return array{email: string, name: ?string} */
    private function address(object $notifiable, Notification $notification): array
    {
        $route = method_exists($notifiable, 'routeNotificationFor')
            ? ($notifiable->routeNotificationFor(self::NAME, $notification) ?? $notifiable->routeNotificationFor('mail', $notification))
            : null;
        // The mail route may be ['address' => 'Name'].
        [$email, $name] = is_array($route) ? [array_key_first($route), reset($route) ?: null] : [$route, null];
        if (is_int($email)) {
            [$email, $name] = [$name, null];
        }

        $this->assertEmail($email, 'recipient');
        if ($name !== null && (!is_string($name) || preg_match(HeaderGuard::NO_CRLF, $name))) {
            throw new EmailNotificationException('Recipient name contains a line break.', EmailNotificationException::HEADER_REJECTED);
        }

        return ['email' => strtolower($email), 'name' => $name];
    }

    /** @param  array{email: string, name: ?string}  $to */
    private function deliver(array $to, EmailMessage $message, Notification $notification): array
    {
        $from = ['email' => $message->fromEmail ?? config('mail.from.address'), 'name' => $message->fromName ?? config('mail.from.name')];
        $this->assertEmail($from['email'], 'sender');
        foreach (['subject' => $message->subject, 'sender name' => $from['name']] as $field => $value) {
            if (is_string($value) && preg_match(HeaderGuard::NO_CRLF, $value)) {
                throw new EmailNotificationException("The {$field} contains a line break.", EmailNotificationException::HEADER_REJECTED);
            }
        }
        foreach ($message->headers as $name => $value) {
            if (!HeaderGuard::allowedName((string) $name) || preg_match(HeaderGuard::NO_CRLF, $value)) {
                throw new EmailNotificationException("Header [{$name}] is not allowed.", EmailNotificationException::HEADER_REJECTED);
            }
        }

        try {
            // Resolved per send: ChannelManager caches this channel, the MailManager can be swapped (SendGridFake).
            return app(MailManager::class)->driver($message->provider)->send([
                'from' => $from,
                'to' => [$to],
                'subject' => $message->subject,
                'html' => $message->html,
                'text' => $message->text,
                'headers' => $message->headers,
                'custom_args' => $message->customArgs + ['notification' => $notification::class],
            ]);
        } catch (\InvalidArgumentException $e) {
            // Unknown/unsupported provider key: configuration error, permanent.
            throw new EmailNotificationException($e->getMessage(), EmailNotificationException::SEND_REJECTED, $e);
        } catch (\RuntimeException $e) {
            // SendGridDriver: code = HTTP status on a rejection, 0 on a transport error (messages carry no credentials).
            $status = $e->getCode();
            $permanent = $status >= 400 && $status < 500 && $status !== 429;
            throw new EmailNotificationException($e->getMessage(), $permanent ? EmailNotificationException::SEND_REJECTED : EmailNotificationException::SEND_FAILED, $e);
        }
    }

    private function assertEmail(mixed $email, string $role): void
    {
        // Same rules as the broadcast API: a valid address with no CR/LF (it forms a header).
        if (!is_string($email) || Validator::make(['e' => $email], ['e' => ['required', 'email', 'not_regex:'.HeaderGuard::NO_CRLF]])->fails()) {
            throw new EmailNotificationException("Invalid {$role} email address.", EmailNotificationException::INVALID_ADDRESS);
        }
    }
}

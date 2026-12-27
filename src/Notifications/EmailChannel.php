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
 * MailManager (SendGrid driver), so event webhooks and the suppression list apply. Address(es): the notifiable's
 * routeNotificationForEsolutionEmail(), else its `mail` route (Notifiable default: the `email` attribute); every
 * address gets its own message. Every failure dispatches NotificationFailed (data: code, message, exception,
 * transient). Permanent failures are not thrown (retrying cannot help); transient ones (provider 5xx, 429, 401/403
 * credentials, timeouts/connection errors) throw EmailNotificationException so the queue retries.
 * Suppressed addresses are skipped silently.
 */
class EmailChannel
{
    public const NAME = 'esolution-email';

    public function __construct(private Dispatcher $events) {}

    /**
     * @return array<string, array{provider_message_id: ?string}>|null provider responses by address; null when nothing was sent
     */
    public function send(object $notifiable, Notification $notification): ?array
    {
        try {
            $recipients = $this->addresses($notifiable, $notification);
            /** @var EmailMessage $message */
            $message = $notification->toEsolutionEmail($notifiable); // @phpstan-ignore method.notFound (the notification's contract)
            $from = $this->validated($message);
        } catch (EmailNotificationException $e) {
            $this->failed($notifiable, $notification, $e); // input errors are permanent

            return null;
        }

        $sent = [];
        $transient = null;
        foreach ($recipients as $to) {
            if (Suppression::where('email', $to['email'])->exists()) {
                continue;
            }
            try {
                $sent[$to['email']] = $this->deliver($to, $from, $message, $notification);
            } catch (EmailNotificationException $e) {
                // Keep sending to the other addresses; the first transient failure is thrown at the end.
                $this->failed($notifiable, $notification, $e);
                $transient ??= $e->transient() ? $e : null;
            }
        }
        if ($transient) {
            throw $transient;
        }

        return $sent ?: null;
    }

    private function failed(object $notifiable, Notification $notification, EmailNotificationException $e): void
    {
        $this->events->dispatch(new NotificationFailed($notifiable, $notification, self::NAME, [
            'code' => $e->errorCode(), 'message' => $e->getMessage(), 'exception' => $e, 'transient' => $e->transient(),
        ]));
    }

    /** @return list<array{email: string, name: ?string}> */
    private function addresses(object $notifiable, Notification $notification): array
    {
        $route = method_exists($notifiable, 'routeNotificationFor')
            ? ($notifiable->routeNotificationFor(self::NAME, $notification) ?? $notifiable->routeNotificationFor('mail', $notification))
            : null;

        // A string, or an array like the mail route: ['a@x.test' => 'Name', 'b@x.test', ...].
        $pairs = [];
        foreach (is_array($route) && $route !== [] ? $route : [$route] as $key => $value) {
            $pairs[] = is_int($key) ? [$value, null] : [$key, $value];
        }

        $out = [];
        foreach ($pairs as [$email, $name]) {
            $this->assertEmail($email, 'recipient');
            if ($name !== null && (!is_string($name) || preg_match(HeaderGuard::NO_CRLF, $name))) {
                throw new EmailNotificationException('Recipient name contains a line break.', EmailNotificationException::HEADER_REJECTED);
            }
            $out[strtolower($email)] = ['email' => strtolower($email), 'name' => $name];
        }

        return array_values($out);
    }

    /** @return array{email: string, name: mixed} the sender */
    private function validated(EmailMessage $message): array
    {
        if (($message->html ?? '') === '' && ($message->text ?? '') === '') {
            throw new EmailNotificationException('The message has neither html nor text content.', EmailNotificationException::INVALID_MESSAGE);
        }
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

        return $from;
    }

    /**
     * @param  array{email: string, name: ?string}  $to
     * @param  array{email: string, name: mixed}  $from
     * @return array{provider_message_id: ?string}
     */
    private function deliver(array $to, array $from, EmailMessage $message, Notification $notification): array
    {
        try {
            // Resolved per send: ChannelManager caches this channel, the MailManager can be swapped (SendGridFake).
            return app(MailManager::class)->driver($message->provider)->send([
                'from' => $from,
                'to' => [$to],
                'subject' => $message->subject,
                'html' => $message->html,
                'text' => $message->text,
                'headers' => $message->headers,
                'custom_args' => ['notification' => $notification::class] + $message->customArgs,
            ]);
        } catch (\Throwable $e) {
            // SendGridDriver: RuntimeException with code = HTTP status on a rejection, 0 on a transport error.
            // Anything else (unknown provider, SDK input errors) is permanent. Messages carry no credentials.
            $status = $e instanceof \RuntimeException ? $e->getCode() : -1;
            $transient = $status === 0 || $status === 429 || $status === 401 || $status === 403 || $status >= 500;
            throw new EmailNotificationException($e->getMessage(), $transient ? EmailNotificationException::SEND_FAILED : EmailNotificationException::SEND_REJECTED, $e);
        }
    }

    private function assertEmail(mixed $email, string $role): void
    {
        // RFC syntax plus PHP's filter (rejects a@localhost, a@b, quoted local parts); no CR/LF (it forms a header).
        if (!is_string($email) || Validator::make(['e' => $email], ['e' => ['required', 'email:rfc,filter', 'not_regex:'.HeaderGuard::NO_CRLF]])->fails()) {
            throw new EmailNotificationException("Invalid {$role} email address.", EmailNotificationException::INVALID_ADDRESS);
        }
    }
}

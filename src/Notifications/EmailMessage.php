<?php

namespace ESolution\LaravelEmail\Notifications;

/**
 * What a notification's toEsolutionEmail($notifiable) returns. Sent by EmailChannel through the package's
 * MailManager / SendGrid driver. Unset from = config('mail.from'); unset provider = the configured default.
 */
class EmailMessage
{
    public string $subject = '';

    public ?string $html = null;

    public ?string $text = null;

    public ?string $fromEmail = null;

    public ?string $fromName = null;

    /** @var array<string, string> */
    public array $headers = [];

    /** @var array<string, string|int> */
    public array $customArgs = [];

    public ?string $provider = null;

    public function subject(string $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    public function html(string $html): static
    {
        $this->html = $html;

        return $this;
    }

    public function text(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    public function from(string $email, ?string $name = null): static
    {
        [$this->fromEmail, $this->fromName] = [$email, $name];

        return $this;
    }

    public function header(string $name, string $value): static
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /** SendGrid custom_args (returned on event webhooks). The channel adds `notification` (class name). */
    public function customArgs(array $args): static
    {
        $this->customArgs = $args + $this->customArgs;

        return $this;
    }

    /** Provider key from esolution_email.providers (default: the configured strategy). */
    public function provider(string $key): static
    {
        $this->provider = $key;

        return $this;
    }
}

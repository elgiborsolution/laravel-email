<?php

namespace ESolution\LaravelEmail\Testing;

use ESolution\LaravelEmail\Contracts\MailDriver;
use ESolution\LaravelEmail\Drivers\SendGridDriver;
use ESolution\LaravelEmail\Support\MailManager;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert as PHPUnit;
use SendGrid\Mail\Mail;
use SendGrid\Response;
use Throwable;

/**
 * Test double for the SendGrid v3 Mail Send API. The sendgrid/sendgrid SDK uses its own curl client (Http::fake
 * cannot see it), so this swaps only the transport: SendGridDriver still builds the real Mail object, checks the
 * status and reads X-Message-Id; SendEmailJob still claims, persists and retries. Never active unless fake() is called.
 */
class SendGridFake
{
    /** @var list<array{provider: string, payload: array}> Accepted (202) v3 /mail/send request bodies, in order. */
    protected array $sent = [];

    /** @var list<int|Throwable> */
    protected array $failures = [];

    protected \OpenSSLAsymmetricKey $webhookKey;

    /**
     * Swap the MailManager singleton for one whose SendGrid drivers use this fake, and configure a generated
     * P-256 webhook key (verify on) for SendGridWebhook. $overrides: esolution_email config values (dot keys).
     * Like the real singleton, the fake MailManager reads esolution_email config once, when first resolved after
     * fake(); config changes made after that are not seen (call fake() again, or pass them as $overrides).
     */
    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) throw new \LogicException('SendGridFake can only be used in tests.');

        $fake = new static();
        // Stored in the container (not a static) so a refreshed app never sees a fake from an earlier test.
        app()->instance(static::class, $fake);

        $fake->webhookKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        config([
            'esolution_email.webhook.verify' => true,
            'esolution_email.webhook.sendgrid_public_key' => openssl_pkey_get_details($fake->webhookKey)['key'],
        ]);
        foreach ($overrides as $key => $value) {
            config(["esolution_email.$key" => $value]);
        }

        $transport = fn (string $provider) => fn (Mail $mail, array $options) => $fake->handle($provider, $mail);
        app()->forgetInstance(MailManager::class);
        app()->singleton(MailManager::class, fn () => new class(config('esolution_email'), $transport) extends MailManager {
            public function __construct(array $config, private \Closure $transport)
            {
                parent::__construct($config);
            }

            protected function resolve(string $name): MailDriver
            {
                $driver = parent::resolve($name); // keeps "provider not configured" / unsupported-driver errors

                return $driver instanceof SendGridDriver
                    ? new SendGridDriver($this->config['providers'][$name], ($this->transport)($name))
                    : $driver;
            }
        });

        return $fake;
    }

    /** The active fake (the one SendGridWebhook signs with). */
    public static function instance(): static
    {
        return app()->bound(static::class) ? app(static::class) : throw new \LogicException('Call SendGridFake::fake() first.');
    }

    /**
     * Make the next send fail: an HTTP status (SendGrid error body, driver throws "rejected") or a Throwable
     * (transport error, driver throws "request failed"). Call repeatedly to queue several failures.
     */
    public function failNext(int|Throwable $statusOrException = 500): static
    {
        $this->failures[] = $statusOrException;

        return $this;
    }

    /** @internal Called by SendGridDriver through the transport seam. */
    public function handle(string $provider, Mail $mail): Response
    {
        $failure = array_shift($this->failures);
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        if ($failure !== null) {
            return new Response($failure, json_encode(['errors' => [['message' => 'Fake SendGrid error', 'field' => null, 'help' => null]]]), ['HTTP/1.1 '.$failure]);
        }

        // Only accepted messages count as sent; payload = the exact JSON body the SDK POSTs to /v3/mail/send.
        $this->sent[] = ['provider' => $provider, 'payload' => json_decode(json_encode($mail), true)];

        // Real success: 202, empty body, X-Message-Id header.
        return new Response(202, '', ['HTTP/1.1 202 Accepted', 'X-Message-Id: '.Str::random(22)]);
    }

    /** @return list<array{provider: string, payload: array}> */
    public function sent(): array
    {
        return $this->sent;
    }

    /** Assert a message to $to was sent; $callback(array $payload, string $provider): bool filters (v3 mail JSON). */
    public function assertSent(string $to, ?callable $callback = null): static
    {
        PHPUnit::assertNotEmpty($this->matching($to, $callback), "No email to [$to] was sent".($callback ? ' matching the callback.' : '.'));

        return $this;
    }

    public function assertNotSent(string $to, ?callable $callback = null): static
    {
        PHPUnit::assertEmpty($this->matching($to, $callback), "An email to [$to] was sent unexpectedly.");

        return $this;
    }

    public function assertSentCount(int $count): static
    {
        PHPUnit::assertCount($count, $this->sent, 'Unexpected number of emails sent.');

        return $this;
    }

    public function assertNothingSent(): static
    {
        return $this->assertSentCount(0);
    }

    /**
     * Assert EmailChannel (`esolution-email`) delivered $notification (class name) to $to, or to anyone when $to
     * is null. Channel sends are real SendGrid sends tagged with custom_args.notification.
     */
    public function assertNotificationSent(string $notification, ?string $to = null): static
    {
        PHPUnit::assertNotEmpty($this->notificationSends($notification, $to), "Notification [$notification] was not sent".($to ? " to [$to]." : '.'));

        return $this;
    }

    public function assertNotificationNotSent(string $notification, ?string $to = null): static
    {
        PHPUnit::assertEmpty($this->notificationSends($notification, $to), "Notification [$notification] was sent unexpectedly".($to ? " to [$to]." : '.'));

        return $this;
    }

    /** @return list<array{provider: string, payload: array}> channel sends of $notification (all recipients when $to is null) */
    public function notificationSends(string $notification, ?string $to = null): array
    {
        $isIt = fn (array $p) => ($p['personalizations'][0]['custom_args']['notification'] ?? null) === $notification;

        return array_values($to === null ? array_filter($this->sent, fn ($s) => $isIt($s['payload'])) : $this->matching($to, $isIt));
    }

    /** Signing key for SendGridWebhook. */
    public function webhookKey(): \OpenSSLAsymmetricKey
    {
        return $this->webhookKey;
    }

    protected function matching(string $to, ?callable $callback): array
    {
        return array_filter($this->sent, function (array $sent) use ($to, $callback) {
            $emails = array_column(array_merge(...array_column($sent['payload']['personalizations'] ?? [], 'to')), 'email');

            return in_array(strtolower($to), array_map('strtolower', $emails), true)
                && (!$callback || $callback($sent['payload'], $sent['provider']));
        });
    }
}

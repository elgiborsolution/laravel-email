<?php

namespace ESolution\LaravelEmail\Testing;

use ESolution\LaravelEmail\Models\BroadcastRecipient;
use Illuminate\Support\Str;

/**
 * Builds SendGrid Event Webhook requests signed like SendGrid's Signed Event Webhook (ECDSA P-256 / SHA-256 over
 * timestamp . raw body, base64 DER signature), using the key SendGridFake::fake() configured.
 *
 *   SendGridWebhook::bounce($recipient)->send($this)->assertOk();
 *
 * @method static static processed(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static delivered(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static deferred(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static bounce(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static dropped(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static open(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static click(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static spamreport(BroadcastRecipient|string $recipient, array $attributes = [])
 * @method static static unsubscribe(BroadcastRecipient|string $recipient, array $attributes = [])
 */
class SendGridWebhook
{
    /** Event-specific fields SendGrid adds (docs: Event Webhook reference). */
    protected const EXTRA = [
        'processed' => [],
        'delivered' => ['response' => '250 2.0.0 OK', 'ip' => '168.1.1.1', 'tls' => 1],
        'deferred' => ['response' => '400 try again later', 'attempt' => '1'],
        'bounce' => ['type' => 'bounce', 'status' => '5.1.1', 'reason' => '550 5.1.1 The email account that you tried to reach does not exist.', 'bounce_classification' => 'Invalid Address'],
        'dropped' => ['reason' => 'Bounced Address', 'status' => '5.0.0'],
        'open' => ['useragent' => 'Mozilla/5.0', 'ip' => '255.255.255.255', 'sg_machine_open' => false],
        'click' => ['useragent' => 'Mozilla/5.0', 'ip' => '255.255.255.255', 'url' => 'https://example.com', 'url_offset' => ['index' => 0, 'type' => 'html']],
        'spamreport' => [],
        'unsubscribe' => [],
    ];

    /** @var list<array> */
    protected array $events = [];
    protected ?int $timestamp = null;
    protected bool $tampered = false;
    protected bool $unsigned = false;

    public static function __callStatic(string $event, array $args): static
    {
        if (!array_key_exists($event, self::EXTRA)) {
            throw new \BadMethodCallException("Unknown SendGrid event [$event].");
        }

        return (new static())->add($event, ...$args);
    }

    /** Any event type, e.g. SendGridWebhook::event('group_unsubscribe', $recipient, ['asm_group_id' => 1]). */
    public static function event(string $event, BroadcastRecipient|string $recipient, array $attributes = []): static
    {
        return (new static())->add($event, $recipient, $attributes);
    }

    /** Append another event to the same batch (SendGrid posts JSON arrays). */
    public function add(string $event, BroadcastRecipient|string $recipient, array $attributes = []): static
    {
        $base = [
            'email' => is_string($recipient) ? $recipient : $recipient->email,
            'timestamp' => time(),
            'smtp-id' => '<'.Str::random(22).'@ismtpd0001p1lon1.sendgrid.net>',
            'event' => $event,
            'category' => [],
            'sg_event_id' => Str::random(22),
            'sg_message_id' => Str::random(22).'.filterdrecv-0-1-1',
        ];
        if ($recipient instanceof BroadcastRecipient) {
            // Custom args (sent as strings by SendGridDriver) come back as top-level fields.
            $base['broadcast_id'] = (string) $recipient->broadcast_id;
            $base['recipient_id'] = (string) $recipient->id;
            $base['recipient_token'] = $recipient->token;
            if ($recipient->provider_message_id) {
                $base['sg_message_id'] = $recipient->provider_message_id.'.filterdrecv-0-1-1';
            }
        }
        $this->events[] = array_replace($base, self::EXTRA[$event] ?? [], $attributes);

        return $this;
    }

    /** Sign with this Unix timestamp (e.g. time() - 3600 to test the tolerance window). */
    public function signedAt(int $timestamp): static
    {
        $this->timestamp = $timestamp;

        return $this;
    }

    /** Signature that does not match the body (failure tests). */
    public function withInvalidSignature(): static
    {
        $this->tampered = true;

        return $this;
    }

    /** No signature headers at all (failure tests). */
    public function unsigned(): static
    {
        $this->unsigned = true;

        return $this;
    }

    /** @return array{method: string, uri: string, body: string, headers: array<string, string>} */
    public function toRequest(): array
    {
        $body = json_encode($this->events);
        $headers = ['Content-Type' => 'application/json'];

        if (!$this->unsigned) {
            $ts = (string) ($this->timestamp ?? time());
            openssl_sign($ts.($this->tampered ? $body.' ' : $body), $sig, SendGridFake::instance()->webhookKey(), OPENSSL_ALGO_SHA256);
            $headers['X-Twilio-Email-Event-Webhook-Signature'] = base64_encode($sig);
            $headers['X-Twilio-Email-Event-Webhook-Timestamp'] = $ts;
        }

        return ['method' => 'POST', 'uri' => route('laravel_email.webhook.sendgrid', [], false), 'body' => $body, 'headers' => $headers];
    }

    /**
     * POST through the test kernel. $test: a Laravel/Testbench TestCase (uses MakesHttpRequests).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    public function send(object $test)
    {
        ['method' => $method, 'uri' => $uri, 'body' => $body, 'headers' => $headers] = $this->toRequest();
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.$key] = $value;
        }

        return $test->call($method, $uri, [], [], [], $server, $body);
    }
}

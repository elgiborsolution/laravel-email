<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Models\EmailEvent;
use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Tests\TestCase;

class WebhookSignatureTest extends TestCase
{
    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        // SendGrid shows the key as base64 DER (PEM body without the armour).
        $pem = openssl_pkey_get_details($this->key)['key'];
        $body = preg_replace('/-----[A-Z ]+-----|\s/', '', $pem);
        config(['esolution_email.webhook.sendgrid_public_key' => $body]);
    }

    private function payload(): string
    {
        return json_encode([['event' => 'bounce', 'email' => 'Bad@Example.com']]);
    }

    private function send(string $body, array $headers)
    {
        return $this->call('POST', '/laravel-email/webhook/sendgrid', [], [], [],
            $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), $body);
    }

    private function signed(string $body, ?int $ts = null): array
    {
        $ts = (string) ($ts ?? time());
        openssl_sign($ts.$body, $sig, $this->key, OPENSSL_ALGO_SHA256);
        return [
            'X-Twilio-Email-Event-Webhook-Signature' => base64_encode($sig),
            'X-Twilio-Email-Event-Webhook-Timestamp' => $ts,
        ];
    }

    public function test_valid_signature_is_processed(): void
    {
        $body = $this->payload();
        $this->send($body, $this->signed($body))->assertOk();

        $this->assertSame('bounce', Suppression::where('email', 'bad@example.com')->value('reason'));
    }

    public function test_unsigned_request_is_rejected_without_side_effects(): void
    {
        $this->send($this->payload(), [])->assertUnauthorized();

        $this->assertSame(0, EmailEvent::count());
        $this->assertSame(0, Suppression::count());
    }

    public function test_tampered_body_is_rejected(): void
    {
        $headers = $this->signed($this->payload());
        $this->send(json_encode([['event' => 'spamreport', 'email' => 'victim@example.com']]), $headers)->assertUnauthorized();
        $this->assertSame(0, Suppression::count());
    }

    public function test_stale_timestamp_is_rejected(): void
    {
        $body = $this->payload();
        $this->send($body, $this->signed($body, time() - 3600))->assertUnauthorized();
    }

    public function test_missing_public_key_fails_closed(): void
    {
        config(['esolution_email.webhook.sendgrid_public_key' => null]);
        $body = $this->payload();
        $this->send($body, $this->signed($body))->assertUnauthorized();
    }

    public function test_repeated_event_is_a_no_op(): void
    {
        $body = json_encode([['event' => 'unsubscribe', 'email' => 'a@example.com', 'sg_event_id' => 'evt-1']]);
        $this->send($body, $this->signed($body))->assertOk();
        Suppression::where('email', 'a@example.com')->update(['reason' => 'manual']); // admin override after first delivery

        $this->send($body, $this->signed($body))->assertOk(); // SendGrid retry

        $this->assertSame(1, EmailEvent::count());
        $this->assertSame('manual', Suppression::where('email', 'a@example.com')->value('reason'));
    }
}

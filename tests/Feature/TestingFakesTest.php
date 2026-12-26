<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Models\EmailEvent;
use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\LaravelEmail\Testing\SendGridWebhook;
use ESolution\LaravelEmail\Tests\TestCase;

class TestingFakesTest extends TestCase
{
    public function test_send_and_webhook_round_trip_through_real_package_code(): void
    {
        $fake = SendGridFake::fake();
        $rcpt = BroadcastRecipient::factory()->create(['email' => 'ana@example.com', 'name' => 'Ana']);

        dispatch_sync(new SendEmailJob($rcpt->broadcast_id, $rcpt->id));

        $fake->assertSentCount(1)->assertSent('ana@example.com', fn (array $p) =>
            $p['personalizations'][0]['custom_args']['recipient_token'] === $rcpt->token
            && $p['subject'] === 'Hello {{name}}'
            && str_contains($p['content'][0]['value'], 'Hi Ana'));
        $rcpt->refresh();
        $this->assertSame('sent', $rcpt->status);
        $this->assertSame(22, strlen($rcpt->provider_message_id)); // read from the fake's X-Message-Id

        SendGridWebhook::delivered($rcpt)->add('bounce', $rcpt)->send($this)->assertOk();

        $this->assertSame(['delivered', 'bounce'], EmailEvent::where('recipient_id', $rcpt->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame('bounce', Suppression::where('email', 'ana@example.com')->value('reason'));
        $this->assertNotNull($rcpt->fresh()->bounced_at);
    }

    public function test_provider_rejection_and_transport_error_release_the_recipient(): void
    {
        $fake = SendGridFake::fake()->failNext(503)->failNext(new \RuntimeException('Connection timed out'));
        $rcpt = BroadcastRecipient::factory()->create();

        foreach (['/rejected the message \(HTTP 503\)/', '/request failed: Connection timed out/'] as $expected) {
            try {
                // One worker attempt (dispatch_sync would also run failed() and mark the recipient failed).
                app()->call([new SendEmailJob($rcpt->broadcast_id, $rcpt->id), 'handle']);
                $this->fail('Expected the send to fail.');
            } catch (\RuntimeException $e) {
                $this->assertMatchesRegularExpression($expected, $e->getMessage());
            }
            $this->assertSame('queued', $rcpt->fresh()->status); // free for the retry
        }
        $fake->assertNothingSent();

        dispatch_sync(new SendEmailJob($rcpt->broadcast_id, $rcpt->id)); // retry succeeds
        $fake->assertSent($rcpt->email);
    }

    public function test_bad_or_stale_signature_is_rejected_without_side_effects(): void
    {
        SendGridFake::fake();

        SendGridWebhook::unsubscribe('x@example.com')->withInvalidSignature()->send($this)->assertUnauthorized();
        SendGridWebhook::unsubscribe('x@example.com')->signedAt(time() - 3600)->send($this)->assertUnauthorized();
        SendGridWebhook::unsubscribe('x@example.com')->unsigned()->send($this)->assertUnauthorized();

        $this->assertSame(0, EmailEvent::count());
        $this->assertSame(0, Suppression::count());

        SendGridWebhook::unsubscribe('x@example.com')->send($this)->assertOk();
        $this->assertSame('unsubscribe', Suppression::where('email', 'x@example.com')->value('reason'));
    }

    public function test_to_request_shape(): void
    {
        SendGridFake::fake();
        $req = SendGridWebhook::open('a@example.com')->toRequest();

        $this->assertSame(['POST', '/laravel-email/webhook/sendgrid'], [$req['method'], $req['uri']]);
        $this->assertSame('open', json_decode($req['body'], true)[0]['event']);
        $this->assertArrayHasKey('X-Twilio-Email-Event-Webhook-Signature', $req['headers']);
    }

    public function test_fake_refuses_to_run_outside_tests(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(\LogicException::class);
        SendGridFake::fake();
    }

    public function test_webhook_without_fake_in_this_app_throws_instead_of_reusing_a_stale_key(): void
    {
        SendGridFake::fake();
        $this->refreshApplication(); // what the next test gets

        $this->expectException(\LogicException::class);
        SendGridWebhook::delivered('a@example.com')->toRequest();
    }

    public function test_fake_again_replaces_the_signing_key_and_recorded_sends(): void
    {
        $first = SendGridFake::fake();
        $second = SendGridFake::fake();

        $this->assertSame($second, SendGridFake::instance());
        $this->assertNotSame($first->webhookKey(), $second->webhookKey());
        SendGridWebhook::open('a@example.com')->send($this)->assertOk(); // signed with the current key
    }
}

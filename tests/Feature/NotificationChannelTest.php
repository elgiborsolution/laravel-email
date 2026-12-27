<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Contracts\MailDriver;
use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Notifications\EmailChannel;
use ESolution\LaravelEmail\Notifications\EmailMessage;
use ESolution\LaravelEmail\Notifications\EmailNotificationException;
use ESolution\LaravelEmail\Testing\SendGridFake;
use ESolution\LaravelEmail\Support\MailManager;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use SendGrid\Mail\TypeException;

class NotificationChannelTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.from', ['address' => 'noreply@shop.test', 'name' => 'Shop']);
    }

    public function test_sends_through_the_sendgrid_sender_with_the_channel_name(): void
    {
        $fake = SendGridFake::fake();

        Notification::send(new Customer('Ana@Example.com'), new InvoiceReady());

        $fake->assertSentCount(1)
            ->assertNotificationSent(InvoiceReady::class, 'ana@example.com')
            ->assertSent('ana@example.com', fn (array $p) => $p['subject'] === 'Invoice INV-1'
                && $p['from'] === ['name' => 'Shop', 'email' => 'noreply@shop.test']
                && $p['personalizations'][0]['headers'] === ['X-Invoice' => 'INV-1']
                && $p['personalizations'][0]['custom_args']['notification'] === InvoiceReady::class
                && $p['content'][0] === ['type' => 'text/plain', 'value' => 'Your invoice is ready.']
                && $p['content'][1] === ['type' => 'text/html', 'value' => '<p>Your invoice is ready.</p>']);
        $fake->assertNotificationNotSent(InvoiceReady::class, 'bob@example.com');
    }

    public function test_channel_class_name_and_anonymous_route_and_mail_fallback(): void
    {
        app(\Illuminate\Notifications\ChannelManager::class)->driver('esolution-email'); // channel cached before fake() must still use it
        $fake = SendGridFake::fake();

        Notification::route('esolution-email', 'anon@example.com')->notify(new InvoiceReady([EmailChannel::class]));
        Notification::send(new MailOnlyCustomer('mailonly@example.com'), new InvoiceReady());

        $fake->assertSentCount(2)
            ->assertNotificationSent(InvoiceReady::class, 'anon@example.com')
            ->assertNotificationSent(InvoiceReady::class, 'mailonly@example.com');
    }

    public static function badInput(): array
    {
        return [
            'invalid address' => [fn () => new Customer('not-an-email'), null, 'EMAIL_INVALID_ADDRESS'],
            'crlf in address' => [fn () => new Customer("a@example.com\r\nBcc: x@evil.test"), null, 'EMAIL_INVALID_ADDRESS'],
            'no address' => [fn () => new Customer(null), null, 'EMAIL_INVALID_ADDRESS'],
            'crlf in subject' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => $m->subject("Hi\r\nBcc: x@evil.test"), 'EMAIL_HEADER_REJECTED'],
            'crlf in from name' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => $m->from('noreply@shop.test', "X\nBcc: y"), 'EMAIL_HEADER_REJECTED'],
            'reserved header' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => $m->header('Bcc', 'x@evil.test'), 'EMAIL_HEADER_REJECTED'],
            'crlf header value' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => $m->header('X-Campaign', "a\r\nBcc: x"), 'EMAIL_HEADER_REJECTED'],
            'invalid from' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => $m->from('nope'), 'EMAIL_INVALID_ADDRESS'],
            'localhost domain' => [fn () => new Customer('a@localhost'), null, 'EMAIL_INVALID_ADDRESS'],
            'dotless domain' => [fn () => new Customer('a@b'), null, 'EMAIL_INVALID_ADDRESS'],
            'quoted local part' => [fn () => new Customer('"a b"@x.com'), null, 'EMAIL_INVALID_ADDRESS'],
            'one bad address in an array route' => [fn () => new Customer(['ok@example.com' => 'Ok', 'a@b']), null, 'EMAIL_INVALID_ADDRESS'],
            'no content' => [fn () => new Customer('a@example.com'), fn (EmailMessage $m) => (new EmailMessage)->subject('Empty'), 'EMAIL_INVALID_MESSAGE'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInput')]
    public function test_permanent_input_errors_fire_notification_failed_and_do_not_throw(\Closure $notifiable, ?\Closure $tweak, string $code): void
    {
        $fake = SendGridFake::fake();
        Event::fake([NotificationFailed::class]);

        Notification::sendNow($notifiable(), new InvoiceReady(tweak: $tweak));

        $fake->assertNothingSent();
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => $e->channel === 'esolution-email'
            && ($e->data['code'] ?? null) === $code && ($e->data['transient'] ?? null) === false);
    }

    public static function providerRejections(): array
    {
        return ['400' => [400], '404' => [404], '413' => [413]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerRejections')]
    public function test_permanent_provider_rejection_fires_notification_failed_and_does_not_throw(int $status): void
    {
        SendGridFake::fake()->failNext($status);
        Event::fake([NotificationFailed::class]);

        Notification::sendNow(new Customer('a@example.com'), new InvoiceReady());

        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'EMAIL_SEND_REJECTED'
            && str_contains($e->data['message'], "HTTP {$status}") && ($e->data['transient'] ?? null) === false);
    }

    public function test_non_runtime_sdk_errors_are_permanent(): void
    {
        // e.g. SendGrid\Mail\TypeException from the SDK's own input checks: report, never retry.
        app()->instance(MailManager::class, new class([]) extends MailManager {
            public function driver(?string $name = null): MailDriver
            {
                return new class implements MailDriver {
                    public function send(array $message): array
                    {
                        throw new TypeException('"$emailAddress" must be a valid email address.');
                    }
                };
            }
        });
        Event::fake([NotificationFailed::class]);

        Notification::sendNow(new Customer('a@example.com'), new InvoiceReady());

        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'EMAIL_SEND_REJECTED'
            && ($e->data['transient'] ?? null) === false);
    }

    public function test_array_route_sends_one_message_per_address_and_skips_suppressed(): void
    {
        $fake = SendGridFake::fake();
        Suppression::create(['email' => 'gone@example.com', 'reason' => 'bounce']);

        Notification::sendNow(new Customer(['ana@example.com' => 'Ana', 'bob@example.com', 'GONE@example.com']), new InvoiceReady());

        $fake->assertSentCount(2)
            ->assertSent('ana@example.com', fn (array $p) => $p['personalizations'][0]['to'] === [['name' => 'Ana', 'email' => 'ana@example.com']])
            ->assertSent('bob@example.com', fn (array $p) => count($p['personalizations'][0]['to']) === 1)
            ->assertNotSent('gone@example.com');
    }

    public function test_a_transient_failure_on_one_address_still_sends_the_others_then_throws(): void
    {
        $fake = SendGridFake::fake()->failNext(503);
        Event::fake([NotificationFailed::class]);

        try {
            Notification::sendNow(new Customer(['ana@example.com', 'bob@example.com']), new InvoiceReady());
            $this->fail('expected EmailNotificationException');
        } catch (EmailNotificationException $e) {
            $this->assertSame('EMAIL_SEND_FAILED', $e->errorCode());
        }
        $fake->assertSentCount(1)->assertSent('bob@example.com');
    }

    public function test_the_channel_notification_custom_arg_wins(): void
    {
        $fake = SendGridFake::fake();

        Notification::sendNow(new Customer('a@example.com'), new InvoiceReady(tweak: fn (EmailMessage $m) => $m->customArgs(['notification' => 'Spoofed', 'order' => 'O-1'])));

        $fake->assertNotificationSent(InvoiceReady::class, 'a@example.com')
            ->assertSent('a@example.com', fn (array $p) => $p['personalizations'][0]['custom_args'] === ['notification' => InvoiceReady::class, 'order' => 'O-1']);
    }

    public function test_unknown_provider_is_permanent(): void
    {
        SendGridFake::fake();
        Event::fake([NotificationFailed::class]);

        Notification::sendNow(new Customer('a@example.com'), new InvoiceReady(tweak: fn (EmailMessage $m) => $m->provider('nope')));

        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'EMAIL_SEND_REJECTED');
    }

    public static function transientFailures(): array
    {
        return [
            '500' => [500, 'HTTP 500'],
            '503' => [503, 'HTTP 503'],
            '429' => [429, 'HTTP 429'],
            '401 credentials' => [401, 'HTTP 401'],
            '403 credentials' => [403, 'HTTP 403'],
            'connection error' => [new \RuntimeException('Connection timed out'), 'request failed: Connection timed out'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transientFailures')]
    public function test_transient_provider_failure_fires_notification_failed_and_throws(int|\Throwable $failure, string $message): void
    {
        SendGridFake::fake()->failNext($failure);
        Event::fake([NotificationFailed::class]);

        try {
            Notification::sendNow(new Customer('a@example.com'), new InvoiceReady());
            $this->fail('expected EmailNotificationException');
        } catch (EmailNotificationException $e) {
            $this->assertSame('EMAIL_SEND_FAILED', $e->errorCode());
            $this->assertTrue($e->transient());
            $this->assertStringContainsString($message, $e->getMessage());
        }
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'EMAIL_SEND_FAILED' && ($e->data['transient'] ?? null) === true);
    }

    public function test_suppressed_address_is_skipped(): void
    {
        $fake = SendGridFake::fake();
        Event::fake([NotificationFailed::class]);
        Suppression::create(['email' => 'gone@example.com', 'reason' => 'bounce']);

        Notification::sendNow(new Customer('GONE@example.com'), new InvoiceReady());

        $fake->assertNothingSent();
        Event::assertNotDispatched(NotificationFailed::class);
    }

    public function test_should_queue_notifications_send_nothing_until_the_job_runs(): void
    {
        $fake = SendGridFake::fake();
        Queue::fake();

        Notification::send(new Customer('q@example.com'), new QueuedInvoiceReady());

        $fake->assertNothingSent();
        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) {
            $job->handle(app(\Illuminate\Notifications\ChannelManager::class));

            return $job->channels === ['esolution-email'];
        });
        $fake->assertNotificationSent(QueuedInvoiceReady::class, 'q@example.com');
    }

    public function test_notification_fake_still_works_for_apps(): void
    {
        Notification::fake();

        Notification::send(new Customer('a@example.com'), new InvoiceReady());

        Notification::assertSentTo(new Customer('a@example.com'), InvoiceReady::class, fn ($n, array $channels) => $channels === ['esolution-email']);
    }
}

class Customer
{
    use Notifiable;

    public function __construct(public string|array|null $email) {}

    public function routeNotificationForEsolutionEmail(): string|array|null
    {
        return $this->email;
    }

    public function getKey(): string
    {
        return json_encode($this->email);
    }
}

class MailOnlyCustomer
{
    use Notifiable;

    public function __construct(public string $email) {}
}

class InvoiceReady extends BaseNotification
{
    public function __construct(private array $channels = ['esolution-email'], private ?\Closure $tweak = null) {}

    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toEsolutionEmail(object $notifiable): EmailMessage
    {
        $message = (new EmailMessage)->subject('Invoice INV-1')->html('<p>Your invoice is ready.</p>')
            ->text('Your invoice is ready.')->header('X-Invoice', 'INV-1');

        return $this->tweak ? ($this->tweak)($message) : $message;
    }
}

class QueuedInvoiceReady extends InvoiceReady implements ShouldQueue
{
    use Queueable;
}

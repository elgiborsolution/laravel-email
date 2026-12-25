<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Contracts\MailDriver;
use ESolution\LaravelEmail\Drivers\SendGridDriver;
use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Models\EmailTemplate;
use ESolution\LaravelEmail\Support\MailManager;
use ESolution\LaravelEmail\Tests\TestCase;

class SendEmailJobTest extends TestCase
{
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $driver = new class($this->sent) implements MailDriver {
            public function __construct(private array &$sent) {}
            public function send(array $message): array { $this->sent[] = $message; return ['provider_message_id' => 'm1']; }
        };
        $manager = new class extends MailManager {
            public MailDriver $fake;
            public function __construct() { parent::__construct([]); }
            public function driver(?string $name = null): MailDriver { return $this->fake; }
        };
        $manager->fake = $driver;
        $this->app->instance(MailManager::class, $manager);
    }

    private function recipient(string $name, array $extra = []): BroadcastRecipient
    {
        $tpl = EmailTemplate::create(['name' => 't', 'subject' => 's', 'html' => '<p>Hi {{name}} ({{email}})</p>{{tracking_pixel}}', 'text' => 'Hi {{name}}']);
        $b = Broadcast::create(['name' => 'b', 'template_id' => $tpl->id, 'status' => 'sending']);
        return BroadcastRecipient::create(['broadcast_id' => $b->id, 'email' => 'a@example.com', 'name' => $name, 'token' => 'tok'] + $extra);
    }

    public function test_recipient_data_is_html_escaped(): void
    {
        $r = $this->recipient('<script>alert(1)</script>');
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));

        $html = $this->sent[0]['html'];
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertSame('Hi <script>alert(1)</script>', $this->sent[0]['text']); // plain text stays raw
        $this->assertSame('m1', $r->fresh()->provider_message_id);
    }

    public function test_already_sent_recipient_is_not_sent_again(): void
    {
        $r = $this->recipient('A', ['sent_at' => now()]);
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));
        $this->assertSame([], $this->sent);
    }

    public function test_job_is_never_retried(): void
    {
        $this->assertSame(1, (new SendEmailJob(1, 1))->tries);
    }

    public function test_sendgrid_transport_failure_is_reported_not_swallowed(): void
    {
        $driver = new SendGridDriver(['api_key' => 'SG.secret', 'host' => 'http://127.0.0.1:1', 'timeout' => 2, 'connect_timeout' => 1]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^SendGrid request failed(?!.*SG\.secret)/s');
        $driver->send(['to' => [['email' => 'a@example.com']], 'subject' => 's', 'text' => 'x']);
    }
}

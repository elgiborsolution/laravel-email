<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Contracts\MailDriver;
use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use ESolution\LaravelEmail\Models\EmailTemplate;
use ESolution\LaravelEmail\Support\MailManager;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class BroadcastDeliveryTest extends TestCase
{
    private array $sent = [];
    private ?\Throwable $failWith = null;

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $driver = new class($test) implements MailDriver {
            public function __construct(private $test) {}
            public function send(array $message): array { return $this->test->deliver($message); }
        };
        $manager = new class extends MailManager {
            public MailDriver $fake;
            public function __construct() { parent::__construct([]); }
            public function driver(?string $name = null): MailDriver { return $this->fake; }
        };
        $manager->fake = $driver;
        $this->app->instance(MailManager::class, $manager);
    }

    public function deliver(array $message): array
    {
        if ($this->failWith) {
            throw $this->failWith;
        }
        $this->sent[] = $message;
        return ['provider_message_id' => 'm'.count($this->sent)];
    }

    private function broadcast(string $status = 'sending'): Broadcast
    {
        $tpl = EmailTemplate::create(['name' => 't'.uniqid(), 'subject' => 's', 'html' => '<p>{{name}}</p>']);
        return Broadcast::create(['name' => 'b', 'template_id' => $tpl->id, 'status' => $status]);
    }

    private function recipient(Broadcast $b, string $email = 'a@example.com'): BroadcastRecipient
    {
        return BroadcastRecipient::create(['broadcast_id' => $b->id, 'email' => $email, 'token' => uniqid('t', true)])->fresh();
    }

    public function test_adding_the_same_email_twice_keeps_one_recipient(): void
    {
        $this->userWith(['Email.Broadcasts.Edit']);
        $b = $this->broadcast('draft');
        $uri = "/laravel-email/broadcasts/{$b->id}/recipients";

        $this->postJson($uri, ['recipients' => [['email' => 'A@example.com'], ['email' => 'a@example.com']]])
            ->assertOk()->assertJson(['added' => 1]);
        $this->postJson($uri, ['recipients' => [['email' => 'a@example.com'], ['email' => 'b@example.com']]])
            ->assertOk()->assertJson(['added' => 1]);

        $this->assertSame(['a@example.com', 'b@example.com'],
            BroadcastRecipient::where('broadcast_id', $b->id)->orderBy('email')->pluck('email')->all());
    }

    public function test_database_rejects_duplicate_recipient_rows(): void
    {
        $b = $this->broadcast();
        $this->recipient($b);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->recipient($b);
    }

    public function test_duplicate_jobs_for_one_recipient_send_once(): void
    {
        $r = $this->recipient($this->broadcast());
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));

        $this->assertCount(1, $this->sent);
        $this->assertSame('sent', $r->fresh()->status);
        $this->assertSame('m1', $r->fresh()->provider_message_id);
    }

    public function test_recipient_already_claimed_by_another_worker_is_not_sent(): void
    {
        $r = $this->recipient($this->broadcast());
        $r->update(['status' => 'sending']);
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));
        $this->assertSame([], $this->sent);
    }

    public function test_job_retries_with_backoff(): void
    {
        $job = new SendEmailJob(1, 1);
        $this->assertGreaterThan(1, $job->tries);
        $this->assertNotEmpty($job->backoff);
    }

    public function test_transient_failure_releases_the_recipient_for_retry(): void
    {
        $r = $this->recipient($this->broadcast());
        $this->failWith = new RuntimeException('SendGrid request failed: timeout');

        try {
            (new SendEmailJob($r->broadcast_id, $r->id))->handle($this->app->make(MailManager::class));
            $this->fail('exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('SendGrid request failed: timeout', $e->getMessage());
        }
        $this->assertSame('queued', $r->fresh()->status);

        $this->failWith = null; // next attempt succeeds
        (new SendEmailJob($r->broadcast_id, $r->id))->handle($this->app->make(MailManager::class));
        $this->assertSame('sent', $r->fresh()->status);
        $this->assertCount(1, $this->sent);
    }

    public function test_final_failure_marks_recipient_failed_with_error(): void
    {
        $r = $this->recipient($this->broadcast());
        (new SendEmailJob($r->broadcast_id, $r->id))->failed(new RuntimeException('SendGrid rejected the message (HTTP 500).'));

        $r = $r->fresh();
        $this->assertSame('failed', $r->status);
        $this->assertSame('SendGrid rejected the message (HTTP 500).', $r->error);
        $this->assertNull($r->sent_at);
    }

    public function test_failure_never_downgrades_a_sent_recipient(): void
    {
        $r = $this->recipient($this->broadcast());
        dispatch_sync(new SendEmailJob($r->broadcast_id, $r->id));
        (new SendEmailJob($r->broadcast_id, $r->id))->failed(new RuntimeException('late'));
        $this->assertSame('sent', $r->fresh()->status);
    }

    public function test_requeue_command_redispatches_stale_queued_recipients_of_running_broadcasts(): void
    {
        Queue::fake();
        $running = $this->broadcast('sending');
        $draft = $this->broadcast('draft');
        $stale = $this->recipient($running, 'stale@example.com');
        $fresh = $this->recipient($running, 'fresh@example.com');
        $notStarted = $this->recipient($draft, 'draft@example.com');
        DB::table('le_broadcast_recipients')->whereIn('id', [$stale->id, $notStarted->id])
            ->update(['updated_at' => now()->subHour()]);

        $this->artisan('laravel-email:requeue-stuck', ['--minutes' => 30])->assertSuccessful();

        Queue::assertPushed(SendEmailJob::class, 1);
        Queue::assertPushed(SendEmailJob::class, fn ($job) => $job->recipientId === $stale->id);
    }

    public function test_migration_dedupes_existing_recipients_and_keeps_the_sent_row(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_26_000000_add_delivery_status_to_le_broadcast_recipients_table.php';
        $migration->down();

        $b = $this->broadcast();
        $row = fn (string $token, $sentAt) => DB::table('le_broadcast_recipients')->insertGetId([
            'broadcast_id' => $b->id, 'email' => 'dup@example.com', 'token' => $token,
            'sent_at' => $sentAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row('t1', null);
        $sent = $row('t2', now());
        $other = $row('t3', null);
        DB::table('le_email_events')->insert(['recipient_id' => $other, 'event' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertSame([$sent], DB::table('le_broadcast_recipients')->pluck('id')->all());
        $this->assertSame('sent', DB::table('le_broadcast_recipients')->value('status'));
        $this->assertSame($sent, DB::table('le_email_events')->value('recipient_id'));
    }
}

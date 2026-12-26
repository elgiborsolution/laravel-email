<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Models\EmailEvent;
use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Facades\DB;

class WebhookStaleRecipientTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        // PostgreSQL always enforces FKs; make SQLite do the same (set at connect time: PRAGMA is a no-op inside
        // RefreshDatabase's transaction).
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('esolution_email.webhook.verify', false);
    }

    public function test_unknown_recipient_and_broadcast_ids_are_stored_as_null(): void
    {
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);

        $this->postJson('/laravel-email/webhook/sendgrid', [
            ['event' => 'bounce', 'email' => 'gone@example.com', 'recipient_id' => 999999, 'broadcast_id' => 888888, 'sg_event_id' => 'e1'],
        ])->assertOk();

        $ev = EmailEvent::sole();
        $this->assertNull($ev->recipient_id);
        $this->assertNull($ev->broadcast_id);
        $this->assertSame('bounce', Suppression::where('email', 'gone@example.com')->value('reason'));
    }
}

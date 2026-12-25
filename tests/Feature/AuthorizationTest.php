<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\EmailTemplate;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class AuthorizationTest extends TestCase
{
    public static function adminRoutes(): array
    {
        return [
            ['get', '/laravel-email/templates', 'Email.Templates.View'],
            ['post', '/laravel-email/templates', 'Email.Templates.Create'],
            ['post', '/laravel-email/broadcasts', 'Email.Broadcasts.Create'],
            ['post', '/laravel-email/broadcasts/1/recipients', 'Email.Broadcasts.Edit'],
            ['post', '/laravel-email/broadcasts/1/start', 'Email.Broadcasts.Send'],
            ['get', '/laravel-email/suppressions', 'Email.Suppressions.View'],
            ['post', '/laravel-email/suppressions', 'Email.Suppressions.Create'],
            ['delete', '/laravel-email/suppressions/1', 'Email.Suppressions.Delete'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_guests_are_rejected(string $method, string $uri, string $permission): void
    {
        $this->json($method, $uri)->assertUnauthorized();
    }

    #[DataProvider('adminRoutes')]
    public function test_users_without_the_permission_are_forbidden(string $method, string $uri, string $permission): void
    {
        $this->broadcastWithRecipients(0); // id 1, so route-model binding resolves
        \ESolution\LaravelEmail\Models\Suppression::create(['email' => 'x@example.com', 'reason' => 'manual']);
        $this->userWith(['Some.Other.Permission']);
        $this->json($method, $uri)->assertForbidden();
    }

    public function test_user_with_permission_can_create_template(): void
    {
        $this->userWith(['Email.Templates.Create']);
        $this->postJson('/laravel-email/templates', ['name' => 'w', 'subject' => 'Hi'])->assertCreated();
    }

    public function test_broadcast_can_only_be_started_once(): void
    {
        Queue::fake();
        $this->userWith(['Email.Broadcasts.Send']);
        $b = $this->broadcastWithRecipients(3);

        $this->postJson("/laravel-email/broadcasts/{$b->id}/start")->assertOk()->assertJson(['queued' => 3]);
        $this->postJson("/laravel-email/broadcasts/{$b->id}/start")->assertStatus(409);

        Queue::assertPushed(SendEmailJob::class, 3);
    }

    public function test_mass_send_endpoints_are_rate_limited(): void
    {
        Queue::fake();
        $this->userWith(['Email.Broadcasts.Send']);
        $b = $this->broadcastWithRecipients(1);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/laravel-email/broadcasts/{$b->id}/start");
        }
        $this->postJson("/laravel-email/broadcasts/{$b->id}/start")->assertStatus(429);
    }

    private function broadcastWithRecipients(int $n): Broadcast
    {
        $tpl = EmailTemplate::create(['name' => 't', 'subject' => 's', 'html' => '<p>{{name}}</p>']);
        $b = Broadcast::create(['name' => 'b', 'template_id' => $tpl->id, 'status' => 'draft']);
        for ($i = 0; $i < $n; $i++) {
            $b->newQuery()->getConnection()->table('le_broadcast_recipients')->insert([
                'broadcast_id' => $b->id, 'email' => "u$i@example.com", 'token' => "tok$i",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return $b;
    }
}

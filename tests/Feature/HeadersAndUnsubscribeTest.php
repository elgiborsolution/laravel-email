<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\EmailTemplate;
use ESolution\LaravelEmail\Models\Suppression;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class HeadersAndUnsubscribeTest extends TestCase
{
    private function createBroadcast(array $headers)
    {
        $this->userWith(['Email.Broadcasts.Create']);
        $tpl = EmailTemplate::create(['name' => 't', 'subject' => 's']);

        return $this->postJson('/laravel-email/broadcasts', ['name' => 'b', 'template_id' => $tpl->id, 'headers' => $headers]);
    }

    public static function badHeaders(): array
    {
        return [
            'bcc' => [['Bcc' => 'x@evil.test']],
            'case-insensitive' => [['reply-TO' => 'x@evil.test']],
            'content-*' => [['Content-Type' => 'text/html']],
            'mime' => [['MIME-Version' => '1.0']],
            'list-unsubscribe' => [['List-Unsubscribe' => '<https://evil.test>']],
            'bad name' => [['X Foo:' => 'v']],
            'crlf value' => [['X-Campaign' => "a\r\nBcc: x@evil.test"]],
        ];
    }

    #[DataProvider('badHeaders')]
    public function test_unsafe_custom_headers_are_rejected(array $headers): void
    {
        $this->createBroadcast($headers)->assertUnprocessable();
        $this->assertSame(0, Broadcast::count());
    }

    public function test_safe_custom_header_is_accepted(): void
    {
        $this->createBroadcast(['X-Campaign' => 'xmas-2026'])->assertCreated();
    }

    private function recipientToken(): string
    {
        $tpl = EmailTemplate::create(['name' => 'u', 'subject' => 's']);
        $b = Broadcast::create(['name' => 'b', 'template_id' => $tpl->id]);
        DB::table('le_broadcast_recipients')->insert(['broadcast_id' => $b->id, 'email' => 'a@example.com', 'token' => 'tok-u', 'created_at' => now(), 'updated_at' => now()]);

        return 'tok-u';
    }

    public function test_get_unsubscribe_only_shows_confirmation(): void
    {
        $token = $this->recipientToken();

        $this->get("/laravel-email/u/$token")->assertOk()->assertSee('method="post"', false);

        $this->assertSame(0, Suppression::count());
    }

    public function test_post_unsubscribe_suppresses(): void
    {
        $token = $this->recipientToken();

        $this->post("/laravel-email/u/$token", ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame('unsubscribe', Suppression::where('email', 'a@example.com')->value('reason'));
    }

    /** Pixel and unsubscribe pages are public webhooks() routes: never enveloped (GIF / HTML / text in both modes). */
    public function test_pixel_and_unsubscribe_stay_unenveloped_with_the_envelope_on(): void
    {
        $token = $this->recipientToken();
        $calls = [
            'pixel' => fn () => $this->get("/laravel-email/t/$token"),
            'pixel_unknown_token' => fn () => $this->get('/laravel-email/t/nope'),
            'confirm' => fn () => $this->get("/laravel-email/u/$token"),
            'unsubscribe' => fn () => $this->post("/laravel-email/u/$token", ['List-Unsubscribe' => 'One-Click']),
        ];
        $capture = function () use ($calls): array {
            return array_map(function ($call) {
                $r = $call();

                return [$r->getStatusCode(), $r->headers->get('Content-Type'), $r->getContent()];
            }, $calls);
        };

        $off = $capture();
        config(['elgibor.responses.envelope' => true]);
        $on = $capture();

        $this->assertSame($off, $on);
        $this->assertSame([200, 'image/gif'], array_slice($on['pixel'], 0, 2));
        $this->assertStringStartsWith('GIF89a', $on['pixel'][2]);
        $this->assertStringContainsString('method="post"', $on['confirm'][2]);
        $this->assertSame('You have been unsubscribed.', $on['unsubscribe'][2]);

        // Not marked as package API routes, so laravel-support never renders their errors (e.g. 429) as the envelope.
        foreach (['laravel_email.track', 'laravel_email.unsubscribe.confirm', 'laravel_email.unsubscribe'] as $name) {
            $this->assertNull(Route::getRoutes()->getByName($name)->getAction(PackageRoutes::ACTION), $name);
        }
        $admin = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'laravel-email/templates');
        $this->assertSame('esolution_email', $admin->getAction(PackageRoutes::ACTION), 'control: admin routes are marked');
    }
}

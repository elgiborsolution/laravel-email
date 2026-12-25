<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\EmailTemplate;
use ESolution\LaravelEmail\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class HeaderFieldInjectionTest extends TestCase
{
    public static function templateFields(): array
    {
        return [
            'subject CRLF' => ['subject', "Hi\r\nBcc: x@evil.test"],
            'subject LF' => ['subject', "Hi\nBcc: x@evil.test"],
            'from_name' => ['from_name', "Shop\r\nBcc: x@evil.test"],
            'from_email' => ['from_email', "a@example.com\r\nBcc: x@evil.test"],
        ];
    }

    #[DataProvider('templateFields')]
    public function test_template_header_fields_reject_line_breaks(string $field, string $value): void
    {
        $this->userWith(['Email.Templates.Create']);

        $this->postJson('/laravel-email/templates', [$field => $value] + ['name' => 't', 'subject' => 'Hi'])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, EmailTemplate::count());
    }

    public function test_recipient_name_rejects_line_breaks(): void
    {
        $this->userWith(['Email.Broadcasts.Edit']);
        $tpl = EmailTemplate::create(['name' => 't', 'subject' => 's']);
        $b = Broadcast::create(['name' => 'b', 'template_id' => $tpl->id]);

        $this->postJson("/laravel-email/broadcasts/{$b->id}/recipients", [
            'recipients' => [['email' => 'a@example.com', 'name' => "A\r\nBcc: x@evil.test"]],
        ])->assertUnprocessable()->assertJsonValidationErrors('recipients.0.name');
    }
}

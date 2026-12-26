<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of every JSON endpoint, recorded from 2.4.0 (before the envelope existed).
 * With the envelope off the package must answer byte-identically (status + raw body).
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    /** Provider formats: identical in both modes. */
    private const WEBHOOK_CASES = ['webhook_401', 'webhook_200'];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.debug', false);
        $app['config']->set('esolution_email.webhook.verify', true);
        $app['config']->set('esolution_email.webhook.sendgrid_public_key', null);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        Carbon::setTestNow('2026-12-01 10:00:00');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the 2.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old body -> data, paginator -> data + meta, error -> message).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        foreach ($this->scenario() as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            if (in_array($case, self::WEBHOOK_CASES, true)) {
                $this->assertSame($legacy[$case]['body'], $response['body'], "webhook body unchanged: {$case}");

                continue;
            }
            $this->assertSame(self::envelopeOf($legacy[$case]), json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            if (isset($old['current_page'], $old['total'])) {
                return ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['current_page'], 'per_page' => $old['per_page'], 'total' => $old['total'], 'last_page' => $old['last_page']]];
            }

            return ['status' => $status, 'message' => $reason, 'data' => $old, 'errors' => null];
        }

        $message = match (true) {
            $status === 401 => 'Unauthenticated.',
            $status === 404 => 'Not found.', // model binding misses never name the model
            default => $old['message'] ?? $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => $old['errors'] ?? null];
    }

    public function test_off_mode_server_errors_keep_laravels_default_body(): void
    {
        $this->failingTemplateIndex()->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    }

    public function test_on_mode_hides_server_errors_and_keeps_host_routes_unchanged(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $this->failingTemplateIndex()
            ->assertStatus(500)->assertExactJson(['status' => 500, 'message' => 'Server error.', 'data' => null, 'errors' => null]);

        Route::middleware('api')->get('host/missing', fn () => abort(404, 'host says no'));
        $this->getJson('/host/missing')->assertStatus(404)->assertExactJson(['message' => 'host says no']);
    }

    private function failingTemplateIndex(): TestResponse
    {
        $this->userWith(['Email.Templates.View']);
        \Illuminate\Support\Facades\Schema::drop('le_email_templates');

        return $this->getJson('/laravel-email/templates');
    }

    /**
     * Calls every JSON endpoint (success and error shapes) in a fixed order with fixed ids and clock.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $id = fn (TestResponse $r) => $r->json('data.id') ?? $r->json('id'); // on / off mode
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };
        $all = ['Email.Templates.View', 'Email.Templates.Create', 'Email.Broadcasts.Create', 'Email.Broadcasts.Edit',
            'Email.Broadcasts.Send', 'Email.Suppressions.View', 'Email.Suppressions.Create', 'Email.Suppressions.Delete'];

        $rec('unauthenticated_401', $this->getJson('/laravel-email/templates'));
        $this->userWith(['Some.Other.Permission']);
        $rec('forbidden_403', $this->getJson('/laravel-email/templates'));

        $this->userWith($all);
        $template = $id($rec('template_store_201', $this->postJson('/laravel-email/templates', [
            'name' => 'welcome', 'subject' => 'Hi {{name}}', 'html' => '<p>Hi</p>', 'text' => 'Hi',
        ])));
        $rec('template_store_422', $this->postJson('/laravel-email/templates', ['name' => 'welcome']));
        $rec('templates_index_200', $this->getJson('/laravel-email/templates'));

        $broadcast = $id($rec('broadcast_create_201', $this->postJson('/laravel-email/broadcasts', [
            'name' => 'Launch', 'template_id' => $template, 'headers' => ['X-Campaign' => 'launch'], 'custom_args' => ['c' => '1'],
        ])));
        $rec('broadcast_create_422', $this->postJson('/laravel-email/broadcasts', ['name' => 'x', 'template_id' => $template, 'headers' => ['From' => 'evil']]));
        $rec('recipients_add_200', $this->postJson("/laravel-email/broadcasts/{$broadcast}/recipients", [
            'recipients' => [['email' => 'Ana@example.com', 'name' => 'Ana'], ['email' => 'bo@example.com']],
        ]));
        $rec('recipients_add_422', $this->postJson("/laravel-email/broadcasts/{$broadcast}/recipients", []));
        $rec('recipients_add_404', $this->postJson('/laravel-email/broadcasts/999/recipients', ['recipients' => [['email' => 'a@example.com']]]));
        $rec('start_200', $this->postJson("/laravel-email/broadcasts/{$broadcast}/start"));
        $rec('start_409', $this->postJson("/laravel-email/broadcasts/{$broadcast}/start"));

        $suppression = $id($rec('suppression_store_201', $this->postJson('/laravel-email/suppressions', ['email' => 'Spam@example.com'])));
        $rec('suppression_store_200_existing', $this->postJson('/laravel-email/suppressions', ['email' => 'spam@example.com', 'reason' => 'spam']));
        $rec('suppression_store_422', $this->postJson('/laravel-email/suppressions', ['email' => 'nope', 'reason' => 'other']));
        $rec('suppressions_index_200', $this->getJson('/laravel-email/suppressions?q=spam'));
        $rec('suppression_destroy_200', $this->deleteJson("/laravel-email/suppressions/{$suppression}"));
        $rec('suppression_destroy_404', $this->deleteJson("/laravel-email/suppressions/{$suppression}"));

        // SendGrid webhook: provider format, never enveloped.
        $rec('webhook_401', $this->postJson('/laravel-email/webhook/sendgrid', [['event' => 'open']]));
        config(['esolution_email.webhook.verify' => false]);
        $rec('webhook_200', $this->postJson('/laravel-email/webhook/sendgrid', [['event' => 'open', 'sg_event_id' => 'e1']]));

        return $out;
    }
}

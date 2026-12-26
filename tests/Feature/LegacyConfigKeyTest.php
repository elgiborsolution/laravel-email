<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Tests\TestCase;

class LegacyConfigKeyTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        // An app that published the pre-2.2 config/laravel_email.php (partial: only what it changed).
        $app['config']->set('laravel_email', [
            'max_recipients_per_request' => 5,
            'permissions' => ['templates_view' => 'Mail.Templates.Read'],
            'routes' => ['middleware' => ['api']], // relaxed per README
        ]);
    }

    public function test_old_published_key_overrides_new_key_and_keeps_other_defaults(): void
    {
        $this->assertSame(5, config('esolution_email.max_recipients_per_request'));
        $this->assertSame('Mail.Templates.Read', config('esolution_email.permissions.templates_view'));
        $this->assertSame('Email.Templates.Create', config('esolution_email.permissions.templates_create'));
        $this->assertSame(300, config('esolution_email.webhook.tolerance'));
        // Lists replace wholesale (not index-merged), so a shortened middleware list stays as published.
        $this->assertSame(['api'], config('esolution_email.routes.middleware'));
        $this->assertSame(['api'], config('esolution_email.routes.webhook_middleware'));
    }

    public function test_old_key_value_takes_effect_in_routes(): void
    {
        $this->userWith(['Mail.Templates.Read']);
        $this->getJson('/laravel-email/templates')->assertOk();
    }
}

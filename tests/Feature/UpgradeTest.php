<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\LaravelEmail\LaravelEmailServiceProvider;
use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 3.0 breaks: the laravel_email shim is gone (fails loudly), routes.enabled, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new LaravelEmailServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    public function test_published_laravel_email_config_fails_except_in_maintenance_commands(): void
    {
        // An app still shipping the pre-2.2 config/laravel_email.php.
        config(['laravel_email' => ['max_recipients_per_request' => 5]]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('config laravel_email: move values to config/esolution_email.php and delete config/laravel_email.php', $e->getMessage());
        }

        foreach (['laravel-email:requeue-stuck', 'queue:work', 'route:cache', 'config:cache'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'laravel-email:install');
        $this->bootProviderAgain(console: true, command: 'package:discover');
        Log::shouldHaveReceived('warning')->twice();
        // No merge shim any more: the old file's values are ignored.
        $this->assertSame(1000, config('esolution_email.max_recipients_per_request'));
    }

    public function test_old_config_only_warns_while_its_own_install_command_runs(): void
    {
        // Declared in register() via LegacyConfig::installCommand(): any other install command still throws.
        Log::spy();
        foreach ([['laravel_email' => ['max_recipients_per_request' => 5]], ['esolution_email.routes' => ['enabled' => true]]] as $old) {
            config($old);
            foreach (['whatsapp:install', 'gosend:install', 'migrate'] as $command) {
                try {
                    $this->bootProviderAgain(console: true, command: $command);
                    $this->fail("expected LegacyConfigException in {$command}");
                } catch (LegacyConfigException) {
                }
            }

            $this->bootProviderAgain(console: true, command: 'laravel-email:install');
            config(['laravel_email' => null, 'esolution_email.routes' => ['enabled' => true, 'prefix' => 'laravel-email']]);
        }
        // laravel_email: one warning; routes block without prefix: one per route group. Only in laravel-email:install.
        Log::shouldHaveReceived('warning')->atLeast()->twice();
    }

    public function test_without_laravel_email_config_nothing_is_reported(): void
    {
        Log::spy();
        $this->bootProviderAgain(console: false);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_prefix_and_disabling_come_from_config(): void
    {
        Route::setRoutes(new RouteCollection);
        config(['esolution_email.routes.prefix' => '/mail/']);
        $this->bootProviderAgain(console: true);
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();
        $this->assertContains('mail/templates', $uris);
        $this->assertContains('mail/webhook/sendgrid', $uris);
        $this->assertContains('mail/t/{token}', $uris);

        Route::setRoutes(new RouteCollection);
        config(['esolution_email.routes' => ['enabled' => false]]);
        $this->bootProviderAgain(console: true);
        $this->assertCount(0, Route::getRoutes());
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('esolution_email.php');
        File::delete($target);

        try {
            $this->artisan('laravel-email:install')
                ->expectsOutputToContain('Email.Templates.View')
                ->expectsOutputToContain('SENDGRID_WEBHOOK_PUBLIC_KEY')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('laravel-email:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('laravel-email:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }
}

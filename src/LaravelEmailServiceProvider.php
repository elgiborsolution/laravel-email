<?php

namespace ESolution\LaravelEmail;

use ElgiborSolution\Support\Config\LegacyConfig;
use ESolution\LaravelEmail\Notifications\EmailChannel;
use ESolution\LaravelEmail\Support\MailManager;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\ServiceProvider;

class LaravelEmailServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config/esolution_email.php', 'esolution_email');
        // Old config only warns while laravel-email:install runs: the removed laravel_email file and the routes block.
        LegacyConfig::installCommand('laravel_email', 'laravel-email:install');
        LegacyConfig::installCommand('esolution_email', 'laravel-email:install');

        $this->app->singleton(MailManager::class, function($app){
            return new MailManager(config('esolution_email'));
        });

        // Notification channel `esolution-email` (the class name EmailChannel::class works too).
        $this->callAfterResolving(ChannelManager::class, function (ChannelManager $channels) {
            $channels->extend(EmailChannel::NAME, fn ($app) => $app->make(EmailChannel::class));
        });
    }

    public function boot()
    {
        // Removed in 3.0 (UPGRADE.md): a published config/laravel_email.php fails loudly (maintenance commands warn).
        LegacyConfig::assertAbsent('elgibor-solution/laravel-email', 'laravel_email', [
            '' => 'move values to config/esolution_email.php and delete config/laravel_email.php',
        ]);

        $this->publishes([
            __DIR__.'/../config/esolution_email.php' => config_path('esolution_email.php'),
        ], 'laravel-email-config');

        $this->publishes([
            __DIR__.'/../database/migrations/' => database_path('migrations'),
        ], 'laravel-email-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\RequeueStuckRecipients::class, Console\InstallCommand::class]);
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}

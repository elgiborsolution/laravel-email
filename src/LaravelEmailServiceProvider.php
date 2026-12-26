<?php

namespace ESolution\LaravelEmail;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use ESolution\LaravelEmail\Support\MailManager;

class LaravelEmailServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../config/esolution_email.php', 'esolution_email');

        $this->app->singleton(MailManager::class, function($app){
            return new MailManager(config('esolution_email'));
        });
    }

    public function boot()
    {
        // Deprecated: an app config published before 2.2 (config/laravel_email.php) still wins. Removed in 3.0.
        if (is_array($old = config('laravel_email'))) {
            // Console only (deploys, migrate) so busy apps don't log on every request.
            if ($this->app->runningInConsole() && file_exists($this->app->configPath('esolution_email.php'))) {
                Log::warning('laravel-email: both config/laravel_email.php (deprecated) and config/esolution_email.php exist; values from laravel_email.php win. Merge them into esolution_email.php and delete laravel_email.php.');
            }
            config(['esolution_email' => self::mergeConfig(config('esolution_email', []), $old)]);
        }

        $this->publishes([
            __DIR__.'/../config/esolution_email.php' => config_path('esolution_email.php'),
        ], 'laravel-email-config');

        $this->publishes([
            __DIR__.'/../database/migrations/' => database_path('migrations'),
        ], 'laravel-email-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\RequeueStuckRecipients::class]);
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /** Recursive replace, but lists (e.g. middleware) replace wholesale instead of being merged by index. */
    private static function mergeConfig(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            $base[$k] = is_array($v) && !array_is_list($v) && is_array($base[$k] ?? null) ? self::mergeConfig($base[$k], $v) : $v;
        }

        return $base;
    }
}

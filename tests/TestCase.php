<?php

namespace ESolution\LaravelEmail\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\LaravelEmail\LaravelEmailServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app)
    {
        return [SupportServiceProvider::class, LaravelEmailServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
    }

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /** Authenticated API user holding exactly the given abilities. */
    protected function userWith(array $abilities): User
    {
        Gate::before(fn ($user, $ability) => in_array($ability, $user->abilities ?? [], true) ?: null);

        $user = (new User())->forceFill(['id' => 1, 'abilities' => $abilities]);
        $this->actingAs($user, 'api');

        return $user;
    }
}

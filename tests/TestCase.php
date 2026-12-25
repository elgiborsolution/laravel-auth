<?php

namespace ElgiborSolution\Authentication\Tests;

use ElgiborSolution\Authentication\Providers\AuthenticationServiceProvider;
use Illuminate\Foundation\Auth\User as Authenticatable;
use ElgiborSolution\Authentication\Traits\HasCustomRole;
use Orchestra\Testbench\TestCase as BaseTestCase;

class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app)
    {
        return [AuthenticationServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users.model', TestUser::class);
    }

    protected function defineDatabaseMigrations()
    {
        $this->loadLaravelMigrations();
        // migrate directly (no rollback on teardown: the uuid migration's down() can't run on SQLite)
        $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../database/migrations'), '--realpath' => true])->run();
    }
}

class TestUser extends Authenticatable
{
    use HasCustomRole;

    protected $table = 'users';

    protected $guarded = [];
}

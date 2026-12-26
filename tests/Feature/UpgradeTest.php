<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Providers\AuthenticationServiceProvider;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

/** 3.0 breaks: removed keys fail loudly, routes config shape, authentication:install. */
class UpgradeTest extends TestCase
{
    /** The removed keys exactly as a 2.x published config/authentication.php shipped them. */
    private const OLD_DEFAULTS = [
        'authentication.prefix' => 'api/auth',
        'authentication.middleware' => ['api'],
        'authentication.two_factor.path' => 'api/login/two-factor',
        'authentication.two_step_login.tenant_login_path' => 'api/tenant-login',
    ];

    /** Re-run boot() on a fresh route table; $command = artisan command in argv (maintenance commands only warn). */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        $this->app->instance('router', $router = new Router($this->app['events'], $this->app));
        Route::swap($router);
        try {
            (new AuthenticationServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    /** @return list<string> */
    private function uris(): array
    {
        return collect(Route::getRoutes()->getRoutes())->map->uri()->sort()->values()->all();
    }

    public function test_untouched_2x_published_config_is_inert_and_keeps_every_url(): void
    {
        // A 2.x published file replaces the two_factor / two_step_login arrays (no `uri` keys) and has no `routes`.
        config(self::OLD_DEFAULTS + ['authentication.two_step_login.enabled' => true]);
        config(['authentication.two_factor' => ['enabled' => 'auto', 'challenge_ttl' => 300, 'max_attempts' => 5, 'path' => 'api/login/two-factor']]);
        config(['authentication.two_step_login' => ['enabled' => true, 'tenant_login_path' => 'api/tenant-login', 'tenant_relation' => 'tenants']]);

        $this->bootProviderAgain(console: false);

        $this->assertContains('api/login', $this->uris());
        $this->assertContains('api/login/two-factor', $this->uris());
        $this->assertContains('api/tenant-login', $this->uris());
        $this->assertContains('api/roles/{role}', $this->uris());
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'authentication.middleware' => ['api', 'tenant'],
            'authentication.two_factor.path' => 'auth/2fa',
            'authentication.two_step_login.tenant_login_path' => 'auth/tenant',
            'authentication.prefix' => 'api/v2',
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('authentication.middleware: moved to routes.middleware', $e->getMessage());
            $this->assertStringContainsString('authentication.two_factor.path: renamed to two_factor.uri', $e->getMessage());
            $this->assertStringContainsString('authentication.two_step_login.tenant_login_path: renamed to two_step_login.tenant_login_uri', $e->getMessage());
            $this->assertStringContainsString('authentication.prefix', $e->getMessage());
        }

        // Only this package's declared install command warns, not any other `*:install`.
        foreach (['route:cache', 'optimize', 'config:cache', 'queue:work', 'authentication:sync-permissions', '2fa:install', 'other:install'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
                $this->addToAssertionCount(1);
            }
        }

        Log::spy();
        foreach (['package:discover', 'authentication:install'] as $command) {
            $this->bootProviderAgain(console: true, command: $command);
        }
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_routes_block_without_prefix_fails_route_cache_and_registers_nothing_in_maintenance_commands(): void
    {
        config(['authentication.routes' => ['enabled' => true, 'middleware' => ['api']]]);

        foreach (['route:cache', 'other:install'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("{$command} must not run with a route table without the package routes");
            } catch (LegacyConfigException $e) {
                $this->assertStringContainsString('authentication.routes.prefix', $e->getMessage());
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'authentication:install');
        Log::shouldHaveReceived('warning')->once();

        try {
            $this->bootProviderAgain(console: true, command: 'route:cache');
            $this->fail('route:cache must not write a route table without the package routes');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('authentication.routes.prefix', $e->getMessage());
        }

        Log::spy();
        $this->bootProviderAgain(console: true);
        $this->assertSame([], $this->uris());
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_prefix_paths_and_disabling_come_from_config(): void
    {
        config([
            'authentication.routes.prefix' => '/auth/',
            'authentication.routes.middleware' => ['api', 'custom'],
            'authentication.two_factor.uri' => 'login/verify',
            'authentication.two_step_login.enabled' => true,
            'authentication.two_step_login.tenant_login_uri' => 'switch-tenant',
        ]);
        $this->bootProviderAgain(console: true);

        $this->assertContains('auth/login', $this->uris());
        $this->assertContains('auth/login/verify', $this->uris());
        $this->assertContains('auth/switch-tenant', $this->uris());
        $this->assertContains('auth/me', $this->uris());
        $login = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'auth/login');
        $this->assertSame(['api', 'custom', 'throttle:5,1'], $login->gatherMiddleware());

        config(['authentication.routes.enabled' => false]);
        $this->bootProviderAgain(console: false);
        $this->assertSame([], $this->uris());
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $config = config_path('authentication.php');
        $migrations = database_path('migrations');
        // Passport already set up (skips passport:install, which would generate keys and prompt).
        $oauth = $migrations.'/2020_01_01_000000_create_oauth_clients_table.php';
        $authConfig = config_path('auth.php');
        $authConfigBefore = file_get_contents($authConfig);
        $before = File::files($migrations);
        File::put($oauth, '<?php');
        config(['passport.private_key' => 'test-key']); // keys "exist": never generated

        try {
            $run = fn (array $options = []) => $this->artisan('authentication:install', $options)
                ->expectsConfirmation('Are you using stancl/tenancy for multi-tenancy?', 'no')
                ->expectsOutputToContain('authentication:sync-permissions')
                ->assertSuccessful();

            $run();
            $this->assertFileExists($config);
            $published = count(File::files($migrations));
            $this->assertGreaterThan(count($before) + 1, $published);

            file_put_contents($config, "<?php return ['edited' => true];\n");
            $run();
            $this->assertStringContainsString('edited', (string) file_get_contents($config));
            $this->assertCount($published, File::files($migrations), 'no duplicate migrations');

            $run(['--force' => true]);
            $this->assertStringNotContainsString('edited', (string) file_get_contents($config));
            $this->assertCount($published, File::files($migrations));
        } finally {
            File::delete($config);
            foreach (File::files($migrations) as $file) {
                if (! in_array($file->getPathname(), array_map(fn ($f) => $f->getPathname(), $before), true)) {
                    File::delete($file->getPathname());
                }
            }
            file_put_contents($authConfig, $authConfigBefore);
        }
    }

    public function test_install_never_overwrites_passport_keys_or_creates_a_second_personal_client(): void
    {
        $keys = sys_get_temp_dir().'/auth-install-keys-'.uniqid();
        File::ensureDirectoryExists($keys);
        File::put($keys.'/oauth-private.key', 'PRIVATE');
        File::put($keys.'/oauth-public.key', 'PUBLIC');
        Passport::loadKeysFrom($keys);
        $oauth = database_path('migrations/2020_01_01_000000_create_oauth_clients_table.php');
        File::put($oauth, '<?php');
        Schema::create('oauth_clients', function ($t) {
            $t->id();
            $t->string('name');
            $t->text('grant_types');
            $t->boolean('revoked')->default(false);
        });
        DB::table('oauth_clients')->insert(['name' => 'app', 'grant_types' => '["personal_access"]']);
        $authConfig = config_path('auth.php');
        $authConfigBefore = file_get_contents($authConfig);

        try {
            foreach ([[], ['--force' => true]] as $options) {
                $this->artisan('authentication:install', $options)
                    ->expectsConfirmation('Are you using stancl/tenancy for multi-tenancy?', 'no')
                    ->expectsOutputToContain('Passport keys already exist')
                    ->expectsOutputToContain('Personal access client already exists')
                    ->assertSuccessful();
            }

            $this->assertSame('PRIVATE', file_get_contents($keys.'/oauth-private.key'));
            $this->assertSame('PUBLIC', file_get_contents($keys.'/oauth-public.key'));
            $this->assertSame(1, DB::table('oauth_clients')->count());
        } finally {
            Passport::$keyPath = null;
            File::deleteDirectory($keys);
            File::delete($oauth);
            File::delete(config_path('authentication.php'));
            $this->deletePublishedPackageMigrations();
            file_put_contents($authConfig, $authConfigBefore);
        }
    }

    public function test_install_with_configured_key_generates_no_key_files_and_defers_the_client_until_migrated(): void
    {
        $keys = sys_get_temp_dir().'/auth-install-keys-'.uniqid();
        File::ensureDirectoryExists($keys);
        Passport::loadKeysFrom($keys);
        config(['passport.private_key' => '-----BEGIN PRIVATE KEY-----']);
        $oauth = database_path('migrations/2020_01_01_000000_create_oauth_clients_table.php');
        File::put($oauth, '<?php');
        $authConfig = config_path('auth.php');
        $authConfigBefore = file_get_contents($authConfig);

        try {
            $this->artisan('authentication:install')
                ->expectsConfirmation('Are you using stancl/tenancy for multi-tenancy?', 'no')
                ->expectsOutputToContain('Passport keys already exist')
                ->expectsOutputToContain('passport:client --personal')
                ->assertSuccessful();

            $this->assertSame([], File::files($keys));
        } finally {
            Passport::$keyPath = null;
            File::deleteDirectory($keys);
            File::delete($oauth);
            File::delete(config_path('authentication.php'));
            $this->deletePublishedPackageMigrations();
            file_put_contents($authConfig, $authConfigBefore);
        }
    }

    public function test_first_tenancy_install_keeps_existing_passport_keys(): void
    {
        $keys = sys_get_temp_dir().'/auth-install-keys-'.uniqid();
        File::ensureDirectoryExists($keys);
        File::put($keys.'/oauth-private.key', 'PRIVATE');
        File::put($keys.'/oauth-public.key', 'PUBLIC');
        Passport::loadKeysFrom($keys);
        $authConfig = config_path('auth.php');
        $authConfigBefore = file_get_contents($authConfig);
        $passportConfig = config_path('passport.php');
        $hadPassportConfig = file_exists($passportConfig);

        try {
            $this->artisan('authentication:install')
                ->expectsConfirmation('Are you using stancl/tenancy for multi-tenancy?', 'yes')
                ->expectsOutputToContain('Passport keys already exist')
                ->assertSuccessful();

            $this->assertSame('PRIVATE', file_get_contents($keys.'/oauth-private.key'));
            $this->assertSame([], glob(database_path('migrations/*create_oauth_*')), 'Passport migrations live in migrations/tenant');
        } finally {
            Passport::$keyPath = null;
            File::deleteDirectory($keys);
            File::deleteDirectory(database_path('migrations/tenant'));
            File::delete(config_path('authentication.php'));
            $hadPassportConfig || File::delete($passportConfig);
            $this->deletePublishedPackageMigrations();
            file_put_contents($authConfig, $authConfigBefore);
        }
    }

    private function deletePublishedPackageMigrations(): void
    {
        foreach (File::files(__DIR__.'/../../database/migrations') as $file) {
            File::delete(database_path('migrations/'.$file->getFilename()));
        }
    }

    public function test_old_install_command_name_is_gone(): void
    {
        $this->assertArrayHasKey('authentication:install', \Illuminate\Support\Facades\Artisan::all());
        $this->assertArrayNotHasKey('elgibor-auth:install', \Illuminate\Support\Facades\Artisan::all());
    }
}

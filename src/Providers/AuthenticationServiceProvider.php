<?php

namespace ElgiborSolution\Authentication\Providers;

use ElgiborSolution\Authentication\Console\InstallCommand;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use ElgiborSolution\Authentication\Console\SyncMenuCommand;
use ElgiborSolution\Authentication\Console\SyncPermissionsCommand;
use ElgiborSolution\Authentication\Contracts\MenuResolver;
use ElgiborSolution\Authentication\Menu\DefaultMenuResolver;
use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Provisioning\UserProvisioner;
use ElgiborSolution\Authentication\TwoFactor\Laravel2FAProvider;
use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\Laravel2FA\Services\TwoFAService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AuthenticationServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../config/authentication.php', 'authentication'
        );

        // A config published before 3.1 has none of the menu abilities (mergeConfigFrom is shallow): add those
        // three only, so keys an app removed on purpose stay removed.
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            $permissions = (array) config('authentication.permissions', []);
            $menu = ['menus_view' => 'System.Menus.View', 'menus_edit' => 'System.Menus.Edit', 'menus_manage' => 'System.Menus.Manage'];
            if (array_intersect_key($menu, $permissions) === []) {
                $permissions += $menu;
            }
            // 3.2: a config published before has no resend-activation ability.
            $permissions += ['users_resend_activation' => 'System.Users.ResendActivation'];
            config(['authentication.permissions' => $permissions]);
        }

        // Old config only warns while authentication:install runs (so the app can be fixed); throws elsewhere.
        LegacyConfig::installCommand('authentication', 'authentication:install');

        $this->app->bindIf(MenuResolver::class, DefaultMenuResolver::class);
        $this->app->singletonIf(UserProvisioner::class);

        // Default second factor when laravel-2fa is installed; apps may bind their own.
        if (class_exists(TwoFAService::class)) {
            $this->app->bindIf(TwoFactorProvider::class, fn ($app) => new Laravel2FAProvider($app->make(TwoFAService::class)));
        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Removed in 3.0 (UPGRADE.md): customized values fail loudly; untouched 2.x defaults are inert.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-authentication', 'authentication', [
            'prefix' => ['removed (it was never read); the route prefix is routes.prefix', 'api/auth'],
            'middleware' => ['moved to routes.middleware', ['api']],
            'two_factor.path' => ['renamed to two_factor.uri, relative to routes.prefix (e.g. login/two-factor)', 'api/login/two-factor'],
            'two_step_login.tenant_login_path' => ['renamed to two_step_login.tenant_login_uri, relative to routes.prefix (e.g. tenant-login)', 'api/tenant-login'],
        ]);

        $this->registerGates();

        // Code guesses per challenge and IP, independent of the login limit.
        RateLimiter::for('authentication-two-factor', fn ($request) => Limit::perMinute(10)
            ->by(hash('sha256', (string) $request->input('challenge')).'|'.$request->ip()));

        // Activation codes: per identifier (any IP) and per IP. Apps may redefine these limiters.
        $identifier = fn ($request) => hash('sha256', (string) json_encode($request->only(array_merge(
            (array) config('authentication.login_fields', ['email']),
            (array) config('authentication.login_extra_fields', []),
        ))));
        RateLimiter::for('authentication-activation', fn ($request) => [
            Limit::perMinute(10)->by('activate:'.$identifier($request)),
            Limit::perMinute(30)->by('activate-ip:'.$request->ip()),
        ]);
        RateLimiter::for('authentication-activation-resend', fn ($request) => [
            Limit::perMinutes(10, 3)->by('resend:'.$identifier($request)),
            Limit::perMinute(10)->by('resend-ip:'.$request->ip()),
        ]);

        $this->registerRoutes();
        $this->registerPublishing();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        // Register Passport scopes for two-step login
        // - 'central': marks a token as a central token (gates access to /api/tenant-login)
        // - 'tenant' : marks a token as tenant-scoped
        // NOTE: dynamic tenant:{id} scopes cannot be pre-registered in Passport 12+.
        // Tenant binding security is enforced by the pivot access check in tenantLogin()
        // and the CheckTenantAccess middleware on the app side.
        if (config('authentication.two_step_login.enabled', false)) {
            Passport::tokensCan([
                'central' => 'Authenticate to central — required for tenant login (step 2)',
                'tenant'  => 'Authenticate to a specific tenant',
            ]);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                SyncPermissionsCommand::class,
                SyncMenuCommand::class,
            ]);
        }
    }

    /**
     * Resolve every Module.Resource.Action ability through the user's role
     * permissions. Returns null (no opinion) otherwise, so Gates/policies
     * defined by the app still apply.
     *
     * @return void
     */
    protected function registerGates()
    {
        Gate::before(function ($user, string $ability) {
            if (Permission::isValidName($ability)
                && method_exists($user, 'hasPermissionTo')
                && $user->hasPermissionTo($ability)) {
                return true;
            }

            return null;
        });
    }

    /**
     * Register the package routes.
     *
     * @return void
     */
    protected function registerRoutes()
    {
        // Explicit middleware: PackageRoutes' default (['api', 'auth:api']) would lock out POST login.
        PackageRoutes::api('authentication', function () {
            $this->loadRoutesFrom(__DIR__.'/../../routes/api.php');
        }, ['middleware' => config('authentication.routes.middleware', ['api'])]);
    }

    /**
     * Register the package's publishable resources.
     *
     * @return void
     */
    protected function registerPublishing()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/authentication.php' => config_path('authentication.php'),
            ], 'authentication-config');

            // Publish routes if the user wants to customize them
            $this->publishes([
                __DIR__.'/../../routes/api.php' => base_path('routes/auth-api.php'),
            ], 'authentication-routes');

            // Publish migrations so the user can see/edit them in their main project
            $this->publishes([
                __DIR__.'/../../database/migrations' => database_path('migrations'),
            ], 'authentication-migrations');
        }
    }
}

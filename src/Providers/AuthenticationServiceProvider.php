<?php

namespace ElgiborSolution\Authentication\Providers;

use ElgiborSolution\Authentication\Console\InstallCommand;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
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
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerGates();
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
            ]);
        }
    }

    /**
     * Admin abilities used by the package routes. Deny unless the user's role
     * holds the configured permission. Apps may redefine these abilities.
     *
     * @return void
     */
    protected function registerGates()
    {
        foreach (['manage-users' => 'manage_users', 'manage-roles' => 'manage_roles'] as $ability => $key) {
            Gate::define('authentication.'.$ability, function ($user) use ($key) {
                $permission = config('authentication.permissions.'.$key);

                return is_string($permission) && $permission !== ''
                    && method_exists($user, 'hasPermissionTo')
                    && $user->hasPermissionTo($permission);
            });
        }
    }

    /**
     * Register the package routes.
     *
     * @return void
     */
    protected function registerRoutes()
    {
        Route::middleware(config('authentication.middleware', ['api']))
            ->group(function () {
                $this->loadRoutesFrom(__DIR__.'/../../routes/api.php');
            });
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

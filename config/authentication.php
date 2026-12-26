<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Every package path is relative to `prefix` (default `api`: /api/login,
    | /api/me, /api/roles, ...). `middleware` is the group stack of every
    | route; protected routes additionally get `auth:api` in code. With
    | stancl/tenancy add your tenant middleware here (e.g. ['api', 'tenant'])
    | so the database context switches properly. 'enabled' => false
    | registers no routes.
    |
    */

    'routes' => [
        'enabled' => true,
        'prefix' => 'api',
        'middleware' => ['api'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Login Identifier Fields
    |--------------------------------------------------------------------------
    |
    | Define which fields can be used as the login identifier.
    | The user can send any one of these fields in the login payload.
    | Supported values: 'email', 'username', or both.
    |
    | If ['email'] => payload must contain 'email'
    | If ['username'] => payload must contain 'username'
    | If ['email', 'username'] => payload can contain either 'email' or 'username'
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Login Rate Limit
    |--------------------------------------------------------------------------
    |
    | Laravel "throttle" middleware parameters applied to POST {prefix}/login,
    | as "maxAttempts,decayMinutes". Set to null to disable (not recommended).
    |
    */

    'login_throttle' => '5,1',

    /*
    |--------------------------------------------------------------------------
    | Permissions (Module.Resource.Action)
    |--------------------------------------------------------------------------
    |
    | Permission names are three PascalCase segments: Module.Resource.Action,
    | e.g. System.Users.Edit. Any Gate ability in that format is resolved by
    | this package: `can:Inventory.Items.Create`, `Gate::allows(...)` and
    | `@can(...)` pass when the user's active role holds an active permission
    | with exactly that name. Other packages rely on this, so they only need
    | the permission rows: `php artisan authentication:sync-permissions`.
    |
    | Below: the names guarding this package's own admin routes.
    |
    */

    'permissions' => [
        'users_reset_password' => 'System.Users.ResetPassword',
        'users_view' => 'System.Users.View',
        'roles_create' => 'System.Roles.Create',
        'roles_edit' => 'System.Roles.Edit',
        'roles_delete' => 'System.Roles.Delete',
        'permissions_edit' => 'System.Permissions.Edit',
    ],

    /*
    | authentication:sync-permissions also collects the `permissions` key (nested arrays flattened) of
    | every other config file (e.g. config('inventory.permissions')), so one
    | run after installing any package creates its permissions. Entries not
    | in Module.Resource.Action format are skipped with a warning.
    | Set to false to sync only the names above plus names passed on the CLI.
    */

    'permission_discovery' => true,

    'login_fields' => ['email'],

    /*
    |--------------------------------------------------------------------------
    | Login Extra Fields (Single-Database Multi-Tenancy Support)
    |--------------------------------------------------------------------------
    |
    | Define any additional fields required during the login process.
    | This is useful for multi-tenancy environments where a user might
    | belong to a 'tenant_id'.
    |
    | Example: ['tenant_id']
    |
    */

    'login_extra_fields' => [],

    /*
    |--------------------------------------------------------------------------
    | Include Eager Load Relations
    |--------------------------------------------------------------------------
    |
    | You can specify an array of Eloquent relationship names on the User model
    | that you want to be eagerly loaded and included in the /me response.
    | This is useful for fetching tenant data, profiles, or agencies dynamically.
    |
    | Example: ['role.permissions', 'hospital']
    |
    */

    'load_relations' => ['role.permissions'],

    /*
    |--------------------------------------------------------------------------
    | Two-Step Login (Central → Tenant)
    |--------------------------------------------------------------------------
    |
    | Enable two-step login for multi-tenant applications.
    |
    | When enabled:
    |   - Step 1: POST /api/login → returns { token (central), data: { user, tenants[] } }
    |   - Step 2: POST /api/tenant-login → returns { token (tenant-scoped), data: { tenant } }
    |   (envelope on: { status, message, data: { token, user|tenant, ... }, errors })
    |
    | Options:
    |   enabled                   : bool   — toggle the feature (false = single-step only)
    |   tenant_login_uri           : string — URI of step 2, relative to routes.prefix
    |   include_tenants_on_login   : bool   — include tenant list in step 1 response
    |   include_tenant_in_response : bool   - include tenant relation/object in /me response
    |   tenant_relation            : string — relation method name on User model
    |
    | Note: Requires the User model to have a `tenants()` relation when enabled.
    |
    */

    'two_step_login' => [
        'enabled' => false,
        'tenant_login_uri' => 'tenant-login',
        'include_tenants_on_login' => true,
        'include_tenant_in_response' => true,
        'tenant_relation' => 'tenants',
    ],

    /*
    |--------------------------------------------------------------------------
    | Two-Factor Login
    |--------------------------------------------------------------------------
    |
    | When a user has 2FA enabled, POST /api/login returns a short-lived
    | challenge instead of a token: { two_factor_required, challenge,
    | expires_in, method }. The client then POSTs { challenge, code } to `uri`
    | to receive the token.
    |
    |   enabled       : 'auto' (on when a TwoFactorProvider is bound, which
    |                   happens automatically when elgibor-solution/laravel-2fa
    |                   is installed), true, or false
    |   challenge_ttl : seconds a challenge stays valid
    |   max_attempts  : wrong codes allowed before the challenge is discarded
    |   uri           : URI of the verification route, relative to routes.prefix
    |                   (throttled per challenge + IP)
    |
    */

    'two_factor' => [
        'enabled' => 'auto',
        'challenge_ttl' => 300,
        'max_attempts' => 5,
        'uri' => 'login/two-factor',
    ],

];

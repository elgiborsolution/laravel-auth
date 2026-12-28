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
        'users_resend_activation' => 'System.Users.ResendActivation',
        'roles_create' => 'System.Roles.Create',
        'roles_edit' => 'System.Roles.Edit',
        'roles_delete' => 'System.Roles.Delete',
        'permissions_edit' => 'System.Permissions.Edit',
        'menus_view' => 'System.Menus.View',
        'menus_edit' => 'System.Menus.Edit',
        'menus_manage' => 'System.Menus.Manage',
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


    /*
    |--------------------------------------------------------------------------
    | User Provisioning + Activation (3.2)
    |--------------------------------------------------------------------------
    |
    | UserProvisioner::provision() creates a user for a domain record (e.g. an
    | approved registration) without a usable password and sends a one-time
    | numeric code; POST {prefix}/activate {identifier, code, password,
    | password_confirmation} sets the password. Codes are stored as a keyed
    | hash (APP_KEY), single use, expire, and a wrong code counts an attempt.
    |
    |   code_length       digits (6-12)
    |   ttl               minutes a code stays valid
    |   max_attempts      wrong codes per activation in total; then the code is
    |                     discarded and the activation stays locked until an
    |                     admin resends (public resends keep the counter)
    |   channels          default notification channels when provision() gets
    |                     none, e.g. ['mail'], ['whatsapp', 'esolution-email']
    |                     (laravel-whatsapp-meta / laravel-email channels)
    |   notification      notification class (extend ActivationCodeNotification
    |                     to change the texts)
    |   whatsapp_template Meta template for the `whatsapp` channel, e.g.
    |                     ['name' => 'account_activation', 'language' => 'id',
    |                     'copy_code_button' => true]; null = plain text (only
    |                     delivered inside a 24-hour conversation window)
    |
    */

    'activation' => [
        'code_length' => 6,
        'ttl' => 1440,
        'max_attempts' => 5,
        'channels' => ['mail'],
        'notification' => ElgiborSolution\Authentication\Notifications\ActivationCodeNotification::class,
        'whatsapp_template' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Menu
    |--------------------------------------------------------------------------
    |
    | Navigation items. `php artisan authentication:sync-menu` stores these plus
    | (with menu_discovery) the `menu` list of every other config file, e.g.
    | config('inventory.menu'), as base rows; tenants override them through
    | the API. GET {prefix}/me/menu returns the user's tree.
    |
    | Item fields:
    |   key        lowercase dotted, unique (e.g. 'inventory.documents')
    |   label      plain text, max 100 (escape it in the frontend)
    |   icon       optional string
    |   route      route name (letters, digits, _ . -), OR
    |   url        '/relative/path' or 'https://...' (hosts limited by menu_url_hosts when set)
    |   parent     key of the parent item; order: int (ascending)
    |   permission 'Module.Resource.Action' or a list (any of); empty = every signed-in user
    |   context    'global' (no tenant), 'tenant' (inside a tenant) or 'all'
    |   badge      class implementing Contracts\MenuBadge (never a closure)
    |
    | Showing an item is not authorization: the target route checks its own
    | permission. Filtering uses the permissions of the user's role.
    |
    */

    'menu' => [
        // ['key' => 'system', 'label' => 'System', 'icon' => 'settings', 'order' => 900],
        // ['key' => 'system.roles', 'label' => 'Roles', 'parent' => 'system', 'route' => 'roles.index', 'permission' => 'System.Roles.Edit'],
    ],

    'menu_discovery' => true,

    // Seconds a resolved tree / role permission set stays cached (writes bump the version anyway).
    'menu_cache_ttl' => 3600,

    // Deepest nesting level (top level = 1). Deeper items fail sync, are refused by the API and never shown.
    'menu_max_depth' => 5,

    // Custom links per tenant (and global custom links); more are refused with 422.
    'menu_max_custom_links' => 200,

    // https hosts allowed in menu urls, e.g. ['erp.example.com']; null = any https host. Relative paths always pass.
    'menu_url_hosts' => null,

];

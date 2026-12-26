# Elgibor Solution Laravel Authentication

Enterprise-grade, multi-tenant ready authentication and authorization engine for Laravel.

Build secure, scalable API authentication processes with built-in role & permission management, seamless `stancl/tenancy` integration, and automated setup — right out of the box.

---

## Table of Contents
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Multi-Tenancy](#multi-tenancy)
- [Quick Start](#quick-start)
  - [1. Update Your User Model](#1-update-your-user-model)
  - [2. Authenticate](#2-authenticate)
  - [3. Fetch User Profile](#3-fetch-user-profile)
  - [4. Manage Roles & Permissions](#4-manage-roles--permissions)
- [Advanced: Custom Login Validation](#advanced-custom-login-validation)
- [Two-factor login](#two-factor-login)
- [API Reference](#api-reference)
  - [Public Authentication Routes](#public-authentication-routes)
  - [Authorization Admin Routes](#authorization-admin-routes)

---

## Features

| Category | Capability |
| :--- | :--- |
| **Authentication Engine** | Robust API token generation and validation powered by Laravel Passport. |
| **Role & Permission** | Built-in custom roles and permissions management (No need for Spatie). |
| **Multi-Tenant** | Shared-database or Database-per-tenant architectures natively supported via `stancl/tenancy`. |
| **Automated Setup** | 1-click installation via Artisan command to scaffold migrations, keys, and configs. |
| **Standardized API** | Consistent HTTP status codes (200, 422, 401) wrapped in standard JSON formats. |
| **Extensible Relations** | Eager-load dynamic relationships (e.g., profiles, agency data) automatically upon fetching `/me`. |

---

## Requirements

- PHP ≥ 8.3
- Laravel 11.x, 12.x or 13.x (CI tests 12 and 13)
- Database MySQL 8+ or PostgreSQL 14+

---

## Installation

### 1. Add the Package
Run the following command in your main project terminal to download the package:

```bash
composer require elgibor-solution/laravel-authentication
```

### 2. Automated Setup (Highly Recommended)
Instead of configuring migrations and settings manually, run this automation command:

```bash
php artisan elgibor-auth:install
```

**The wizard will automatically:**
1. Publish all migration files (`roles`, `permissions` tables, etc.).
2. Ask if you are using `stancl/tenancy`. (If yes, it smartly moves migrations to the `tenant/` directory and generates keys securely).
3. Install Passport encryption keys (`php artisan passport:install` or `passport:keys`).
4. Update your `config/auth.php` file by injecting the `api` guard.
5. Automatically append the necessary traits into your project's `app/Models/User.php` model.

### 3. Publish Configuration (Optional)
To customize the flexibility of this package, publish the configuration file to your application's root directory:

```bash
php artisan vendor:publish --tag=authentication-config
```
This publishes `config/authentication.php` where you can customize all settings.

---

## Configuration

The full configuration lives in `config/authentication.php`. Below are the most important sections:

```php
// config/authentication.php
return [
    // DEPRECATED, not read (removed next major): routes are registered at fixed paths under /api
    'prefix' => 'api/auth',
    
    // Core middleware required for the package to function
    'middleware' => ['api', 'tenant'],

    // Require extra fields during login (e.g., 'tenant_id' for single-db tenancy)
    'login_extra_fields' => [],
    
    // Automatically eager-load relationships when calling the `/me` endpoint
    'load_relations' => ['profile', 'agency'],

    // Toggle tenant data in the `/me` response
    'two_step_login' => [
        'enabled' => false,
        'include_tenant_in_response' => true,
    ],
];
```

---

## Multi-Tenancy

This package is designed to work seamlessly with `stancl/tenancy` for database-per-tenant isolation. 

### Automated Integration
If you run `php artisan elgibor-auth:install` and select **"Yes"** for `stancl/tenancy`:
- The package will automatically move `oauth_*` migrations into `database/migrations/tenant/` (roles and permissions migrations remain in the central database).
- It will generate central Passport keys without forcing client creation on the central DB.

### 1. Register Tenant Middleware
In Laravel 11, you must ensure the tenant *middleware* is registered in your application. Open your project's `bootstrap/app.php` file and add the alias:
```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->alias([
        'tenant' => \Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
    ]);
})
```

### 2. Configure Package Middleware
Ensure the `tenant` middleware is injected into the package's configuration:
```php
// config/authentication.php
'middleware' => ['api', 'tenant'],
```

### 3. Tenant Client Generation
Since the database is isolated, you must create a Personal Access Client inside each newly created tenant:
```bash
php artisan tenants:run passport:client --personal
```

---

## Quick Start

### 1. Update Your User Model
Ensure the `User` Model in your project uses the traits provided by the package (this is done automatically if you used the install command):

```php
use ElgiborSolution\Authentication\Traits\HasCustomRole;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable {
    use HasApiTokens, HasCustomRole;
}
```

### 2. Authenticate
Submit credentials to retrieve your access token:

```bash
curl -X POST http://your-app/api/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "admin@example.com",
    "password": "password123"
  }'
```

### 3. Fetch User Profile
Retrieve the authenticated user's profile, including their flattened permissions array and, when enabled, the tenant object:

```bash
curl http://your-app/api/me \
  -H "Authorization: Bearer <your-access-token>"
```

### 4. Manage Roles & Permissions
Create a new role with assigned permissions:

```bash
curl -X POST http://your-app/api/roles \
  -H "Authorization: Bearer <your-access-token>" \
  -H "Content-Type: application/json" \
  -d '{
    "role_name": "Manager",
    "role_description": "Store manager",
    "permissions": [1, 2, 5]
  }'
```

---

## Advanced: Custom Login Validation

If you need to validate custom logic (e.g., checking if a user belongs to a specific `tenant_id`, checking subscription status, or verifying account activation) *after* the email/password succeeds but *before* the token is generated, you can listen to the `UserAuthenticated` event.

### 1. Create a Listener in Your Project

Generate a listener in your application (not inside the package):

```bash
php artisan make:listener CheckCustomLoginRules
```

### 2. Implement the Listener Logic

Open your new listener and use the `UserAuthenticated` event. You have full access to the `$user` and the `$request` payload. 

```php
namespace App\Listeners;

use ElgiborSolution\Authentication\Events\UserAuthenticated;

class CheckCustomLoginRules
{
    public function handle(UserAuthenticated $event)
    {
        $user = $event->user;
        $request = $event->request;

        // Example 1: Read a payload from the request
        $tenantId = $request->input('tenant_id');

        if ($tenantId && !$user->tenants()->where('tenant_id', $tenantId)->exists()) {
            // Return an array for structured validation errors. This will cancel the login.
            return ['tenant_id' => ['You do not have access to this workspace.']];
        }

        // Example 2: Check user status
        if (!$user->is_active) {
            // Return a string for a generic error message. This will cancel the login.
            return "Your account is disabled.";
        }
        
        // Example 3: Return boolean false
        // return false; // Returns a default "Login interrupted by custom checks." error.

        // If all checks pass, return null/void to let the package issue the token.
    }
}
```

### 3. Register the Listener
Register the listener in your `EventServiceProvider`:

```php
use ElgiborSolution\Authentication\Events\UserAuthenticated;
use App\Listeners\CheckCustomLoginRules;

protected $listen = [
    UserAuthenticated::class => [
        CheckCustomLoginRules::class,
    ],
];
```

---

## Two-factor login

When a user has two-factor authentication enabled, `POST /api/login` checks the password (and your `UserAuthenticated` listeners) but does **not** issue a token. It returns a challenge instead:

```json
{ "two_factor_required": true, "challenge": "<64 chars>", "expires_in": 300, "method": "totp" }
```

`method` is `totp` (code from an authenticator app) or `self` (a code was just sent; `channel` says where, e.g. `email`). The client then sends the code:

```http
POST /api/login/two-factor
{ "challenge": "<from login>", "code": "123456" }
```

and receives the same response as a normal login (`token`, `data`; central-scope token when two-step login is on). `last_login_at` is set only now.

**`UserAuthenticated` listeners** run once per login, right before the token is issued: after the password for users without 2FA, after the code for users with 2FA (not at the password step). A blocking response (string / array) works the same at either step. At step 2, `$event->request` is the verification request with the login's `login_extra_fields` (e.g. `tenant_id`) merged in.

- The challenge is stored hashed in the cache, expires after `challenge_ttl` seconds, and is single use.
- After `max_attempts` wrong codes the challenge is discarded; the user logs in again.
- Every failure returns the same `401` message, whether the challenge or the code was wrong.
- The route has its own rate limiter, `authentication-two-factor`: 10 requests per minute per challenge and IP (redefine it with `RateLimiter::for()` in your app to change it).
- For `self` codes, laravel-2fa's resend cooldown applies: logging in again within it returns `429`.

> **Keep Passport's password grant disabled.** `Passport::enablePasswordGrant()` lets clients get tokens from `/oauth/token` with only a username and password, bypassing this login route, its listeners and two-factor login.

**Provider.** With [elgibor-solution/laravel-2fa](https://github.com/elgiborsolution/laravel-2fa) installed this works out of the box: users with 2FA enabled there are challenged (purpose `login`); for method `self` the code is sent to the destination on file (`config('2fa.destinations')`) on the first enabled channel in `config('2fa.channels')`. To use something else, bind your own implementation:

```php
use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;

$this->app->bind(TwoFactorProvider::class, MyTwoFactor::class);
// isEnabledFor($user): bool, verify($user, string $code): bool, sendCode($user): ?array
```

**Config** (`authentication.two_factor`):

| Key | Default | |
| :--- | :--- | :--- |
| `enabled` | `'auto'` | `'auto'`: on when a `TwoFactorProvider` is bound (laravel-2fa installed or your own). `true`: required (errors if no provider). `false`: off. |
| `challenge_ttl` | `300` | Seconds a challenge is valid. |
| `max_attempts` | `5` | Wrong codes before the challenge is discarded. |
| `path` | `'api/login/two-factor'` | Verification route (rate limiter `authentication-two-factor`). |

---

## API Reference

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default config values (`two_factor.path`, `two_step_login.tenant_login_path`); the spec includes `POST /api/tenant-login`, which is absent at runtime unless `two_step_login.enabled` is true.

### Public Authentication Routes
These routes are public (no token).

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **POST** | `/api/login` | Authenticate user and issue token (or a two-factor challenge) | `email`, `password`, + `login_extra_fields` |
| **POST** | `/api/login/two-factor` | Exchange a two-factor challenge + code for a token | `challenge`, `code` |

### Protected Authentication Routes
These routes require the `auth:api` middleware.

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **GET** | `/api/me` | Get current user profile (with roles/tenant) | — *(Requires Authorization Header)* |
| **POST** | `/api/logout` | Revoke the current access token | — *(Requires Authorization Header)* |

### Authorization Admin Routes
Paths are under `/api` (e.g. `/api/roles`). All routes require the `auth:api` middleware. Routes marked with a permission also
require it (see [Permissions](#permissions)); without it they return `403`.

| Method | Endpoint | Description | Ability |
| :--- | :--- | :--- | :--- |
| **GET** | `/roles` | List all roles (paginated and cached) | — |
| **POST** | `/roles` | Create a new role with specific permissions | `System.Roles.Create` |
| **GET** | `/roles/{id}` | Show specific role details | — |
| **PUT** | `/roles/{id}` | Update an existing role | `System.Roles.Edit` |
| **DELETE** | `/roles/{id}` | Delete a role (if not protected) | `System.Roles.Delete` |
| **PUT** | `/roles/status/{id}` | Change role status | `System.Roles.Edit` |
| **GET** | `/permissions` | List all available permissions | — |
| **PATCH** | `/permissions/{id}/toggle-status` | Toggle permission status (Active 1 / Inactive 9) | `System.Permissions.Edit` |
| **POST** | `/user/{uuid}/reset-password` | Set another user's password | `System.Users.ResetPassword` |
| **GET** | `/user/password-status/{uuid}` | Read another user's password status | `System.Users.View` |

`POST /reset-password` (change your own password) now requires `current_password`
in addition to `password` and `password_confirmation`.

### Permissions

Permission names have **three PascalCase segments: `Module.Resource.Action`**, for example
`System.Users.Edit`, `Inventory.Items.Create`, `Accounting.Journals.Post`.

This package resolves **every** ability in that format: `can:Inventory.Items.Create` route
middleware, `Gate::allows('Inventory.Items.Create')`, `$user->can(...)` and `@can(...)` pass
when the user's active role holds an active permission with exactly that name. Other
Elgibor packages use the same format, so installing laravel-auth is all they need.
Abilities in other formats are left to your own Gates and policies.

This package's admin routes use (names configurable in `config/authentication.php` → `permissions`):

| Permission | Allows |
| :--- | :--- |
| `System.Users.ResetPassword` | Set another user's password |
| `System.Users.View` | Read another user's password status |
| `System.Roles.Create` / `Edit` / `Delete` | Manage roles (Edit also covers role status) |
| `System.Permissions.Edit` | Toggle a permission active/inactive |

#### Syncing permissions from every package

After installing or upgrading **any** package, run one command to create the missing permission rows, then attach them to roles:

```bash
php artisan authentication:sync-permissions --dry-run   # list what would be created
php artisan authentication:sync-permissions
php artisan authentication:sync-permissions Inventory.Items.Create Inventory.Items.Edit   # extra names
php artisan authentication:sync-permissions --context=tenant   # context for new rows (default global)
```

It collects:

1. `authentication.permissions` (this package's admin permissions);
2. names passed as arguments;
3. **auto-discovery** (since 2.1.0): the `permissions` key of every other top-level config (`config('inventory.permissions')`, `config('approval-flow.permissions')`, ...) flattened recursively, so a list, a map, or a nested map (e.g. laravel-accounting's `['categories' => ['view' => 'Accounting.Categories.View']]`) all work. Every string leaf must match `Module.Resource.Action` (`^[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*$`); others are skipped with a warning. Non-string leaves (booleans, numbers, null) are ignored silently.

Invalid names in 1 or 2 fail the command. Existing rows are left untouched, so reruns are safe. Disable discovery with `'permission_discovery' => false` in `config/authentication.php` (then only 1 and 2 are synced).

Package authors: expose your abilities as `'permissions' => ['key' => 'Module.Resource.Action', ...]` (nesting allowed) in your config file and this command picks them up.

To grant an ability by other means, define a Gate with the same name in your app:

```php
Gate::define('System.Users.ResetPassword', fn ($user) => $user->is_super_admin);
```

Only **active** roles and permissions count: setting a role inactive or a permission to status `9` revokes the access it grants.

Treat `System.Roles.Edit` / `System.Roles.Create` and `System.Users.ResetPassword` as superuser-level: the first two can attach any permission to a role, the last can reset any user's password.

`POST /api/login` is rate limited by `login_throttle` (default `5,1`: 5 attempts per minute per IP, successful ones included). Behind a load balancer or reverse proxy, configure Laravel's trusted proxies, or every user shares the proxy's IP and its limit.

#### Deprecated: `authentication.prefix`

The `prefix` config key (`'api/auth'`) has never been applied to the routes, which are registered at fixed
paths under `/api`. Wiring it in would move every route to `/api/auth/*`, so it is deprecated instead and will
be removed in the next major version. You can remove it from your published config; route paths are not
configurable (except `two_factor.path` and `two_step_login.tenant_login_path`).

#### Upgrading from v1.x

Before v2 every logged-in user could reset any user's password and edit roles/permissions.
After upgrading:

1. Run `php artisan authentication:sync-permissions` and attach the `System.*` permissions above to your admin role, or the admin screens get `403`.
2. Rename existing permissions to `Module.Resource.Action` if you want them to work with `can:` / `@can` (old names keep working with `hasPermissionTo()`).
3. Update "change password" forms to send `current_password`.
4. Two-factor login: users with 2FA enabled (laravel-2fa installed, or your own `TwoFactorProvider`) no longer get a token from `POST /api/login`. Frontends must handle `two_factor_required: true` by asking for the code and calling `POST /api/login/two-factor` (see [Two-factor login](#two-factor-login)). Set `authentication.two_factor.enabled` to `false` to keep the old behaviour.

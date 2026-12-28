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
- [User provisioning and activation](#user-provisioning-and-activation)
- [API Reference](#api-reference)
  - [Public Authentication Routes](#public-authentication-routes)
  - [Authorization Admin Routes](#authorization-admin-routes)
- [Permissions](#permissions)
- [Menu](#menu)
- [Events](#events)
- [Performance](#performance)
- [Testing](#testing)
- [Upgrading](#upgrading)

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
- Laravel 12.x or 13.x
- `elgibor-solution/laravel-support` ^1.1 (installed automatically)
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
php artisan authentication:install           # --force overwrites already published files
```

**The wizard will automatically:**
1. Publish `config/authentication.php` and all migration files (`roles`, `permissions` tables, etc.); existing files are kept unless `--force`.
2. Ask if you are using `stancl/tenancy`. (If yes, it smartly moves migrations to the `tenant/` directory and generates keys securely).
3. Publish Passport's migrations and generate its keys when missing; in central mode create the personal access client when none exists.
4. Update your `config/auth.php` file by injecting the `api` guard.
5. Automatically append the necessary traits into your project's `app/Models/User.php` model.
6. Print the next steps (`php artisan migrate`, `php artisan authentication:sync-permissions`).

It is safe to rerun: Passport migrations are published once, existing Passport keys (`oauth-private.key` or `passport.private_key`) are never overwritten, and a personal access client is created only when none exists.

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
    // Every package path is relative to routes.prefix (/api/login, /api/me, /api/roles, ...).
    // Protected routes also get auth:api in code. 'enabled' => false registers no routes.
    'routes' => [
        'enabled' => true,
        'prefix' => 'api',
        'middleware' => ['api', 'tenant'],
    ],

    // Require extra fields during login (e.g., 'tenant_id' for single-db tenancy)
    'login_extra_fields' => [],
    
    // Automatically eager-load relationships when calling the `/me` endpoint
    'load_relations' => ['profile', 'agency'],

    // Toggle tenant data in the `/me` response
    'two_step_login' => [
        'enabled' => false,
        'tenant_login_uri' => 'tenant-login',   // relative to routes.prefix
        'include_tenant_in_response' => true,
    ],

    'two_factor' => [
        'uri' => 'login/two-factor',            // relative to routes.prefix
    ],
];
```

### Responses (`ELGIBOR_RESPONSE_ENVELOPE`)

Off by default: every route answers exactly as in 2.x (frontends keep working). Set
`ELGIBOR_RESPONSE_ENVELOPE=true` (config `elgibor.responses.envelope`, from elgibor-solution/laravel-support,
one switch for every Elgibor package in the app) to get `{status, message, data, errors}` on every package route:

```diff
  POST /api/login
- {"token": "eyJ...", "data": {"user": {...}, "tenants": [...]}}
+ {"status": 200, "message": "OK", "data": {"token": "eyJ...", "user": {...}, "tenants": [...]}, "errors": null}

  POST /api/login (2FA user)
- {"two_factor_required": true, "challenge": "...", "expires_in": 300, "method": "totp"}
+ {"status": 200, "message": "OK", "data": {"two_factor_required": true, "challenge": "...", "expires_in": 300, "method": "totp"}, "errors": null}

  POST /api/tenant-login
- {"token": "eyJ...", "data": {"tenant": {...}}}
+ {"status": 200, "message": "OK", "data": {"token": "eyJ...", "tenant": {...}}, "errors": null}

  GET /api/me (and every other {status, message, data} body)
- {"status": 200, "message": "User information retrieved successfully", "data": {...}}
+ {"status": 200, "message": "User information retrieved successfully", "data": {...}, "errors": null}

  GET /api/roles?page=1
- {"status": 200, "message": "Roles retrieved successfully", "data": {"current_page": 1, "data": [...], "total": 42, ...}}
+ {"status": 200, "message": "Roles retrieved successfully", "data": [...], "errors": null, "meta": {"current_page": 1, "per_page": 15, "total": 42, "last_page": 3}}

  GET /api/roles/999
- {"status": 404, "message": null, "errors": "Role not found", "data": null}
+ {"status": 404, "message": "Role not found", "data": null, "errors": null}

  GET /api/me without a token
- {"message": "Unauthenticated."}
+ {"status": 401, "message": "Unauthenticated.", "data": null, "errors": null}
```

Field errors keep their map in `errors` (`{"status": 422, "message": "Validation Error", "data": null, "errors": {"email": [...]}}`);
unhandled exceptions answer `{"status": 500, "message": "Server error.", ...}` unless `app.debug`. Your own routes are not affected.

---

## Multi-Tenancy

This package is designed to work seamlessly with `stancl/tenancy` for database-per-tenant isolation. 

### Automated Integration
If you run `php artisan authentication:install` and select **"Yes"** for `stancl/tenancy`:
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
Ensure the `tenant` middleware is injected into the package's route group:
```php
// config/authentication.php
'routes' => ['enabled' => true, 'prefix' => 'api', 'middleware' => ['api', 'tenant']],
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
| `uri` | `'login/two-factor'` | Verification route, relative to `routes.prefix` (rate limiter `authentication-two-factor`). |

---

## User provisioning and activation

Create the account for a domain record (e.g. an approved registration) and let the person activate it with a
one-time code. The user is created without a usable password and cannot sign in until activated.

```php
use ElgiborSolution\Authentication\Facades\UserProvisioner;

// Usually in an "approved" listener, inside the approval's transaction:
$user = UserProvisioner::provision(
    ['name' => $salesman->name, 'username' => $salesman->phone, 'email' => $salesman->email],
    roles: ['Salesman'],                      // role_name; one role per user (roles_id)
    tenant: $salesman->tenant_id,             // default TenantResolver::current()
    subject: $salesman,                       // idempotent: the same subject always returns the same user
    channels: ['whatsapp', 'esolution-email'], // default authentication.activation.channels
);

// Or straight from a module spec's on_approved.provision_user block (user column => subject attribute):
UserProvisioner::provisionFor($salesman, [
    'username' => 'phone', 'name' => 'name', 'email' => 'email',
    'roles' => ['Salesman'], 'activation_channels' => ['whatsapp', 'esolution-email'],
]);
```

- **Transaction**: joins the caller's transaction. The code notification and `UserProvisioned` go out after commit;
  a rollback leaves no user, link, code or notification.
- **Idempotent per subject**: `user_provisions` has `unique(subject_type, subject_id)`. A second call for the same
  subject returns the linked user and sends nothing. Two concurrent calls: the second fails on the unique index and
  its transaction rolls back.
- **Existing users**: when a user with the same identifier (`login_fields` present in the attributes, compared
  case-insensitively, scoped to the tenant column when the users table has one) already exists, or the insert hits
  a unique index (e.g. an email unique across tenants), `provision()` throws `UserProvisioningException` (409,
  `USER_ALREADY_EXISTS`). Pass `match: 'email'` (or `match` in the spec block) to link that user instead, but only
  for identifiers you have verified: linking takes a still-pending user with the requested role; an active user or
  another role is refused (409 `USER_LINK_REFUSED`) unless you pass `forceLink: true` (spec `force_link`). A linked
  user keeps its role, password and activation state (no code is sent).
- **Attributes**: user columns only. `id`, `roles_id`, `uuid`, the tenant column, `is_admin`, `email_verified_at`,
  `two_factor_*`, `password*` and `remember_token` (any case) throw `InvalidArgumentException`; role and tenant come
  from their parameters. This covers the package's own privileged columns; privileged columns your app adds
  (`is_active`, `is_super_admin`, ...) are yours to keep out of the mapping.
- **Tenant**: stored on the link and the activation; also written to the users column named by
  `elgibor.tenancy.user_attribute` when that column exists.
- `UserProvisioner::isPending($user)`, `UserProvisioner::userFor($subject)`.

### Activation codes

- Numeric (`activation.code_length`, default 6), expiring (`activation.ttl`, default 1440 minutes), single use.
- Stored only as HMAC-SHA256 keyed with `APP_KEY` and bound to the user id; compared with `hash_equals`. The
  plaintext exists only in memory and in the message delivered to the user.
- `activation.max_attempts` (default 5) wrong codes per activation **in total** discard the code and lock the
  activation. It stays locked (no time-based unlock) until an admin resends (`POST /api/user/{uuid}/activation/resend`),
  which issues a new code and resets the counter. Public resends send a new code but keep the counter and send
  nothing while locked, so they never add guesses.
- Worst case for an attacker: `max_attempts` guesses per code issued by provisioning or an admin, whatever the time
  or number of IPs: with the defaults 5 guesses against 10^6 codes (5 in a million) until an admin acts, not per day.
  The rate limits below only slow the attempts further.
- Trade-off: anyone who knows an identifier can lock a pending activation with wrong codes (or use up resends). This
  only delays the person; an admin resend or an admin password reset recovers it. Watch for repeated locks.
- Rotating `APP_KEY` invalidates every pending code (the stored hashes no longer match): admins resend.
- Delivered by `Notifications\ActivationCodeNotification` (class configurable) on the channels chosen at
  provisioning: `mail`, `whatsapp` (laravel-whatsapp-meta; set `activation.whatsapp_template` for an approved
  template, required outside a 24-hour conversation), `esolution-email` (laravel-email) or any custom channel. Those
  packages are optional; the notifiable routes apply (`routeNotificationForWhatsApp()`, the `email` attribute). The
  `database` payload never contains the code. The notification is sent synchronously: a notification class that
  implements `ShouldQueue` is refused (`LogicException`), because the code would be written to the queue payload. A
  delivery error is reported as `RuntimeException('Activation code delivery failed (<class>).')` without the original
  message (channel errors may quote the text); the user can request a resend.

```http
POST /api/activate
{ "email": "budi@example.com", "code": "123456", "password": "...", "password_confirmation": "..." }
```

The user is identified like `POST /api/login` (one of `login_fields` plus every `login_extra_fields`, e.g.
`tenant_id`); an identifier matching more than one user matches none. Password rules: `Password::defaults()` +
confirmation. Unknown user, wrong, expired, used or locked code: the same `401`. On success the password is set,
the activation row is deleted, Passport tokens of the user are revoked and `UserActivated` is dispatched; the user
then signs in normally. When the request acts in a tenant (`TenantResolver::current()`), only activations of that
tenant are accepted.

`POST /api/activate/resend` (same identifier fields) always answers `200` with the same message; a new code is sent
only to a pending, unlocked account, after the response is sent (an `app()->terminating()` callback: works on every
HTTP kernel, nothing is queued), so neither body nor timing reveals pending accounts. Admins resend with `POST /api/user/{uuid}/activation/resend`
(`System.Users.ResendActivation`, users of the admin's current tenant only, others `404`), which also resets the
attempt counter and clears a lock.

Rate limits (redefine the limiters in your app to change them; the identifier key is the first filled
`login_fields` entry plus `login_extra_fields`, trimmed and lowercased, exactly the fields used to find the user): `authentication-activation` 10/min per identifier
and 30/min per IP; `authentication-activation-resend` 3 per 10 min per identifier and 10/min per IP; admin resend
10/min.

| `authentication.activation` key | Default | Meaning |
| :--- | :--- | :--- |
| `code_length` | `6` | Digits (6-12) |
| `ttl` | `1440` | Minutes a code is valid |
| `max_attempts` | `5` | Wrong codes per activation in total before the code is discarded and the activation locked until an admin resends |
| `channels` | `['mail']` | Channels when `provision()` gets none |
| `notification` | `ActivationCodeNotification::class` | Notification class (extend it to change texts) |
| `whatsapp_template` | `null` | `['name' => ..., 'language' => 'id', 'copy_code_button' => true]`: code as body parameter (and copy-code button) |

---

## API Reference

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default config values (`routes.prefix` = `api`, `two_factor.uri`, `two_step_login.tenant_login_uri`); 2xx responses list the legacy body and the envelope. The spec includes `POST /api/tenant-login`, which is absent at runtime unless `two_step_login.enabled` is true.

### Public Authentication Routes
These routes are public (no token).

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **POST** | `/api/login` | Authenticate user and issue token (or a two-factor challenge) | `email`, `password`, + `login_extra_fields` |
| **POST** | `/api/login/two-factor` | Exchange a two-factor challenge + code for a token | `challenge`, `code` |
| **POST** | `/api/activate` | Activate a provisioned account with its one-time code | identifier, `code`, `password`, `password_confirmation` |
| **POST** | `/api/activate/resend` | Send a new activation code (same response for every account) | identifier |

### Protected Authentication Routes
These routes require the `auth:api` middleware.

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **GET** | `/api/me` | Get current user profile (with roles/tenant) | — *(Requires Authorization Header)* |
| **POST** | `/api/logout` | Revoke the current access token | — *(Requires Authorization Header)* |

### Authorization Admin Routes
Paths are under `routes.prefix` (default `/api`, e.g. `/api/roles`). All routes require the `auth:api` middleware. Routes marked with a permission also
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
| **POST** | `/user/{uuid}/reset-password` | Set another user's password (tenant rule below, else `404`; revokes tokens, deletes a pending activation) | `System.Users.ResetPassword` |
| **GET** | `/user/password-status/{uuid}` | Read another user's password status | `System.Users.View` |
| **POST** | `/user/{uuid}/activation/resend` | Send a new activation code to a pending user of the current tenant | `System.Users.ResendActivation` |
| **GET** | `/me/menu` | The signed-in user's menu tree (ETag, `304`) | — |
| **GET** | `/menus` | Base menu rows plus the current tenant's rows | `System.Menus.View` |
| **POST** | `/menus` | Add a custom link or save a tenant override | `System.Menus.Manage` (base) / `System.Menus.Edit` (tenant) |
| **PATCH** | `/menus/{id}` | Update a menu row | as above |
| **DELETE** | `/menus/{id}` | Delete a custom link or override | as above |

`POST /user/{uuid}/reset-password` tenant rule: an admin without a tenant of their own (central) may reset any user;
an admin with a tenant only users of that tenant, or of a tenant `TenantResolver::allows($admin, $tenant)` permits
(gate `elgibor.tenant-access`); everything else is `404`. Tenancy is checked when the users table has the
`elgibor.tenancy.user_attribute` column or the user's tenant attribute (column, accessor or dotted path) has a
value. Apps that link users to tenants only through a pivot table must add their own policy. Side effects: the
target's Passport tokens are revoked and a pending activation is deleted (no `UserActivated` event: the user did
not activate).

`POST /reset-password` (change your own password) now requires `current_password`
in addition to `password` and `password_confirmation`.

## Permissions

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
| `System.Users.ResendActivation` | Resend another user's activation code |
| `System.Roles.Create` / `Edit` / `Delete` | Manage roles (Edit also covers role status) |
| `System.Permissions.Edit` | Toggle a permission active/inactive |
| `System.Menus.View` | List menu rows (`GET /menus`) |
| `System.Menus.Edit` | Custom links and overrides in the current tenant |
| `System.Menus.Manage` | Global custom links; hide config items |

### Syncing permissions from every package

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

## Menu

Since 3.1.0 the package stores navigation items and returns each user the tree they may see.

### Defining items

Declare items in `config/authentication.php` → `menu`, or in the `menu` key of your package's config
(`config('inventory.menu')`; discovered like permissions, turn off with `'menu_discovery' => false`):

```php
'menu' => [
    ['key' => 'inventory', 'label' => 'Inventory', 'icon' => 'box', 'order' => 100],
    ['key' => 'inventory.items', 'label' => 'Items', 'parent' => 'inventory',
     'route' => 'inventory.items.index', 'permission' => 'Inventory.Items.View'],
    ['key' => 'inventory.reports', 'label' => 'Reports', 'parent' => 'inventory',
     'url' => '/inventory/reports', 'permission' => ['Inventory.Reports.View', 'Inventory.Reports.Export']],
],
```

| Field | Rule |
| :--- | :--- |
| `key` | Lowercase dotted, unique (`^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_-]+)*$`) |
| `label` | Plain text, max 100 characters |
| `icon` | Optional string |
| `route` / `url` | One or neither. `route` is a route name (`^[A-Za-z0-9_.-]{1,191}$`); `url` must be `/relative/path` or `https://host/...` |
| `parent` | Key of the parent item; at most `menu_max_depth` levels (default 5) |
| `order` | Integer, ascending among siblings (ties by key) |
| `permission` | `Module.Resource.Action` or a list of them (any of); empty = every signed-in user |
| `context` | `global` (no tenant), `tenant` (inside a tenant) or `all` (default) |
| `badge` | Class implementing `Contracts\MenuBadge` |

Then store them as base rows:

```bash
php artisan authentication:sync-menu --dry-run   # list what would change
php artisan authentication:sync-menu
```

It creates, updates and deletes config rows to match config. Invalid items in `authentication.menu`, duplicate
keys and items nested deeper than `menu_max_depth` fail the command; invalid discovered items are skipped with a
warning, and so are parent loops (those items are not shown). When it deletes an item it also deletes the tenants'
overrides of it (and reports how many). It never touches tenant custom links or the `hidden` flag, and warns when a
new key equals a tenant custom link's key (the config item wins; rename the link). Run
`authentication:sync-permissions` too, so the menu's permissions exist.

### Reading the tree

`GET /api/me/menu` returns nested nodes `{key, label, icon, route, url, badge, children}` for the current context
(the tenant comes from the user's tenant attribute or `X-Tenant`, as elsewhere). A config item is shown when the
user's active role holds one of its active permissions **and** one of each config ancestor's permissions, taken from
the config tree, and no config ancestor is hidden or limited to another context; so a tenant moving an item
elsewhere never shows it to more users. Children of a hidden item are
dropped, groups with no target and no visible children are dropped, and nothing deeper than `menu_max_depth` is
returned. The response carries an `ETag`; send it back in `If-None-Match` to get `304 Not Modified`.

The tree is cached per role permission set and tenant for `menu_cache_ttl` seconds (default 3600). These bump the
auth cache version, so the next request rebuilds the tree:

- any menu write (it clears the cached menus of every tenant, not only the writer's);
- an `authentication:sync-menu` run that changed something;
- saving or deleting a `Role` or `Permission` model, and `attach` / `detach` / `sync` / `toggle` /
  `updateExistingPivot` on `$role->permissions()` or `$permission->roles()` (again after the surrounding
  transaction commits). A save clears the cache even when nothing changed, so don't save roles or permissions on
  every request.

Changes written around Eloquent (`DB::table(...)`, mass `Permission::where(...)->update(...)`, SQL) do not; call
`ElgiborSolution\Authentication\Support\AuthCache::invalidate()` after them. A rebuild takes at most two queries;
a cached request makes 0 database queries (badges excepted; cache reads depend on your cache store).

### Tenant overrides and custom links

With `System.Menus.Edit`, inside a tenant, `POST /api/menus` with `scope=tenant`:

- and the `key` of a base item saves that tenant's override (`source: override` in `GET /api/menus`): `label`,
  `icon`, `order`, `parent_key` (`null` = top level) and `hidden`. Sending `permission`, `route`, `url`, `context`
  or `badge` is rejected with `422`. An override never changes who may see an item: moving it keeps the
  permissions of its config ancestors, and an override whose base item is gone is never shown or editable as a link.
- with any other (or no) `key` adds a custom link for the tenant (at most `menu_max_custom_links`, default 200).

With `System.Menus.Manage`, `scope=base` adds a global custom link (deleting one also deletes the tenants' overrides
of it), and `PATCH /api/menus/{id}` can set `hidden` on config items (the rest comes from config). Rows of another
tenant answer `404`. A `parent_key` that would create a loop or nest deeper than `menu_max_depth` answers `422`, and
so does a key another request stored first.

### Security notes

- Showing or hiding an item is not authorization. Protect every target route with its own permission.
- Filtering uses role permissions only; Gates you define in your app are not consulted.
- Labels are stored as plain text. Escape them when rendering.
- URLs outside the allow-list above (other schemes, `//host`, `user@host`, whitespace and Unicode spaces, control
  characters, backslashes) are rejected by the API and by `authentication:sync-menu`. Any https host is allowed
  unless you list the allowed hosts in `menu_url_hosts` (e.g. `['erp.example.com']`); relative paths always pass.

### Badges

```php
use ElgiborSolution\Authentication\Contracts\MenuBadge;
use Illuminate\Contracts\Auth\Authenticatable;

class OpenOrdersBadge implements MenuBadge
{
    public function value(Authenticatable $user, ?string $tenant): int|string|null
    {
        return Order::where('status', 'open')->count() ?: null;
    }
}
```

Badges are resolved on every request, after the cache. Keep them cheap. A badge that throws is reported through
your exception handler and shows `null`; the menu still loads.

### Custom resolver and testing

Bind your own `Contracts\MenuResolver` to replace the tree logic. In tests, `MenuFake::fake($tree)` returns a fixed
tree and offers `assertResolvedFor($user, $tenant)` and `assertNotResolved()`.

## Events

- `ElgiborSolution\Authentication\Events\UserAuthenticated` (`$user`, `$request`): dispatched synchronously right
  before a token is issued (after the password, or after the 2FA code for 2FA users). A listener returning `false`, a
  string or an array cancels the login with a `401` (see [Custom Login Validation](#advanced-custom-login-validation)).
- `Events\UserProvisioned` (`$user`, `?$subject`, `?$tenant`, `$created`): a user was created (`created` true) or an
  existing one linked; dispatched after commit.
- `Events\UserActivated` (`$user`, `?$tenant`): a provisioned user set a password; dispatched after commit.

## Performance

`tests/Performance/MenuBenchmarkTest.php` (`vendor/bin/phpunit --group performance`) resolves a 300-item menu (30
groups with 8 links each, plus 30 top-level links; the user holds half the permissions) 300 times. Cold = cache version bumped
before each run. Measured on 2 vCPU Intel Xeon Gold 6138 @ 2.00GHz (shared host, load average about 2), PHP 8.4.25,
array cache; median of three runs per database, in ms:

| Database | Resolver warm p50 / p95 | Resolver cold p50 / p95 | HTTP warm p50 / p95 | HTTP cold p50 / p95 |
| :--- | :--- | :--- | :--- | :--- |
| SQLite | 0.11 / 0.12 | 2.53 / 3.56 | 0.87 / 2.63 | 3.64 / 6.43 |
| MySQL 8.4 | 0.09 / 0.51 | 3.91 / 7.24 | 0.99 / 1.63 | 5.23 / 8.96 |
| PostgreSQL 16 | 0.09 / 0.10 | 4.42 / 7.71 | 0.88 / 1.66 | 4.99 / 7.93 |

Warm = 0 database queries (cache reads only); cold = at most 2 queries.

Provisioning (3.2) adds one query to `POST /api/login`: an `exists` on `user_activations.user_id` (unique index).
`POST /api/activate` runs at most 4 queries (asserted in `UserProvisioningTest`); every lookup is index-backed
(`user_activations.user_id`, `user_provisions(subject_type, subject_id)`, `users.uuid`, the login identifier).

## Testing

```bash
composer test            # PHPUnit (Orchestra Testbench)
composer analyse         # PHPStan level 5
composer openapi:check   # docs/openapi.json up to date
```

`tests/Feature/LegacyResponsesTest.php` pins every endpoint's 2.x response (envelope off) and its envelope form
(envelope on). In your app, test login flows with `actingAs($user, 'api')` and bind a fake
`ElgiborSolution\Authentication\Contracts\TwoFactorProvider` to control two-factor login.

`Testing\UserProvisionerFake::fake()` (testing env only) replaces `UserProvisioner`: it records calls and returns an
unsaved user, with `assertProvisioned(?callable)`, `assertProvisionedFor($subject)` and `assertNothingProvisioned()`.
To test a real activation, use `Notification::fake()` and read `$notification->code` from the sent
`ActivationCodeNotification`.

## Upgrading

3.0 moves the route settings into `routes.{enabled, prefix, middleware}`, renames `two_factor.path` /
`two_step_login.tenant_login_path` to relative `*.uri` keys, renames `elgibor-auth:install` to
`authentication:install` and drops Laravel 11. Default URLs and responses are unchanged. Step by step (also 1.x → 2.0):
[UPGRADE.md](UPGRADE.md).

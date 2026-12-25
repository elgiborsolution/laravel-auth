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
- Laravel 11.x or 12.x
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
    // Base URL prefix for all authentication endpoints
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
curl http://your-app/api/auth/me \
  -H "Authorization: Bearer <your-access-token>"
```

### 4. Manage Roles & Permissions
Create a new role with assigned permissions:

```bash
curl -X POST http://your-app/api/auth/roles \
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

## API Reference

### Public Authentication Routes
The login route is public and has '/auth' stripped from the prefix.

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **POST** | `/api/login` | Authenticate user and issue token | `email`, `password`, + `login_extra_fields` |

### Protected Authentication Routes
These routes require the `auth:api` middleware and are prefixed with `/api/auth`.

| Method | Endpoint | Description | Request Body |
| :--- | :--- | :--- | :--- |
| **GET** | `/api/auth/me` | Get current user profile (with roles/tenant) | — *(Requires Authorization Header)* |
| **POST** | `/api/auth/logout` | Revoke the current access token | — *(Requires Authorization Header)* |

### Authorization Admin Routes
All routes require the `auth:api` middleware. Routes marked with an ability also
require that Gate ability (see [Securing Admin Routes](#securing-admin-routes)); without it they return `403`.

| Method | Endpoint | Description | Ability |
| :--- | :--- | :--- | :--- |
| **GET** | `/roles` | List all roles (paginated and cached) | — |
| **POST** | `/roles` | Create a new role with specific permissions | `authentication.manage-roles` |
| **GET** | `/roles/{id}` | Show specific role details | — |
| **PUT** | `/roles/{id}` | Update an existing role | `authentication.manage-roles` |
| **DELETE** | `/roles/{id}` | Delete a role (if not protected) | `authentication.manage-roles` |
| **PUT** | `/roles/status/{id}` | Change role status | `authentication.manage-roles` |
| **GET** | `/permissions` | List all available permissions | — |
| **PATCH** | `/permissions/{id}/toggle-status` | Toggle permission status (Active 1 / Inactive 9) | `authentication.manage-roles` |
| **POST** | `/user/{uuid}/reset-password` | Set another user's password | `authentication.manage-users` |
| **GET** | `/user/password-status/{uuid}` | Read another user's password status | `authentication.manage-users` |

`POST /reset-password` (change your own password) now requires `current_password`
in addition to `password` and `password_confirmation`.

### Securing Admin Routes

Admin routes are denied by default. Access is granted through two Gate abilities,
which by default pass when the user's role holds the permission named in config:

```php
// config/authentication.php
'permissions' => [
    'manage_users' => 'users.manage',   // authentication.manage-users
    'manage_roles' => 'roles.manage',   // authentication.manage-roles
],
```

Create those rows in `permissions` and attach them to your admin role. To use your
own logic instead, redefine the abilities in your app's `AuthServiceProvider` / `AppServiceProvider::boot()`:

```php
Gate::define('authentication.manage-users', fn ($user) => $user->is_super_admin);
```

Only **active** roles and permissions count: setting a role inactive or a permission to status `9` revokes the access it grants.

Treat both abilities as superuser-level: `roles.manage` can attach any permission (including `users.manage`) to a role, and `users.manage` can reset any user's password.

`POST /api/login` is rate limited by `login_throttle` (default `5,1`: 5 attempts per minute per IP, successful ones included). Behind a load balancer or reverse proxy, configure Laravel's trusted proxies, or every user shares the proxy's IP and its limit.

#### Upgrading from v1.x

Before this change every logged-in user could reset any user's password and edit
roles/permissions. After upgrading, grant `users.manage` / `roles.manage` to your
admin role (or redefine the Gates) or the admin screens will get `403`, and update
"change password" forms to send `current_password`.

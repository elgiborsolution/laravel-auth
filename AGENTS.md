# elgibor-solution/laravel-authentication

API authentication (Laravel Passport tokens) plus custom roles and `Module.Resource.Action` permissions that every Elgibor package relies on for authorization.

## Install

```bash
composer require elgibor-solution/laravel-authentication
php artisan elgibor-auth:install          # publishes migrations, installs Passport, adds api guard + User traits
php artisan migrate
php artisan authentication:sync-permissions   # creates permission rows for this AND every installed package
```

- Publish tags: `authentication-config` (config/authentication.php), `authentication-migrations`, `authentication-routes` (copies routes/api.php to routes/auth-api.php; the package still loads its own routes).
- Migrations are auto-loaded (`loadMigrationsFrom`) and also publishable.
- Requires an `api` guard using the `passport` driver in config/auth.php, and the app User model using `Laravel\Passport\HasApiTokens` and `ElgiborSolution\Authentication\Traits\HasCustomRole` (the install command does both when it can).
- Keep Passport's password grant disabled: it would bypass `POST /api/login`, its listeners and two-factor login.

## Public API

- `Traits\HasCustomRole` (on the User model): `role()` (belongsTo `Role` via `roles_id`), `hasPermissionTo(string $name): bool` (active role + active permission only), `hasRole(string $roleName): bool`.
- `Models\Role` (`roles`; `permissions()` via `role_permissions`), `Models\Permission` (`permissions`; `NAME_PATTERN`, `isValidName(string): bool`), `Models\User` (plain model over `users`).
- `Gate::before` (registered by the service provider): any ability matching `Module.Resource.Action` is granted when `$user->hasPermissionTo($ability)`; otherwise returns null so app Gates/policies apply. So `can:Inventory.Items.Create`, `Gate::allows()`, `@can` work for every package.
- `Contracts\TwoFactorProvider`: `isEnabledFor($user): bool`, `verify($user, string $code): bool`, `sendCode($user): ?array`. Default binding `TwoFactor\Laravel2FAProvider` when `elgibor-solution/laravel-2fa` is installed (`bindIf`, so apps can bind their own).
- `Support\AuthCache`: version-keyed cache for role/permission lists; `invalidate()` after changes (never `Cache::flush()`).
- Commands: `elgibor-auth:install`; `authentication:sync-permissions {names?*} {--context=global} {--dry-run}`.

Routes (all paths fixed under `/api`; the `prefix` config key is deprecated and not read). Route group middleware = `authentication.middleware`.

| Method | Path | Ability | Purpose |
| --- | --- | --- | --- |
| POST | /api/login | none (throttle `login_throttle`) | Password login: token, or 2FA challenge |
| POST | `two_factor.path` (/api/login/two-factor) | none (limiter `authentication-two-factor`) | Exchange challenge + code for token |
| POST | /api/logout | auth:api | Revoke current token |
| GET | /api/me | auth:api | Current user (UserResource, `load_relations`) |
| POST | /api/reset-password | auth:api, throttle 5,1 | Change own password (needs `current_password`) |
| POST | `two_step_login.tenant_login_path` | auth:api, central-scope token | Tenant login step 2 (only when `two_step_login.enabled`) |
| GET | /api/roles, /api/roles/{role} | auth:api | List / show roles |
| GET | /api/permissions | auth:api | List permissions |
| POST | /api/roles | System.Roles.Create | Create role |
| PUT/PATCH | /api/roles/{role} | System.Roles.Edit | Update role |
| PUT | /api/roles/status/{id} | System.Roles.Edit | Change role status |
| DELETE | /api/roles/{role} | System.Roles.Delete | Delete role (not protected ones) |
| PATCH | /api/permissions/{id}/toggle-status | System.Permissions.Edit | Toggle permission 1/9 |
| POST | /api/user/{uuid}/reset-password | System.Users.ResetPassword | Set another user's password |
| GET | /api/user/password-status/{uuid} | System.Users.View | Another user's password status |

## Config (`config/authentication.php`)

- `prefix`: deprecated, not read (routes stay at fixed `/api/*` paths); removed next major.
- `middleware`: route group middleware (default `['api']`; add tenancy middleware here).
- `login_throttle`: `throttle` params for POST /api/login (default `'5,1'`, null disables).
- `permissions`: map key => ability guarding this package's admin routes (rename here).
- `permission_discovery`: `true` (default) makes `sync-permissions` also collect every other config's `permissions` key (flattened); `false` = only `authentication.permissions` + CLI names.
- `login_fields`: identifier fields accepted at login (`email`, `username`).
- `login_extra_fields`: extra required login fields (e.g. `tenant_id`), carried into 2FA step.
- `load_relations`: relations eager-loaded for `/api/me`.
- `two_step_login`: `enabled`, `tenant_login_path`, `include_tenants_on_login`, `include_tenant_in_response`, `tenant_relation`.
- `two_factor`: `enabled` (`'auto'`|true|false), `challenge_ttl`, `max_attempts`, `path`.

## Permissions

`System.Users.ResetPassword`, `System.Users.View`, `System.Roles.Create`, `System.Roles.Edit`, `System.Roles.Delete`, `System.Permissions.Edit`.

**Central sync for apps.** `php artisan authentication:sync-permissions` is the one command an app runs after installing any Elgibor package. It gathers `authentication.permissions`, CLI `names`, and (unless `permission_discovery` is false) the `permissions` key of every top-level config flattened recursively (list, map or nested map such as accounting's `resource => [action => name]`). Non-string leaves are ignored; discovered strings not matching `^[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*$` are skipped with a warning; invalid auth/CLI names fail the command. `--dry-run` prints `Would create: <name>` and writes nothing. Existing rows are never modified; reruns create nothing. New rows get `status = 1` and `context = --context`.

Packages integrate by exposing `'permissions' => ['key' => 'Module.Resource.Action']` (nesting allowed) in their config and guarding routes with `can:<name>`.

## Events

- `Events\UserAuthenticated($user, Request $request)`: fired once per login right before the token is issued (after the password, or after the 2FA code for 2FA users). A listener returning `false`, a string or an array cancels the login with 401.
- No webhooks.

## Testing in apps

- No fake shipped. Authenticate with `actingAs($user, 'api')` (the package's own tests map the `api` guard to the session driver), create `Role`/`Permission` rows and set `roles_id` to grant abilities.
- Bind a stub `Contracts\TwoFactorProvider` in the container to test 2FA login flows without laravel-2fa.
- Run `$this->artisan('authentication:sync-permissions')` in setup to get every package's permission rows.

## Invariants (do not break)

- Permission names are exactly three PascalCase segments; `Gate::before` only answers for that format and never denies (returns null otherwise).
- Inactive roles (`is_active` false) and inactive permissions (`status` != 1) grant nothing.
- 2FA challenges: stored hashed in cache, expiring, single use, attempt-limited; every failure returns the same 401.
- Never `Cache::flush()`; invalidate via `AuthCache::invalidate()`.
- `sync-permissions` is additive and idempotent: it never edits or deletes existing permissions.
- Released migrations are immutable: schema changes go in a new migration with rerun-safe guards (`Schema::hasTable` / `hasColumn`, as the existing migrations do).
- Full spec: `docs/openapi.json` (OpenAPI 3.1, request/response schemas, `x-permission`; includes the tenant-login route regardless of `two_step_login.enabled`).
- Admin route abilities come from `authentication.permissions` (configurable), not hard-coded strings.

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Orchestra Testbench, tests in `tests/Feature`, base `tests/TestCase.php`), `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- CI (`.github/workflows/ci.yml`): PHP 8.3 / Laravel 12 (testbench ^10) and PHP 8.4 / Laravel 13 (testbench ^11).
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer; tags use prefix `v` (e.g. `v2.1.0`). New config key/command/option = minor, docs-only = patch, breaking = major.

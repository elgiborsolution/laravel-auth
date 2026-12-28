# Upgrade guide

## From 3.1 to 3.2

No breaking changes. 3.2 adds user provisioning with activation codes (opt-in: nothing changes until you call
`UserProvisioner`):

```bash
php artisan migrate                              # user_provisions + user_activations
php artisan authentication:sync-permissions      # System.Users.ResendActivation
```

A `config/authentication.php` published before 3.2 keeps working: `activation.*` uses the package defaults and
`permissions.users_resend_activation` is added with its default name. Activation codes need `APP_KEY`. To deliver
codes by WhatsApp or laravel-email, install those packages and give your User model the `Notifiable` trait and the
routes they need (e.g. `routeNotificationForWhatsApp()`).

`POST /api/user/{uuid}/reset-password` changes:

- Tenant rule: an admin whose own tenant is null (central admin) may still reset any user. An admin with a tenant
  may reset only users of that tenant, or of a tenant `TenantResolver::allows($admin, $tenant)` permits (define the
  `elgibor.tenant-access` gate for multi-tenant admins). Everything else returns `404` (the existing "User not
  found" body). The rule applies when the users table has the `elgibor.tenancy.user_attribute` column or the
  target's tenant attribute (column, accessor or dotted path) has a value. If users belong to tenants only through
  a pivot table, add your own policy in front of this route.
- Password rules: `Password::defaults()` (default min 8, as before).
- Side effects: the target's Passport tokens are revoked, and a pending activation is deleted (no `UserActivated`
  event).

Rotating `APP_KEY` invalidates pending activation codes (admins resend).

## From 3.0 to 3.1

No breaking changes. 3.1 adds menu management:

```bash
php artisan migrate                              # menu_items table + role_permissions(roles_id) index
php artisan authentication:sync-permissions      # System.Menus.View / Edit / Manage
php artisan authentication:sync-menu             # store config menu items
```

Attach the `System.Menus.*` permissions to the roles that manage menus. A `config/authentication.php` published
before 3.1 keeps working: the new `menu*` keys use the package defaults, and when its `permissions` map has none of
`menus_view`, `menus_edit`, `menus_manage`, those three are added with their default names. Other keys you removed
from `permissions` stay removed.

Role and permission caches are now also cleared when `Role` / `Permission` models are saved or deleted and when
`$role->permissions()` is attached, detached or synced. If you change roles or permissions with raw queries, call
`ElgiborSolution\Authentication\Support\AuthCache::invalidate()` afterwards.

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.1 (installed automatically), PHP ^8.3, Laravel 12 or 13
(Laravel 11 is no longer supported). Default URLs, route names, middleware and response bodies do not change.

### Config

Deploy with `php artisan config:clear` before `php artisan config:cache`: a config cache built under 2.x has no
`routes` block and makes every request throw `LegacyConfigException` until it is rebuilt.

Route settings move into one `routes` block; every package path is relative to `routes.prefix`.

```diff
- 'prefix' => 'api/auth',          // never read
- 'middleware' => ['api', 'tenant'],
+ 'routes' => [
+     'enabled' => true,
+     'prefix' => 'api',
+     'middleware' => ['api', 'tenant'],
+ ],

  'two_step_login' => [
      'enabled' => true,
-     'tenant_login_path' => 'api/tenant-login',
+     'tenant_login_uri' => 'tenant-login',
      ...
  ],

  'two_factor' => [
      ...
-     'path' => 'api/login/two-factor',
+     'uri' => 'login/two-factor',
  ],
```

- A published 2.x file whose removed keys still hold the shipped defaults (`prefix` = `api/auth`,
  `middleware` = `['api']`, `two_factor.path` = `api/login/two-factor`, `two_step_login.tenant_login_path` =
  `api/tenant-login`) keeps working: those values are ignored and the new defaults apply.
- A **customized** removed key throws `ElgiborSolution\Support\Exceptions\LegacyConfigException` until it is moved
  (HTTP requests, queue workers, `route:cache` / `optimize` / `config:cache`, `authentication:sync-permissions`,
  `migrate`). Only maintenance commands (`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`,
  `optimize:clear`, `route:clear`, `about`, `list`, `help`, `authentication:install`) warn, so you can fix the file.
- A published `routes` block without `prefix` throws the same way (and registers no routes in maintenance commands).
- If you customized the paths, convert them: `api/auth/2fa` with prefix `api` becomes `two_factor.uri` = `auth/2fa`.
  `routes.prefix` now also moves every package route (e.g. `'prefix' => 'api/auth'` serves `/api/auth/login`).
- If you published the routes file (`authentication-routes` tag, `routes/auth-api.php`) and load it yourself,
  republish it: its paths are now relative (`login`, `me`, `roles`, ...) and expect the `routes.prefix` group.

### Responses (optional)

Unchanged by default. With `ELGIBOR_RESPONSE_ENVELOPE=true` (laravel-support, one switch per app) every package
route answers `{status, message, data, errors}`; frontends must then read the token from `data.token`:

```diff
- {"token": "eyJ...", "data": {"user": {...}, "tenants": [...]}}
+ {"status": 200, "message": "OK", "data": {"token": "eyJ...", "user": {...}, "tenants": [...]}, "errors": null}

- {"two_factor_required": true, "challenge": "...", "expires_in": 300, "method": "totp"}
+ {"status": 200, "message": "OK", "data": {"two_factor_required": true, "challenge": "...", "expires_in": 300, "method": "totp"}, "errors": null}

- {"token": "eyJ...", "data": {"tenant": {...}}}
+ {"status": 200, "message": "OK", "data": {"token": "eyJ...", "tenant": {...}}, "errors": null}

- {"status": 200, "message": "Role updated successfully", "data": {...}}
+ {"status": 200, "message": "Role updated successfully", "data": {...}, "errors": null}

- {"status": 200, "message": "Roles retrieved successfully", "data": {"current_page": 1, "data": [...], ...}}
+ {"status": 200, "message": "Roles retrieved successfully", "data": [...], "errors": null, "meta": {"current_page": 1, "per_page": 15, "total": 42, "last_page": 3}}

- {"status": 422, "message": "Validation Error", "errors": {"email": [...]}, "data": null}
+ {"status": 422, "message": "Validation Error", "data": null, "errors": {"email": [...]}}

- {"status": 404, "message": null, "errors": "Role not found", "data": null}
+ {"status": 404, "message": "Role not found", "data": null, "errors": null}

- {"message": "Unauthenticated."}
+ {"status": 401, "message": "Unauthenticated.", "data": null, "errors": null}

- {"message": "Server Error"}
+ {"status": 500, "message": "Server error.", "data": null, "errors": null}
```

### Commands

```diff
- php artisan elgibor-auth:install
+ php artisan authentication:install [--force]
```

It now also publishes `config/authentication.php` and keeps already published files unless `--force`. Each Passport
step runs only when needed: migrations only if not yet published, keys only if neither `oauth-private.key` nor
`passport.private_key` exists (existing keys are never overwritten, also not in tenancy mode), and the personal
access client only if none exists (it no longer calls `passport:install`, which created a new client every run).

## From 1.x to 2.0


Before v2 every logged-in user could reset any user's password and edit roles/permissions.
After upgrading:

1. Run `php artisan authentication:sync-permissions` and attach the `System.*` permissions above to your admin role, or the admin screens get `403`.
2. Rename existing permissions to `Module.Resource.Action` if you want them to work with `can:` / `@can` (old names keep working with `hasPermissionTo()`).
3. Update "change password" forms to send `current_password`.
4. Two-factor login: users with 2FA enabled (laravel-2fa installed, or your own `TwoFactorProvider`) no longer get a token from `POST /api/login`. Frontends must handle `two_factor_required: true` by asking for the code and calling `POST /api/login/two-factor` (see [Two-factor login](#two-factor-login)). Set `authentication.two_factor.enabled` to `false` to keep the old behaviour.

### 2.1.1: `authentication.prefix` deprecated

The `prefix` config key (`'api/auth'`) was never applied to the routes, which were registered at fixed paths under
`/api`. It was deprecated in 2.1.1 and is removed in 3.0 (see above).

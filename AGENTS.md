# elgibor-solution/laravel-authentication

API authentication (Laravel Passport tokens) plus custom roles and `Module.Resource.Action` permissions that every Elgibor package relies on for authorization.

## Install

```bash
composer require elgibor-solution/laravel-authentication
php artisan authentication:install        # publishes config + migrations, Passport migrations/keys/personal client only when missing, adds api guard + User traits (--force overwrites)
php artisan migrate
php artisan authentication:sync-permissions   # creates permission rows for this AND every installed package
php artisan authentication:sync-menu          # stores config menu items (this + every package's `menu` key)
```

- Publish tags: `authentication-config` (config/authentication.php), `authentication-migrations`, `authentication-routes` (copies routes/api.php to routes/auth-api.php; the package still loads its own routes).
- Migrations are auto-loaded (`loadMigrationsFrom`) and also publishable.
- Requires an `api` guard using the `passport` driver in config/auth.php, and the app User model using `Laravel\Passport\HasApiTokens` and `ElgiborSolution\Authentication\Traits\HasCustomRole` (the install command does both when it can).
- Requires `elgibor-solution/laravel-support` ^1.1 (routes via `PackageRoutes::api()`, optional envelope, `LegacyConfig`); Laravel 12/13, PHP ^8.3.
- Keep Passport's password grant disabled: it would bypass `POST /api/login`, its listeners and two-factor login.

## Public API

- `Traits\HasCustomRole` (on the User model): `role()` (belongsTo `Role` via `roles_id`), `hasPermissionTo(string $name): bool` (active role + active permission only), `hasRole(string $roleName): bool`.
- `Models\Role` (`roles`; `permissions()` via `role_permissions`), `Models\Permission` (`permissions`; `NAME_PATTERN`, `isValidName(string): bool`), `Models\User` (plain model over `users`).
- `Gate::before` (registered by the service provider): any ability matching `Module.Resource.Action` is granted when `$user->hasPermissionTo($ability)`; otherwise returns null so app Gates/policies apply. So `can:Inventory.Items.Create`, `Gate::allows()`, `@can` work for every package.
- `Contracts\TwoFactorProvider`: `isEnabledFor($user): bool`, `verify($user, string $code): bool`, `sendCode($user): ?array`. Default binding `TwoFactor\Laravel2FAProvider` when `elgibor-solution/laravel-2fa` is installed (`bindIf`, so apps can bind their own).
- `Support\AuthCache`: version-keyed cache for role/permission lists and menus; `invalidate()` after changes (never `Cache::flush()`). `Role`/`Permission` model saves/deletes and pivot writes through `$role->permissions()` / `$permission->roles()` (`Models\Concerns\InvalidatesAuthCache`, `Support\InvalidatingBelongsToMany`) call it (now and after commit); `saved` fires on no-change saves too, so don't save them per request; raw DB / bulk query-builder writes must call it themselves.
- Commands: `authentication:install {--force}` (rerun-safe); `authentication:sync-permissions {names?*} {--context=global} {--dry-run}`; `authentication:sync-menu {--dry-run}`.
- Provisioning (3.2): `Facades\UserProvisioner` / `Provisioning\UserProvisioner` (singleton): `provision(array $attributes, array $roles = [], ?string $tenant = null, ?Model $subject = null, ?array $channels = null, ?string $match = null): Model`, `provisionFor(Model $subject, array $spec, ?string $tenant = null): Model` (module spec `on_approved.provision_user` block), `isPending(Model $user): bool`, `userFor(Model $subject): ?Model`. `Provisioning\ActivationCodes` (`issue`, `resend($user, bool $force)`, `activate($user, $code, $password, ?$tenant): bool`), `Provisioning\UserProvisioningException` (ApiException 409 `USER_ALREADY_EXISTS`), `Models\UserProvision` (`user_provisions`), `Models\UserActivation` (`user_activations`, pending rows only), `Notifications\ActivationCodeNotification($code, $expiresAt, $channels, ?$tenant)` (`mail`, `database` without code, `toWhatsApp`, `toEsolutionEmail`; optional packages referenced by string), `Events\UserProvisioned`, `Events\UserActivated` (after commit), `Testing\UserProvisionerFake`.
- Menu (3.1): `Models\MenuItem` (`menu_items`; `tenant_id` null = base row; `source` `config`|`custom`), `Contracts\MenuResolver::tree($user, ?string $tenant): array` (default `Menu\DefaultMenuResolver`, `bindIf`), `Contracts\MenuBadge::value($user, ?string $tenant): int|string|null`, `Menu\MenuDefinition` (key pattern, URL allow-list, item validation), `Support\ConfigDiscovery::sections($section)` (shared by sync-permissions and sync-menu), `Testing\MenuFake`.

Routes: one `PackageRoutes::api('authentication')` group; paths relative to `routes.prefix` (default `api`, shown below), group middleware = `routes.middleware` (default `['api']`), `auth:api` added in code to protected routes. Spec: `docs/openapi.json`.

| Method | Path | Ability | Purpose |
| --- | --- | --- | --- |
| POST | /api/login | none (throttle `login_throttle`) | Password login: token, or 2FA challenge |
| POST | `two_factor.uri` (/api/login/two-factor) | none (limiter `authentication-two-factor`) | Exchange challenge + code for token |
| POST | /api/logout | auth:api | Revoke current token |
| GET | /api/me | auth:api | Current user (UserResource, `load_relations`) |
| POST | /api/reset-password | auth:api, throttle 5,1 | Change own password (needs `current_password`) |
| POST | `two_step_login.tenant_login_uri` (/api/tenant-login) | auth:api, central-scope token | Tenant login step 2 (only when `two_step_login.enabled`) |
| GET | /api/roles, /api/roles/{role} | auth:api | List / show roles |
| GET | /api/permissions | auth:api | List permissions |
| POST | /api/roles | System.Roles.Create | Create role |
| PUT/PATCH | /api/roles/{role} | System.Roles.Edit | Update role |
| PUT | /api/roles/status/{id} | System.Roles.Edit | Change role status |
| DELETE | /api/roles/{role} | System.Roles.Delete | Delete role (not protected ones) |
| PATCH | /api/permissions/{id}/toggle-status | System.Permissions.Edit | Toggle permission 1/9 |
| POST | /api/user/{uuid}/reset-password | System.Users.ResetPassword | Set another user's password |
| GET | /api/user/password-status/{uuid} | System.Users.View | Another user's password status |
| POST | /api/activate | none (limiter `authentication-activation`) | Activate a provisioned user: code + new password |
| POST | /api/activate/resend | none (limiter `authentication-activation-resend`) | New code; same 200 for every identifier |
| POST | /api/user/{uuid}/activation/resend | System.Users.ResendActivation, throttle 10,1 | Admin resend (current tenant only, else 404); resets attempts, clears lock |
| GET | /api/me/menu | auth:api | User's menu tree; ETag / 304 |
| GET | /api/menus | System.Menus.View | Base rows + current tenant's rows |
| POST | /api/menus | System.Menus.Manage (`scope=base`) / System.Menus.Edit (`scope=tenant`) | Custom link or tenant override |
| PATCH/DELETE | /api/menus/{id} | Manage (base row) / Edit (own tenant row) | Update / delete; other tenant's row = 404 |

## Config (`config/authentication.php`)

- `routes`: `enabled` (false = no routes), `prefix` (default `api`, required), `middleware` (default `['api']`; add tenancy middleware here).
- `login_throttle`: `throttle` params for POST /api/login (default `'5,1'`, null disables).
- `permissions`: map key => ability guarding this package's admin routes (rename here).
- `permission_discovery`: `true` (default) makes `sync-permissions` also collect every other config's `permissions` key (flattened); `false` = only `authentication.permissions` + CLI names.
- `menu`: list of items (`key`, `label`, `icon`, `route` or `url`, `parent`, `order`, `permission` string or any-of list, `context` global|tenant|all, `badge` MenuBadge class); `menu_discovery` (default true) also collects every other config's `menu` key; `menu_cache_ttl` (default 3600 s); `menu_max_depth` (default 5); `menu_max_custom_links` per tenant (default 200); `menu_url_hosts` (null = any https host, or a list of allowed hosts).
- `activation`: `code_length` (6), `ttl` (1440 min), `max_attempts` (5, total per activation; then locked until admin resend), `channels` (`['mail']`), `notification` (class), `whatsapp_template` (null or `{name, language, copy_code_button}`).
- `login_fields`: identifier fields accepted at login (`email`, `username`).
- `login_extra_fields`: extra required login fields (e.g. `tenant_id`), carried into 2FA step.
- `load_relations`: relations eager-loaded for `/api/me`.
- `two_step_login`: `enabled`, `tenant_login_uri` (relative to `routes.prefix`), `include_tenants_on_login`, `include_tenant_in_response`, `tenant_relation`.
- `two_factor`: `enabled` (`'auto'`|true|false), `challenge_ttl`, `max_attempts`, `uri` (relative to `routes.prefix`).
- Removed in 3.0 (customized value -> `LegacyConfigException`, untouched 2.x default inert; see UPGRADE.md): `prefix`, `middleware`, `two_factor.path`, `two_step_login.tenant_login_path`.
- Response shape: `ELGIBOR_RESPONSE_ENVELOPE` (laravel-support `elgibor.responses.envelope`, default false). Off = 2.x bodies; on = `{status, message, data, errors}` (login: `data.token`).

## Permissions

`System.Users.ResetPassword`, `System.Users.View`, `System.Users.ResendActivation`, `System.Roles.Create`, `System.Roles.Edit`, `System.Roles.Delete`, `System.Permissions.Edit`, `System.Menus.View`, `System.Menus.Edit`, `System.Menus.Manage`.

**Central sync for apps.** `php artisan authentication:sync-permissions` is the one command an app runs after installing any Elgibor package. It gathers `authentication.permissions`, CLI `names`, and (unless `permission_discovery` is false) the `permissions` key of every top-level config flattened recursively (list, map or nested map such as accounting's `resource => [action => name]`). Non-string leaves are ignored; discovered strings not matching `^[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*$` are skipped with a warning; invalid auth/CLI names fail the command. `--dry-run` prints `Would create: <name>` and writes nothing. Existing rows are never modified; reruns create nothing. New rows get `status = 1` and `context = --context`.

Packages integrate by exposing `'permissions' => ['key' => 'Module.Resource.Action']` (nesting allowed) in their config and guarding routes with `can:<name>`.

## Events

- `Events\UserAuthenticated($user, Request $request)`: fired once per login right before the token is issued (after the password, or after the 2FA code for 2FA users). A listener returning `false`, a string or an array cancels the login with 401.
- `Events\UserProvisioned($user, ?$subject, ?$tenant, bool $created)`, `Events\UserActivated($user, ?$tenant)`: `ShouldDispatchAfterCommit`.
- No webhooks.

## Testing in apps

- `Testing\MenuFake::fake($tree)` (testing env only) returns a fixed tree; `assertResolvedFor($user, $tenant)`, `assertNotResolved()`. No other fake. Authenticate with `actingAs($user, 'api')` (the package's own tests map the `api` guard to the session driver), create `Role`/`Permission` rows and set `roles_id` to grant abilities.
- Bind a stub `Contracts\TwoFactorProvider` in the container to test 2FA login flows without laravel-2fa.
- Run `$this->artisan('authentication:sync-permissions')` in setup to get every package's permission rows.

## Invariants (do not break)

- Permission names are exactly three PascalCase segments; `Gate::before` only answers for that format and never denies (returns null otherwise).
- Inactive roles (`is_active` false) and inactive permissions (`status` != 1) grant nothing.
- 2FA challenges: stored hashed in cache, expiring, single use, attempt-limited; every failure returns the same 401.
- Activation codes: only an HMAC (APP_KEY + user id) is stored, `hash_equals`, single use (row deleted), expiring, `max_attempts` total then code burned + locked until provisioning/admin resend (public resend never resets attempts or lock; limiter key = findUser() fields, trimmed + lowercased); never logged (delivery errors reported without message), notification must not implement ShouldQueue, never in the `database` notification payload, notification not queued. Activate/resend give one response for every failure / identifier; identifier matching several users = no match. Pending users (row in `user_activations`) are refused at login with the wrong-password 401.
- Provisioning is idempotent per subject (`unique(subject_type, subject_id)`), joins the caller's transaction, never changes an existing user it links (`match`, pending + same role unless `forceLink`), refuses privileged attribute keys, maps unique violations to 409.
- `POST /user/{uuid}/reset-password`: central admin (own tenant null) = any user; tenant admin = own tenant or `TenantResolver::allows()`; else 404. Scoped when users has the tenant column or the target's tenant attribute is non-null (pivot-only tenancy needs an app policy). `Password::defaults()`; revokes tokens; deletes a pending activation without `UserActivated`.
- Public resend works in an `app()->terminating()` callback (runs once), never queued.
- Never `Cache::flush()`; invalidate via `AuthCache::invalidate()`.
- `sync-permissions` is additive and idempotent: it never edits or deletes existing permissions.
- Released migrations are immutable: schema changes go in a new migration with rerun-safe guards (`Schema::hasTable` / `hasColumn`, as the existing migrations do).
- Full spec: `docs/openapi.json` (OpenAPI 3.1, request/response schemas, `x-permission`; includes the tenant-login route regardless of `two_step_login.enabled`).
- Both envelope modes: off = byte-identical to 2.x (golden fixtures `tests/Fixtures/legacy/responses.json`, `LegacyResponsesTest`; never re-record to make a change pass); on = mechanical conversion (login token inside `data`). Login responses are consumed by frontends.
- Default URLs, route names and middleware never change without a major (route dump before/after).
- Menu: a tenant override (`source = override`) changes only label/icon/order/parent_key/hidden; it can never change an item's permission, route, url, context or badge (API returns 422; the resolver ignores such columns on override rows). A config item's visibility = its own permission AND every config ancestor's (from the base tree), and no config ancestor hidden or out of context, so re-parenting never widens access. Overrides without a base row are skipped by the resolver, deleted by sync / base deletes, and stay non-editable as links.
- Menu structure: depth <= `menu_max_depth` and no parent cycles (API 422, sync fails on depth / warns on loops, resolver cuts). `route` matches `^[A-Za-z0-9_.-]{1,191}$`. Uniqueness: `unique(tenant_scope, key)` where `tenant_scope` = tenant_id or '' (set by the model), so base keys are unique too.
- Menu URLs: only `/relative` (not `//`) or `https://host`; no whitespace, control characters or backslashes. Labels are plain text (frontends escape).
- Menu cache: keyed by `AuthCache` version + tenant + role permission set; every menu write, sync-menu change and role/permission change calls `AuthCache::invalidate()`. Cold build <= 2 queries, warm 0 DB queries (tests in `tests/Feature/MenuTest.php`, regressions in `MenuHardeningTest.php`). Any menu write clears every tenant's cached menu. Showing an item is not authorization.
- `sync-menu` never touches tenant rows or `hidden`.
- Admin route abilities come from `authentication.permissions` (configurable), not hard-coded strings.

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Orchestra Testbench, tests in `tests/Feature`, base `tests/TestCase.php`), `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- `composer analyse`: PHPStan level 5 with `phpstan-baseline.neon` (fix new findings, don't baseline them). `vendor/bin/esol-lint readme README.md` checks the required README headings.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13 (4 cells); the 8.4/13 cell also runs openapi:check, analyse and the README lint; a `database` job runs `--group database` on MySQL 8.4 and PostgreSQL 16 (`TEST_DB_DRIVER` + `DB_*` env). `--group performance` (excluded by default) is the menu benchmark.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer; tags use prefix `v` (e.g. `v3.0.0`). Breaking changes get an UPGRADE.md section. New config key/command/option = minor, docs-only = patch, breaking = major.

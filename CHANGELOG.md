# Changelog

All notable changes to this package are documented here ([Keep a Changelog](https://keepachangelog.com/en/1.1.0/), [SemVer](https://semver.org/)).

## [Unreleased] - 3.2.0

### Added
- User provisioning (new migration `2026_12_28_000000_create_user_provisioning_tables`: `user_provisions`,
  `user_activations`):
  - `UserProvisioner` (facade + service): `provision($attributes, roles:, tenant:, subject:, channels:, match:)`
    creates an inactive user for a domain record inside the caller's transaction, assigns the role, links the
    subject (`unique(subject_type, subject_id)`, idempotent) and sends an activation code after commit;
    `provisionFor($subject, $spec)` takes a module spec `provision_user` block; `isPending()`, `userFor()`.
    Existing users (case-insensitive lookup, or a unique violation): `UserProvisioningException` (409
    `USER_ALREADY_EXISTS`); `match` links a pending user with the requested role, others need `forceLink`
    (409 `USER_LINK_REFUSED`). Privileged attribute keys are refused.
  - Activation codes: numeric, keyed hash at rest, single use, expiring, total attempt limit per activation (locked
    until an admin resends; public resends keep the counter); delivered by
    `ActivationCodeNotification` on configurable channels (`mail`, `database` without the code, `whatsapp`,
    `esolution-email`; those packages stay optional).
  - Routes `POST {prefix}/activate`, `POST {prefix}/activate/resend` (rate-limited, uniform responses) and
    `POST {prefix}/user/{uuid}/activation/resend` (`System.Users.ResendActivation`, current tenant only).
  - Events `UserProvisioned`, `UserActivated` (after commit); `Testing\UserProvisionerFake`.
  - Config `activation.*`; permission key `users_resend_activation` (added automatically to older published configs).

### Changed
- `POST {prefix}/user/{uuid}/reset-password` applies a tenant rule: an admin without a tenant (central) may reset any
  user; an admin with a tenant only users of that tenant or of a tenant `TenantResolver::allows()` permits; others
  get the existing 404. Checked when the users table has the tenant column or the user's tenant attribute has a
  value (pivot-only tenancy needs an app policy). It applies `Password::defaults()`, and as side effects revokes the
  user's Passport tokens and deletes a pending activation (no `UserActivated` event).
- `POST {prefix}/login` refuses users with a pending activation (same 401 as a wrong password). Apps that never
  provision users are unaffected.

## [3.1.0] - 2026-12-27

### Added
- Menu management (`menu_items` table, new migration `2026_12_27_000000_create_menu_items_table`):
  - Items declared in `config('authentication.menu')` and, with `menu_discovery` (default on), every other
    config's `menu` list; `php artisan authentication:sync-menu [--dry-run]` stores them as base rows (removes
    dropped ones, never touches tenant rows or the base `hidden` flag).
  - `GET {prefix}/me/menu`: the user's tree, filtered server-side by role permissions (`permission` = any of)
    and tenant context, with tenant overrides and custom links applied; `ETag` / `If-None-Match` → `304`.
  - Admin API `GET/POST {prefix}/menus`, `PATCH/DELETE {prefix}/menus/{id}` with `System.Menus.View`,
    `System.Menus.Edit` (own tenant: rename, reorder, hide, re-parent, custom links) and
    `System.Menus.Manage` (base rows). Overrides cannot change an item's permission, route, url or context.
  - `url` accepts only `/relative` paths and `https://` URLs; labels are plain text (max 100), stored as is.
  - Badges via `Contracts\MenuBadge` classes; `Contracts\MenuResolver` + `Testing\MenuFake` for app tests.
  - A config item also needs one permission of each config ancestor, and no hidden or out-of-context config
    ancestor, so a tenant re-parent cannot widen access.
    Overrides are stored as `source=override`; sync and base deletes remove overrides of removed items.
  - Limits: `menu_max_depth` (5), `menu_max_custom_links` per tenant (200), optional `menu_url_hosts`; parent
    loops and too-deep parents answer 422; `route` must be a route name; base keys are unique (`tenant_scope`).
  - A throwing badge is reported and shows `null`.
  - Cached per (tenant, permission set, menu version); role/permission changes, menu writes and sync bump the
    version. Cold build at most 2 queries, warm 0 DB queries (tested); p50/p95 in README "Performance".
- Index on `role_permissions.roles_id` when missing (PostgreSQL does not index foreign keys).
- CI: MySQL 8.4 and PostgreSQL 16 job for the database tests (`--group database`).

### Changed
- `authentication:sync-permissions` discovery shares `Support\ConfigDiscovery` with `sync-menu` (same behaviour).
- `authentication:install` prints `authentication:sync-menu` as a next step.
- A published config whose `permissions` has none of `menus_view` / `menus_edit` / `menus_manage` gets those three
  (default names); other keys an app removed stay removed.
- `Role` / `Permission` model saves and deletes, and pivot writes through `permissions()` / `roles()`, now clear the
  auth cache (`AuthCache::invalidate()`); the cache version token no longer uses `Str::uuid()`.

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30).
- Requires `elgibor-solution/laravel-support` ^1.1 and Laravel 12 or 13 (Laravel 11 dropped; PHP ^8.3 unchanged).
- Routes config: `routes.{enabled, prefix, middleware}` (defaults `true`, `api`, `['api']`) replaces the top-level
  `middleware` key; the never-read `prefix` key is removed. Every package path is now relative to `routes.prefix`;
  default URLs, route names and middleware are unchanged.
- `two_factor.path` → `two_factor.uri` (`login/two-factor`) and `two_step_login.tenant_login_path` →
  `two_step_login.tenant_login_uri` (`tenant-login`), both relative to `routes.prefix`.
- A customized removed key (`prefix`, `middleware`, `two_factor.path`, `two_step_login.tenant_login_path`) throws
  `LegacyConfigException` (HTTP, workers, `route:cache`, package commands); maintenance commands
  (`package:discover`, `vendor:publish`, `config:clear`, `authentication:install`, ...) only warn. Untouched 2.x
  defaults are inert. A published `routes` block without `prefix` throws the same way.
- Install command renamed `elgibor-auth:install` → `authentication:install`.
- Run `config:clear` before `config:cache` when deploying: a 2.x config cache has no `routes` block and throws.
- The published routes file (`authentication-routes` tag) now uses paths relative to `routes.prefix`; republish it if you load it yourself.

### Added
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`, laravel-support): `{status, message, data, errors}`
  on every package route; login / two-factor / tenant login return `data: {token, user, tenants?}` /
  `data: {token, tenant}`; the 2FA challenge sits in `data`; `?page=` role/permission lists return `data` + `meta`;
  errors (validation, 401, 403, 404, 500) render as the envelope. Off by default: every response is byte-identical
  to 2.2.1 (golden tests over every endpoint).
- `authentication:install --force`; it now also publishes `authentication-config`, is rerun-safe (keeps published
  files; Passport migrations published once; existing Passport keys never overwritten, also in tenancy mode where 2.x
  forced `passport:keys --force`; personal access client created only if none exists instead of `passport:install`
  on every run) and prints the permissions/next steps.
- `UPGRADE.md`, PHPStan level 5 (`composer analyse`, baseline), Dependabot, CODEOWNERS; CI on PHP 8.3/8.4 ×
  Laravel 12/13 with PHPStan, README lint and the OpenAPI check.

### Changed
- OpenAPI spec regenerated: 2xx responses document both the legacy body and the envelope.

## [2.2.1] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree.

## [2.2.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every package route (request/response schemas, bearer auth, required permission in `x-permission`), generated with dedoc/scramble (dev-only, pinned `0.13.55`) via `tools/openapi.php`. The tenant-login route is included although it is only registered when `two_step_login.enabled` is true.
- `composer openapi` (regenerate) and `composer openapi:check` (fails on drift; runs in CI on PHP 8.4 / Laravel 13).
- Scramble `#[BodyParameter]` / `#[Response]` attributes and PHPDoc on `AuthController::login`, `twoFactorLogin`, `tenantLogin` and `RoleController::status` to document dynamic login fields and response bodies. Attributes are inert at runtime (no behaviour change; scramble is not required in apps).

### Removed
- `Elgibor_Authentication.postman_collection.json`, superseded by `docs/openapi.json`.

## [2.1.1] - 2026-12-26

### Deprecated
- Config key `authentication.prefix`: it was never applied to the routes (fixed paths under `/api`), and
  applying its default `api/auth` would move every route. It stays ignored and is removed in the next major.
  Documentation and config comment only; no behaviour change.

## [2.1.0] - 2026-12-26

### Added
- `authentication:sync-permissions` auto-discovers permissions from every installed package: besides `authentication.permissions` and CLI names it collects the `permissions` key of every top-level config, flattened recursively (lists, maps and nested maps such as laravel-accounting's). Non-string leaves are ignored; strings not matching `Module.Resource.Action` are skipped with a warning.
- `--dry-run` option for `authentication:sync-permissions`: lists what would be created, writes nothing.
- Config `authentication.permission_discovery` (default `true`) to turn auto-discovery off.
- `AGENTS.md`, `CLAUDE.md` and `llms.txt` describing the package for developers and AI agents.

### Fixed
- README listed `/api/auth/me`, `/api/auth/logout` and `/api/auth/roles`; the routes are `/api/me`, `/api/logout`, `/api/roles` (the `prefix` config key is not read).

## [2.0.1] - 2026-12-26

### Fixed
- Role and permission changes no longer call `Cache::flush()`, which wiped the entire application cache (sessions on the cache driver, rate-limiter counters, other apps' keys on a shared Redis). The package now invalidates only its own role/permission list caches via a version key (`elgibor_auth:cache_version`).

## [2.0.0] - 2026-12-25

### Security
- Admin routes (reset another user's password, password status, role create/edit/delete/status, permission toggle) now require permissions; previously any authenticated user could call them.
- `POST /api/login` rate limited (`login_throttle`, default `5,1`).
- `POST /api/reset-password` requires `current_password` and is rate limited.
- Inactive roles and inactive permissions grant nothing.
- Two-factor authentication is enforced at login: users with 2FA enabled get a short-lived, single-use, attempt-limited challenge instead of a token, and exchange it with a code at `POST /api/login/two-factor`.

### Added
- `Module.Resource.Action` permission standard (e.g. `System.Users.Edit`): any ability in that format resolves through the user's role permissions via `Gate::before`.
- `php artisan authentication:sync-permissions [names...]`.
- Test suite (Testbench) and CI.
- `authentication.two_factor` config and `Contracts\TwoFactorProvider`; default adapter over `elgibor-solution/laravel-2fa` when installed.

### Changed (breaking)
- Grant `System.Users.*`, `System.Roles.*`, `System.Permissions.Edit` to admin roles (see README › Upgrading from v1.x).
- Change-password requests must send `current_password`.
- `POST /api/login` may return `{ two_factor_required: true, challenge, expires_in, method }` (no token) for users with 2FA enabled; frontends must handle it (see README › Two-factor login). For those users `UserAuthenticated` now fires after the code, not after the password.

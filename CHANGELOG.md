# Changelog

All notable changes to this package are documented here ([Keep a Changelog](https://keepachangelog.com/en/1.1.0/), [SemVer](https://semver.org/)).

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

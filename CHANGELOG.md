# Changelog

All notable changes to this package are documented here ([Keep a Changelog](https://keepachangelog.com/en/1.1.0/), [SemVer](https://semver.org/)).

## [2.0.0] - Unreleased

### Security
- Admin routes (reset another user's password, password status, role create/edit/delete/status, permission toggle) now require permissions; previously any authenticated user could call them.
- `POST /api/login` rate limited (`login_throttle`, default `5,1`).
- `POST /api/reset-password` requires `current_password` and is rate limited.
- Inactive roles and inactive permissions grant nothing.

### Added
- `Module.Resource.Action` permission standard (e.g. `System.Users.Edit`): any ability in that format resolves through the user's role permissions via `Gate::before`.
- `php artisan authentication:sync-permissions [names...]`.
- Test suite (Testbench) and CI.

### Changed (breaking)
- Grant `System.Users.*`, `System.Roles.*`, `System.Permissions.Edit` to admin roles (see README › Upgrading from v1.x).
- Change-password requests must send `current_password`.

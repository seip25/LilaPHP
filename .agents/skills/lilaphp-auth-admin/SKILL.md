---
name: lilaphp-auth-admin
description: >-
  Configure authentication, roles and permissions, TOTP 2FA (/profile and
  /login?step=2fa), and the built-in /admin panel (admin:init, admin:create,
  Core\Admin) in LilaPHP v2.3+. Use when implementing login, RBAC, 2FA, or
  admin dashboards.
---

# LilaPHP Auth, 2FA & Built-in `/admin` Panel

Use this guide when setting up authentication, roles/permissions, TOTP 2FA, or the `/admin` dashboard in LilaPHP v2.3+.

## 1. Starter Auth & Profile 2FA
Projects initialized with `lila init --auth=login` or `--auth=full` include:
- `app/models/User.php` with `role`, `totp_secret`, `totp_enabled`, and `recovery_codes`.
- `app/pages/login.php`: validates credentials via `Core\Auth::attempt()`, and when `totp_enabled = 1` (read from the `users` row: the session never contains `totp_secret`), automatically transitions to `/login?step=2fa` accepting a 6-digit TOTP code or single-use recovery code through `Core\Auth::verify2fa($userRow, $code)`. Never check login codes with `Otp::verify()` alone: `verify2fa()` locks the account for 15 minutes after 5 failures (`HttpException` 429) and accepts each code once.
- `app/pages/profile.php`: lets any authenticated user enable 2FA (shows a QR code via `<x-qr>`, an "open in app" `otpauth://` link, copy buttons for the link and the Base32 secret, verifies a 6-digit code, generates recovery codes with a copy-all button) or disable 2FA after verifying a valid code.
- `app/middleware/Auth.php`: calls `Core\Auth::require('/login')`.

## 2. Roles & Permissions (`Core\Auth`)
Define permissions once (e.g. in `app/preload.php` or a bootstrap file):

```php
use Core\Auth;

Auth::definePermissions([
    'admin'      => ['*'],
    'accountant' => ['entries.*', 'reports.view'],
    'viewer'     => ['reports.view'],
]);

// Checks
Auth::role();
Auth::hasRole(['admin', 'accountant']);
Auth::can('entries.create'); // matches entries.*

// Guards (403 HTML or JSON if unauthorized)
Auth::requireRole('admin');
Auth::requirePermission('entries.delete');
```

## 3. Built-in `/admin` Panel (`Core\Admin`)

### Setup via CLI
```bash
php cli.php admin:init      # creates app/admin.php, app/middleware/Admin.php, app/pages/admin/index.php
php cli.php admin:create    # creates or promotes an admin user and verifies TOTP 2FA in the CLI
```
- Prefer interactive `php cli.php admin:create` in production so the administrator sets up and verifies TOTP 2FA before ever signing in.
- For automated/CI test environments only, `--no-2fa --yes` skips interactive TOTP setup.

### Registering Models, Links & Actions (`app/admin.php`)
```php
<?php
use Core\Admin;

Admin::register([
    'require2fa' => true, // default: redirects admin users without 2FA to /profile
    'models' => [
        Models\User::class => [
            'label' => 'Usuarios',
            'columns' => ['id', 'name', 'email', 'role', 'totp_enabled'],
        ],
    ],
    'links' => [
        ['label' => 'Dashboard', 'url' => '/dashboard'],
    ],
    'actions' => [
        'resync' => [
            'label' => 'Sincronizar catálogo',
            'handler' => fn () => ['message' => 'Catálogo actualizado'],
        ],
    ],
]);
```

### Core Methods
- `Core\Admin::guard()`: enforces `Auth::require('/login')`, `role === 'admin'`, and mandatory 2FA when `require2fa` is enabled.
- `Core\Admin::metrics()`: returns PHP version, memory usage/peak, free disk, CPU load, OPcache status, `lila_jobs` queue depth, and DB driver.
- `Core\Admin::purgeCache()`: clears compiled `<x-*>` views and data cache.
- `Core\Admin::modelRows($class, $limit)`: returns safe rows for registered models (stripping sensitive fields via `jsonSerialize()`).

## Security Pitfalls to Avoid
- Never expose `password`, `totp_secret`, or `recovery_codes` in JSON responses or `<x-datatable>` columns.
- Never decide 2FA from `Auth::user()`: `Auth::SENSITIVE` strips `totp_secret` from the session, so `Auth::user()['totp_secret']` is always empty. Query the `users` row (`SELECT totp_enabled, totp_secret FROM users WHERE id = ?`).
- Never disable CSRF on authenticated browser endpoints (only pass `['csrf' => false]` on stateless external webhooks verified by HMAC/API key).
- Remember `Core\Admin::reset()` and `Core\Auth::reset()` run per request in `App::handle()` for FrankenPHP worker mode compatibility — never store user state in custom global statics without resetting it.

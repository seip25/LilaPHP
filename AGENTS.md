# LilaPHP — Guide for AI agents and developers

LilaPHP is a minimal PHP framework (PHP 8.3+. Releases before 8.3.36 / 8.4.27 / 8.5.12 are vulnerable to PHP2Shell, CVE-2026-109618/109619, unless the distro backported the fix; `Cli\Doctor` checks both. `composer.json` only requires `>=8.3` because Composer cannot see distro backports). Most of an app is **pages** (`app/pages`), each one a single PHP file with route + logic + server actions + HTML, plus UI files under `app/ui/{layouts,components,assets}` (falling back to legacy `app/{layouts,components,assets}`). `public/js/bluebird-client.js` turns them into a SPA (partial navigation, declarative forms/buttons, toasts) without writing JavaScript.

LilaPHP can run standalone (cloning the repo) or as a Composer library (`seip25/lila-php`, `"type": "library"`, `"bin": ["bin/lila"]`). `Config::$DIR_PACKAGE` points to the framework package and `Config::$DIR_PROJECT` (resolved via `LILA_ROOT` or `vendor/seip25/lila-php` parent) points to the app.

Docs (Spanish): `docs/` (GitHub Pages). Keep them in sync when behaviour changes.

## Architecture

```
public/index.php ──► Core\App::handle() ──► Core\Dispatcher
                                               ├─ app/pages/**.php   → Core\Page::run()  (HTML pages + action())
                                               └─ app/routes/**.php  → Request::GET/POST… (JSON, webhooks)
```

- **No `exit()` anywhere.** Responses call `Core\Response::*`, which writes and throws `Core\HaltResponse`;
  `App::handle()` catches it. This keeps the core compatible with FrankenPHP worker mode (`worker.php`).
  Never add `exit`/`die` to request code. If you wrap response code in `catch (\Exception)`, rethrow `HaltResponse`.
- **Per-request state is reset** in `App::handle()` (`Request::reset()`, `Response::reset()`, `Page::reset()`,
  `Template::reset()`, `Vite::reset()`, `Desktop::reset()`, `Session::reset()`, `Auth::reset()`, `Admin::reset()`). New static state that depends on the request must get a reset too.
- **Config** values live in `Core\Config` statics (not `$_ENV`), loaded once per process. Use `config()`/`env()`.
- **Storage**: everything writable goes to `Config::storage()` (`storage/` or `DATA_DIR`): SQLite, cache,
  sessions, logs, uploads, backups. Never write inside `app/` or `_core/` at runtime.

## Routing rules (Core\Dispatcher)

1. Static match in `app/pages` → 2. static match in `app/routes` → 3. dynamic `[param]` in pages →
   4. dynamic in routes → 5. legacy REST prefix in routes (`/api/users/5` → `users.php`, `param('id')`).
- Files/folders starting with `_` are private (`_404.php`, `_error.php`). Segments starting with `_` or `.` 404.
- `[...slug].php` is a catch-all.
- `/_lila/reload` (dev only), `/_lila/ping`, and loopback-only `/_lila/desktop/{info,check-update,backup,manual,about,update}` are internal endpoints.

## Pages (Core\Page) & `<x-*>` Templates (Core\Template)

```php
page(['title' => '...', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class], 'cache' => 300]);
action('save', function (array $input) {
    $data = validate(['name' => 'required']);   // fail() on error: JSON 422 (fetch) or redirect back with old()/errors()
    return ['message' => 'Saved'];               // or redirect('/x', 'toast'), or an HTML string, or null
});
```
- GET/HEAD render; POST runs the action named by header `X-Bluebird-Action` or field `_action` (`default` if none).
  CSRF is validated before any page POST.
- `Core\Template::compileFile()` precompiles `<x-*>` tags (self-closing or slotted, static or `:dynamic="expr"`, ignoring `<script>/<style>/<pre>/<code>` and PHP blocks) into `storage/cache/views/`. Plain PHP pages without `<x-` bypass compilation. Resolves `app/ui/components/*.php` (falling back to `app/components/*.php`) first, then `Core\UI` / `Core\Vite::island`.
- Render modes in `View::sendPage()`: full document, **shell** (same layout as `X-Bluebird-Layout`: only head
  tags + `[data-bb-outlet]`), **partial** (`X-Bluebird-Partial: 1`: fragment only).
- Layouts (`app/ui/layouts/*.php`, fallback `app/layouts/*.php`) must print `$head`, `$bodyAttrs` and `$outlet`. Use `\Core\View::styles()` (`tailwind()` is an alias).
- Page cache stores HTML with placeholders; CSRF token and flash toasts are injected per request (`View::finalize`). Signed-in users get their own copy unless `userKey` says otherwise (`''` = shared). Routes do the same (`by_session`: true = per session, false = shared).

## Routes (Core\Request)

`Request::GET([options], [middlewares], fn () => array|string)`. Arrays → JSON, strings → HTML. Options:
`cache` (seconds), `by_session`, `driver`, `csrf` (false to disable). Unmatched verbs → automatic 405 + `Allow`.
CSRF applies to unsafe verbs when the request carries the session cookie or the CSRF visitor cookie and no Bearer/X-API-Key.

## UI, Bluebird client & optional React/Vite

- `Core\UI` returns HTML strings wired to `bluebird-client.js` (`UI::form`, `input`, `button`, `datatable`,
  `modal`, `drawer`, `tabs`, `carousel`, `card`, `stat`, `alert`, `badge`, `pagination`, `empty`, `icon`, `qr`). Escape text with `e()`.
- **Themes**: `UI_FRAMEWORK=tailwind|bootstrap` + `UI_THEME` + `UI_ACCENT`, resolved by `Config::resolveTheme()`. Tailwind: `lila` (default, `lila.css`: glass, square corners, relief with shadows; palettes `blue|violet|teal|rose|graphite`), `shadcn` (`black|blue|indigo|teal|pink|violet|orange`), `material` (`indigo|soft|pastel|deep-purple|teal`, floating labels). Bootstrap 5.3 (no Tailwind; CDN with SRI or local copies in `public/css|js`): `material` (bootstrap-material, default) or `bootstrap` (plain); `bootstrap.css` maps the semantic classes to `--bs-*` and `bootstrap-utilities.css` holds the few utilities the components use. Change it with `php cli.php theme [name] [accent] [--framework=]`; `<x-theme-switch />` previews themes per browser, in development only (cookie). A `.env` with `UI_ACCENT` but no `UI_THEME` (2.4) stays shadcn. Every theme defines the same semantic classes (`.btn`, `.btn-primary`, `.input`, `.select`, `.card`, `.table`, `.alert`, `.badge`, `.hero`, etc.): use them instead of raw colours so pages work in all of them. Emitted as `<body data-ui-framework data-ui-theme data-accent>`; compiled CSS carries a theme signature and is ignored when it belongs to another theme (`css:build` again).
- **Icons & QR**: `UI_ICONS=svg` (default, `Config::$UI_ICONS`, `init --icons`) prints inline SVG from `_core/assets/icons/icons.php` (offline, Material names); `material` loads the Material Icons font (local `public/fonts/material-icons.woff2` first, else Google Fonts); `none` prints the fallback. Use `icon('name', $fallback)` / `<x-icon name>` / `UI::button(..., ['icon' => 'save'])`.
- **Screens**: `<x-auth-card>`, `<x-admin-auth-card>` (`UI::authCard`), `<x-app-shell :links>` (`UI::appShell`: top bar + side menu/drawer, for layouts) and `<x-page-header>` (`UI::pageHeader`). Prefer them to hand-written login cards or sidebars.
- **Cache & queue keys** are always `project:prefix:name` (`Config::projectKey()` = app name + id of its storage folder, or `CACHE_PREFIX`), because APCu memory is shared by every PHP-FPM pool and Redis by every app. `CACHE_DRIVER=auto` = APCu, else files. The CLI and workers cannot see the APCu of PHP-FPM: use `file`/`redis` for values they write and pages read.
- **WebSockets** (`Core\Ws`, Workerman): `Ws::publish($event, $data, $room)`, `Ws::token($rooms)`, rules in `app/sockets/Handler.php`; `public.*` rooms are open, any other needs a token. `Core\Qr` is a pure PHP QR encoder (`svg()`, `terminal()`, `matrix()`); `UI::qr()` / `<x-qr :value>` render it on a white tile. `[data-copy]` copies text (clipboard API with `execCommand` fallback for http LAN).
- Client protocol headers: `X-Bluebird-Client-Router`, `X-Bluebird-Layout`, `X-Bluebird-Partial`,
  `X-Bluebird-Action`, `X-Bluebird-Prefetch`; server answers `X-Bluebird-Redirect` for SPA redirects.
- Field errors: server JSON `{errors: {field: [msg]}}` → client fills `[data-bb-error-for="field"]`
  (PHP helper `field_error()` renders the same element for no-JS forms).
- Flash toasts: `<template data-bb-flash>` rendered by the server, shown by the client.
- Optional React + Vite (`Core\Vite`, `lila react:init`): `<x-react name="App" :props="$data" />` or `react_island()` emits `window.__LILA__` and Vite HMR (`public/hot`) or manifest (`public/build/.vite/manifest.json`) tags; `resources/react/main.tsx` mounts/unmounts roots on `bluebird:page-load` and `bluebird:partial-load`.

## Security, Auth, Otp, Admin & Mail

- `Core\Security`: `verifyOrigin()` for `csrf => false` routes of the own site, `signWebhook()` / `verifyWebhook()` (Stripe, GitHub, Meta formats).
- `Core\Session`: reading (`get`, `has`, `pull`) never opens a session; only writing does. Without a session the CSRF token is `HMAC(APP_KEY, random cookie)`, so anonymous visits write no file. Do not open sessions in public pages. Expired files: PHP gc + `Session::prune()` (`optimize`, `cache:clear`).
- `Core\Auth`: session login/logout/throttle (per email+IP, per IP, and per account from every IP: `LOGIN_ACCOUNT_LIMIT`) (`login($row, 'users')` rechecks the row every 60 s; never stores `password`, `totp_secret`, `recovery_codes` or tokens in the session: `Auth::SENSITIVE`; read them from the DB) + `role()`, `hasRole()`, `definePermissions()`, `can()` (`*` and `prefix.*`), `requireRole()`, `requirePermission()`.
- `Core\Otp`: pure PHP RFC 6238 TOTP (the session never holds `totp_secret`: decide the 2FA login step from the DB row) (`generateSecret`, `code`, `verify`, `verifyOnce` for logins, `provisioningUri`) + HMAC-hashed single-use recovery codes (`generateRecoveryCodes`, `hashRecoveryCodes`, `consumeRecoveryCode`).
- `Core\Admin`: built-in `/admin` backend (`register(['models', 'links', 'actions', 'require2fa'])`, `guard()` enforcing role + optional mandatory 2FA, `metrics()` CPU/RAM/disk/OPcache/queue, `purgeCache()`, `modelRows()`). Scaffolded via `admin:init`; admin user + CLI 2FA verification via `admin:create`.
- `Core\Mail`: `send()` and `template()` with `log`, `memory`, and `smtp` (`starttls`/`ssl`/`none`) drivers.

## Database, TableQuery & Export

- `DB::fetchAll/fetch/fetchColumn/insert/update/upsert/delete/count/exists/transaction`. Always bind parameters.
  Identifiers in insert/update are validated by `Database::ident()`.
- `Database::tableExists()`, `getColumns()`, `planTable()` support non-destructive inspection.
- Models (`app/models`) extend `Core\Model` (or `Models\BaseModel` alias) and declare `getSchema()`; `migrate` creates tables and adds missing columns (never drops); `migrate --plan` previews changes; `LILA_AUTO_MIGRATE=true` runs additive sync in `App::handle()` only when `storage/cache/auto-migrate.stamp` is stale (models, seed, versions, DB file or desktop session changed). `DB::insert` stamps missing `created_at`/`updated_at` in `APP_TIMEZONE`.
- `Core\TableQuery::fromRequest()` handles whitelisted search, filters, sorting, pagination (`paginate()`) and exports (`all()`).
- `Core\Export::csv()` / `csvString()` outputs UTF-8 BOM CSV with spreadsheet formula-injection neutralization.
- SQLite is the default (WAL, busy_timeout). `DB_FILE=storage/...` resolves inside `DATA_DIR`.

## CLI (`php cli.php help` or `vendor/bin/lila help`)

init [--assets] · theme · ide · admin:init · admin:create · react:init · dev · serve · routes · make:{page,route,api,model,crud,component,middleware,job} · migrate [--plan] · seed · db:switch ·
db:backup · server:setup · deploy [--no-ssh] · deploy:init · deploy:push · deploy:rollback · deploy:setup · deploy:update · deploy:{status,stats,restart,stop,start,logs,remove} · optimize · cache:clear · key:generate · css:build · sitemap · robots ·
doctor · build:binary · desktop:init · desktop:dev · desktop:build · task:work · task:run · ws:serve · benchmark.

`<command> --help` prints the command description without running it. After `composer update`, `init --assets` refreshes `public/js/{bluebird-client,tailwind}.js` (doctor warns when outdated).
Commands live in `_core/cli/` (dispatched by `Cli\Runner`) and extend `Cli\Command` (`ask`, `confirm`, `choice`, `option`, `writeEnv`, `phpCommand`).
`Runner` re-runs itself with `frankenphp php-cli` when the system `php` lacks pdo/driver/mbstring (env `LILA_PHP_CMD`);
use `phpCommand()`/`phpExec()` (not `PHP_BINARY`) when a command spawns PHP.

## Deployment model

No Docker. Two workflows:
**PHP-FPM is the default runtime** (`pm = ondemand` pool + Linux user `lila-<service>` per app); `--runtime=frankenphp` gives a dedicated systemd service on `127.0.0.1:<port>`. An existing `deploy/config.json` or service keeps its runtime and user.
0. **`server:setup` (`Cli\ServerSetup`):** prepares a new server without publishing: PHP-FPM (PHP2Shell check), extensions, APCu, Nginx, Certbot and, from the `.env`, MySQL/PostgreSQL (creates database + user, saved in `deploy/`) and Redis. `--check` only reports. Repeatable.
1. **Remote SSH (`deploy` = init if needed + push; `deploy:init`, `deploy:push`, `deploy:rollback`; `Cli\DeployRemote`):** release tarballs from Windows/macOS/Linux via `PharData` to `/var/www/<app>/{releases,shared,current}` (older configs keep `/opt/<app>`) behind Nginx + Certbot. `--no-ssh` writes `deploy/package/` with `install.sh`. Refuses folders, pools or services of other apps. Projects with Workerman get `<service>-ws.service` and Nginx `/ws`. Activation: PHP2Shell check → `db:backup` → `migrate` → `optimize` → atomic switch → health check (`/_lila/ping` and `/` not 5xx) → **automatic return** to the previous release on failure (the database is never reverted). Releases carry `.lila-pending` until proven healthy; rollback ignores those. `shared/.env` is never overwritten once a release is live.
2. **Local VPS (`deploy:setup`, `deploy:update`; `Cli\Deploy`):** runs directly on the Linux server as root. The code stays with its owner; only `storage/` and `.env` belong to the app user.
- Bash, pools, sites and units shared by both live in `Cli\ServerScripts` (nowdoc blocks + quoted variables; no PHP interpolation inside bash); `Cli\ServerApp` finds the app's pool and pings it through Nginx. `maxChildren()` = half of the RAM not reserved by other pools; Nginx buffers responses, so live output must use `Response::stream()` (`X-Accel-Buffering: no`). `NGINX` turns on HTTP/2 in the sites managed by Certbot, keeps an existing HTTPS site, restores the old config if `nginx -t` fails and works without IPv6.
- `deploy:stats --on` (`Cli\DeployStats`, script and units in `ServerScripts::STATS*`) logs CPU/RAM/disk of the whole server once a minute from a systemd timer (plain sh + awk that must work in mawk and gawk; no PHP, nothing resident) to `/var/log/lilaphp-stats`; `Core\ServerStats::summary()` reads it for the CLI and `/admin`. Never measure during a request.
- `deploy:{status,restart,stop,start,logs,remove}` work locally on the server, or over SSH from the dev machine when `deploy/config.json` exists (remote workflow); PHP-FPM apps are managed as pools (`restart` = graceful reload).

## Desktop mode

`APP_MODE=desktop` + `DESKTOP_TOKEN` + `DATA_DIR`: uses isolated `desktop/.secrets` (never `.env`), `desktop/routes.php` (`include`/`exclude` with `*`), `desktop/pages/` & `desktop/routes/` (overrides), `page(['desktop' => false|'only'])`, `desktop/database/` in dev, `desktop/seed.php` (`autoSeedOnce()`), `desktop/manual.md` & `about.md`, and `desktop_include()` helper. `Security::guardDesktop()` requires the token cookie and a loopback Host; `Core\Desktop::boot()` handles loopback `autoAuth()`, `backupBeforeMigration()`, `checkUpdate()`, `verifyFileHash()`, `preferences()`, and native `pickFolder()`/`pickFile()`.
- **Live updates:** `desktop:build` writes `<slug>-<version>.zip` + `latest.json`; `Desktop::downloadUpdate()` (HTTPS + SHA-256) stages `DATA_DIR/updates/pending.json` and the launcher applies it on window close (silent `.exe`, or a detached `apply-update.php` that swaps `app/`). Hide excluded routes in menus with `route_enabled()`.
- **Native window (Windows, `Cli\DesktopWindows`, `_core/assets/desktop/Host.cs`):** `desktop:dev|build` compile `<Name>.exe` with the csc.exe of Windows (C# 5 only) + WebView2 SDK (nuget.org after asking, Microsoft signature checked; `--webview2=` local copy; `--edge` skips it). It runs `launcher.php --host`, which prints `LILA_HOST {json}` and stops PHP when stdin closes. Menu from `Desktop::menu()` + `menu` in `desktop.json`; its calls carry `X-Desktop-Token` (`Desktop::trustedCall()`).
- **Microsoft Store:** `desktop:build --store` packs a `.msix` with makeappx (identity in `desktop.json` `store`, version ≥ 1, bundled PHP); inside it `Desktop::fromStore()` is true and own updates are off.
- **Secrets:** only framework variables of the web `.env` reach `desktop/.secrets`, plus the names in `env` of `desktop.json`; `desktop:build` aborts when a secret value of `.env` appears inside the packaged files.
- **Lightweight default (`desktop:init --mode=app`, `desktop:dev`, `desktop:build`):** keeps `desktop/` separate from `app/`, launches `php -S` on a free loopback port + the native window (Edge/Chrome `--app` as fallback) with persistent AppData (`%APPDATA%\<slug>`), excludes `public/hot` automatically so React + Vite bundles load `public/build/` offline, and generates `start.vbs` + Inno Setup `installer.iss` (no Rust/Go needed).
- **Tauri (`desktop:init --mode=tauri`):** optional Tauri v2 + PHP sidecar bundle.

## Conventions

- Every public/protected method of `_core/` has PHPDoc: summary, `@param`, `@return`, a fenced `@example` and a `@link https://seip25.github.io/LilaPHP/<page>.html#<anchor>` whose anchor exists in `docs/`.
- New `<x-*>` props go in `_core/assets/ide/components.json` (source of the VS Code autocomplete written by `Cli\Ide`) and in the table of `docs/components.html#referencia`.
- `declare(strict_types=1);` in core files, PSR-4 namespaces: `Core\`, `Cli\`, `Models\`, `Services\`, `Middleware\`.
- User-facing messages default to Spanish; use `Config::$APP_LANG` (`es`/`en`/`pt-br`) when adding text.
- Keep it KISS: no new runtime dependencies in `_core/`.
- After changes: `php -l` on edited files, run `php cli.php dev` and exercise pages, actions and `/api/*`.

## AI Skills (`.agents/skills/`)

Detailed, task-focused skills live under `.agents/skills/` (loaded on demand by Antigravity, Claude Code, Codex, Cursor, and Gemini CLI; copied into new Composer projects by `lila init`):
- `lilaphp-app`: pages, server actions, `<x-*>`, `app/ui/`, REST APIs/webhooks, models, `TableQuery`, CSV export, and React + Vite islands.
- `lilaphp-auth-admin`: login/profile 2FA (`Core\Otp`), RBAC (`Auth::can`), and the `/admin` panel (`admin:init`, `admin:create`, `Core\Admin`).
- `lilaphp-desktop`: Desktop v2 (`desktop/.secrets`, `desktop/routes.php`, `desktop/pages/`, `desktop_include()`, `desktop/seed.php`, `manual.md`/`about.md`, offline Vite builds).
- `lilaphp-deploy`: Remote SSH (`deploy`, `deploy:init`/`push`/`rollback`) and local VPS (`deploy:setup`/`update`) with PHP-FPM (default) or FrankenPHP.

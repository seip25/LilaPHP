# LilaPHP — Guide for AI agents and developers

LilaPHP is a minimal PHP framework (PHP 8.3+. Releases before 8.3.36 / 8.4.27 / 8.5.12 are vulnerable to PHP2Shell, CVE-2026-109618/109619, unless the distro backported the fix; `Cli\Doctor` checks both. composer.json only requires >=8.3 because Composer cannot see distro backports). Most of an app is **pages** (`app/pages`), each one a single
PHP file with route + logic + server actions + HTML. `public/js/bluebird-client.js` turns them into a SPA
(partial navigation, declarative forms/buttons, toasts) without writing JavaScript.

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
  `Session::reset()`, `Auth::reset()`). New static state that depends on the request must get a reset too.
- **Config** values live in `Core\Config` statics (not `$_ENV`), loaded once per process. Use `config()`/`env()`.
- **Storage**: everything writable goes to `Config::storage()` (`storage/` or `DATA_DIR`): SQLite, cache,
  sessions, logs, uploads. Never write inside `app/` or `_core/` at runtime.

## Routing rules (Core\Dispatcher)

1. Static match in `app/pages` → 2. static match in `app/routes` → 3. dynamic `[param]` in pages →
   4. dynamic in routes → 5. legacy REST prefix in routes (`/api/users/5` → `users.php`, `param('id')`).
- Files/folders starting with `_` are private (`_404.php`, `_error.php`). Segments starting with `_` or `.` 404.
- `[...slug].php` is a catch-all.
- `/_lila/reload` (dev only) and `/_lila/ping` are internal endpoints.

## Pages (Core\Page)

```php
page(['title' => '...', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class], 'cache' => 300]);
action('save', function (array $input) {
    $data = validate(['name' => 'required']);   // fail() on error: JSON 422 (fetch) or redirect back with old()/errors()
    return ['message' => 'Saved'];               // or redirect('/x', 'toast'), or an HTML string, or null
});
```
- GET/HEAD render; POST runs the action named by header `X-Bluebird-Action` or field `_action` (`default` if none).
  CSRF is validated before any page POST.
- Render modes in `View::sendPage()`: full document, **shell** (same layout as `X-Bluebird-Layout`: only head
  tags + `[data-bb-outlet]`), **partial** (`X-Bluebird-Partial: 1`: fragment only).
- Layouts (`app/layouts/*.php`) must print `$head`, `$bodyAttrs` and `$outlet`. Use `\Core\View::tailwind()`.
- Page cache stores HTML with placeholders; CSRF token and flash toasts are injected per request (`View::finalize`).

## Routes (Core\Request)

`Request::GET([options], [middlewares], fn () => array|string)`. Arrays → JSON, strings → HTML. Options:
`cache` (seconds), `by_session`, `driver`, `csrf` (false to disable). Unmatched verbs → automatic 405 + `Allow`.
CSRF applies to unsafe verbs when the request carries the session cookie and no Bearer/X-API-Key.

## UI and client

- `Core\UI` returns HTML strings wired to bluebird-client.js (`UI::form`, `input`, `button`, `datatable`,
  `modal`, `drawer`, `tabs`, `carousel`, `card`, `stat`, `alert`, `badge`, `pagination`, `empty`). Escape text with `e()`.
- Client protocol headers: `X-Bluebird-Client-Router`, `X-Bluebird-Layout`, `X-Bluebird-Partial`,
  `X-Bluebird-Action`, `X-Bluebird-Prefetch`; server answers `X-Bluebird-Redirect` for SPA redirects.
- Field errors: server JSON `{errors: {field: [msg]}}` → client fills `[data-bb-error-for="field"]`
  (PHP helper `field_error()` renders the same element for no-JS forms).
- Flash toasts: `<template data-bb-flash>` rendered by the server, shown by the client.
- React islands were removed. Small client-only widgets use `Bluebird.mount()` + `html\`\`` hooks.

## Database

- `DB::fetchAll/fetch/fetchColumn/insert/update/upsert/delete/count/exists/transaction`. Always bind parameters.
  Identifiers in insert/update are validated by `Database::ident()`.
- Models (`app/models`) extend `Models\BaseModel` and declare `getSchema()`; `php cli.php migrate` creates
  tables and adds missing columns (never drops). `save()` only persists schema columns.
- SQLite is the default (WAL, busy_timeout). `DB_FILE=storage/...` resolves inside `DATA_DIR`.

## CLI (`php cli.php help`)

dev · serve · routes · make:{page,route,api,model,crud,component,middleware,job} · migrate · seed · db:switch ·
db:backup · deploy:setup · deploy:update · deploy:{status,restart,stop,start,logs,remove} · optimize · cache:clear · key:generate · css:build · sitemap · robots ·
doctor · build:binary · desktop:init · desktop:build · task:work · task:run · ws:serve · benchmark.

Commands live in `_core/cli/` and extend `Cli\Command` (`ask`, `confirm`, `choice`, `option`, `writeEnv`, `phpCommand`).
`cli.php` re-runs itself with `frankenphp php-cli` when the system `php` lacks pdo/driver/mbstring (env `LILA_PHP_CMD`);
use `phpCommand()`/`phpExec()` (not `PHP_BINARY`) when a command spawns PHP.

## Deployment model

No Docker. Each app = one systemd service on `127.0.0.1:<port>` (FrankenPHP with its own Caddyfile, admin off,
or `php -S` with `PHP_CLI_SERVER_WORKERS`) behind Nginx, which serves `public/` static files directly.
`deploy:setup` generates everything under `deploy/` and applies it when run as root.

## Desktop mode

`APP_MODE=desktop` + `DESKTOP_TOKEN` + `DATA_DIR`: `Security::guardDesktop()` requires the token cookie and a
loopback Host. The Tauri shell (`desktop:init`) runs a static PHP sidecar on a random port.

## Conventions

- `declare(strict_types=1);` in core files, PSR-4 namespaces: `Core\`, `Cli\`, `Models\`, `Services\`, `Middleware\`.
- User-facing messages default to Spanish; use `Config::$APP_LANG` (`es`/`en`/`pt-br`) when adding text.
- Keep it KISS: no new runtime dependencies in `_core/`.
- After changes: `php -l` on edited files, run `php cli.php dev` and exercise pages, actions and `/api/*`.

---
name: lilaphp-app
description: >-
  Build pages, server actions, <x-*> UI components, REST API routes, webhooks,
  SQLite/MySQL models, TableQuery/CSV exports, and optional React + Vite islands
  in LilaPHP v2.3+. Use when creating or editing features under app/pages,
  app/routes, app/ui, app/models, or resources/react.
---

# LilaPHP App Development (`app/pages`, `app/routes`, `app/ui`, `app/models`)

Follow these exact conventions when building features in a LilaPHP v2.3+ project.

## Core Invariants
- **Never call `exit()` or `die()`** in request code. Use `redirect()`, `abort()`, `fail()`, or `Core\Response::*` (which throw `Core\HaltResponse`). If wrapping in `catch (\Exception)`, rethrow `HaltResponse`.
- **No external runtime dependencies in `_core/`** and no unnecessary JavaScript: `public/js/bluebird-client.js` provides SPA navigation, forms, actions, modals, drawers, tabs, carousels, and Top Layer toasts declaratively.
- **Directory layout (Option C, legacy fallback supported)**:
  - `app/pages/**.php` — HTML pages (1 file = route + logic + `action()` + HTML)
  - `app/routes/api/v1/**.php`, `app/routes/webhooks/**.php` — JSON/non-HTML endpoints
  - `app/ui/layouts/*.php` — layouts (`app.php`, `admin.php`; falls back to `app/layouts/`)
  - `app/ui/components/*.php` — custom `<x-*>` components (falls back to `app/components/`)
  - `app/ui/assets/app.css` — Tailwind CSS v4 entry (falls back to `app/assets/app.css`)
  - `app/models/*.php` — models extending `Core\Model` with `getSchema()`

## Pages & Server Actions (`app/pages/**.php`)

```php
<?php
use Models\Cliente;

page([
    'title' => 'Clientes',
    'layout' => 'admin',
    'middleware' => [Middleware\Auth::class],
    // Optional: 'cache' => 300, 'userKey' => (string) (\Core\Auth::id() ?? 'guest'),
    // Optional: 'desktop' => false | 'only',
]);

action('crear', function () {
    $data = validate([
        'nombre' => 'required|min_length:2|max_length:120',
        'email' => 'required|email|unique:clientes,email',
    ]);
    DB::insert('clientes', $data);
    redirect('/clientes', 'Cliente creado'); // SPA redirect + flash toast
});

action('eliminar', function (array $input) {
    $id = (int) ($input['id'] ?? 0);
    if (!Cliente::find($id)) fail('No existe', [], 404);
    DB::delete('clientes', 'id = ?', [$id]);
    return ['message' => 'Cliente eliminado']; // JSON -> toast
});

$clientes = DB::fetchAll('SELECT id, nombre, email FROM clientes ORDER BY id DESC');
?>
<x-form action="crear" reset loading="Guardando...">
    <x-input name="nombre" label="Nombre" required />
    <x-input name="email" label="Email" type="email" required />
    <x-button type="submit">Guardar</x-button>
</x-form>

<x-datatable
    :rows="$clientes"
    :columns="['id' => '#', 'nombre' => 'Nombre', 'email' => 'Email']"
    :edit="['href' => '/clientes/{id}']"
    :delete="['action' => 'eliminar', 'confirm' => '¿Eliminar #{id}?']"
/>
```

### `<x-*>` Rules
- **Themes**: `UI_FRAMEWORK=tailwind|bootstrap` + `UI_THEME` + `UI_ACCENT`, resolved by `Config::resolveTheme()`. Tailwind: `lila` (default, `lila.css`: glass, square corners, relief with shadows; palettes `blue|violet|teal|rose|graphite`), `shadcn` (`black|blue|indigo|teal|pink|violet|orange`), `material` (`indigo|soft|pastel|deep-purple|teal`, floating labels). Bootstrap 5.3 (no Tailwind; CDN with SRI or local copies in `public/css|js`): `material` (bootstrap-material, default) or `bootstrap` (plain); `bootstrap.css` maps the semantic classes to `--bs-*` and `bootstrap-utilities.css` holds the few utilities the components use. Change it with `php cli.php theme [name] [accent] [--framework=]`; `<x-theme-switch />` previews themes per browser, in development only (cookie). A `.env` with `UI_ACCENT` but no `UI_THEME` (2.4) stays shadcn. Every theme defines the same semantic classes (`.btn`, `.btn-primary`, `.input`, `.select`, `.card`, `.table`, `.alert`, `.badge`, `.hero`, etc.): use them instead of raw colours so pages work in all of them. Emitted as `<body data-ui-framework data-ui-theme data-accent>`; compiled CSS carries a theme signature and is ignored when it belongs to another theme (`css:build` again).
- Static string props: `title="Clientes"`. Dynamic PHP expressions: `:rows="$clientes"` (use single quotes inside double quotes, or assign a variable first).
- Boolean attributes: `required`, `reset`, `external`.
- Custom components live in `app/ui/components/foo.php` (`<x-foo />`) or nested `app/ui/components/ui/header.php` (`<x-ui.header />`). They override built-in `Core\UI` tags of the same name.
- Always escape raw output with `<?= e($var) ?>`. Built-in `Core\UI` components escape their own text props.
- Available built-ins: `x-form`, `x-input`, `x-textarea`, `x-select`, `x-checkbox`, `x-button`, `x-datatable`, `x-modal`, `x-drawer`, `x-tabs`, `x-carousel`, `x-card`, `x-stat`, `x-alert`, `x-badge`, `x-pagination`, `x-empty`, `x-icon`, `x-qr`, `x-react`, `x-auth-card`, `x-admin-auth-card`, `x-app-shell` (panel layout: top bar + side menu), `x-page-header`.
- Icons: `icon('settings', $fallback)` / `<x-icon name="settings" />` print an SVG included in the framework (`UI_ICONS=svg`, default, works offline; `material` loads the Material Icons font), and `<x-button icon="save">` prepends one (a value with `<` is used as raw HTML). With icons off they print `$fallback` (or nothing), so templates work either way.
- QR codes: `<x-qr :value="$text" :size="184" />` / `UI::qr()` (pure PHP `Core\Qr`, no extension or CDN). Copy buttons: any element with `data-copy="literal text"` or `data-copy="#selector"`.

## Routes, APIs & Webhooks (`app/routes/**.php`)

```php
<?php
declare(strict_types=1);

use Core\Request;
use Core\Response;

Request::GET([Middleware\Auth::class], function () {
    return ['data' => DB::fetchAll('SELECT id, nombre FROM clientes ORDER BY id DESC LIMIT 50')];
});

Request::POST([Middleware\Auth::class], function () {
    $data = validate(['nombre' => 'required|max_length:120']);
    $id = DB::insert('clientes', $data);
    Response::json(['status' => 'success', 'id' => $id], 201);
});

// External webhook without browser session CSRF:
// Request::POST(['csrf' => false], function () { ... });
```

- Returning an `array` sends JSON; returning a `string` sends HTML. Unmatched HTTP verbs automatically return `405` + `Allow`.
- Run `php cli.php routes` to inspect all mapped URLs and catch collisions between `app/pages` and `app/routes`.

## Models, Migrations, `TableQuery` & CSV Export
- Define `public static function getSchema(): array` on each model extending `Core\Model`.
- Preview schema changes non-destructively with `php cli.php migrate --plan`, then apply with `php cli.php migrate` (creates tables and adds columns; never drops data).
- For searchable/sortable/paginated listings, use `Core\TableQuery::fromRequest('tabla', ['search' => [...], 'sort' => [...], 'filters' => [...]])->paginate(20)` paired with `<x-pagination :meta="$res['meta']" />`.
- For CSV downloads safe against Excel formula injection, use `Core\Export::csv('archivo.csv', $rows, $columns)`.

## Optional React + Vite Islands (`<x-react>`)
- Only introduce React when a view genuinely needs rich client-side state (e.g. accounting grids, complex editors). Run `php cli.php react:init`, then `npm install`, `npm run dev` (HMR), or `npm run build` (`public/build/.vite/manifest.json`).
- Mount in any PHP page via `<x-react name="App" :props="['title' => 'Panel']" />`.
- Register additional components in `resources/react/main.tsx`; it automatically mounts/unmounts roots on `DOMContentLoaded`, `bluebird:page-load`, and `bluebird:partial-load`.
- Read runtime context from `window.__LILA__` (`appName`, `lang`, `isDesktop`, `desktopVersion`, `csrf`, `user`) and send `X-CSRF-Token: window.__LILA__?.csrf` on mutating `fetch()` calls.

## Verification Checklist
1. `php -l` on every modified PHP file.
2. `php cli.php routes` (verify zero unexpected collisions).
3. `php cli.php migrate --plan` / `php cli.php migrate` if models changed.
4. `php cli.php test` and exercise pages/actions/APIs with `php cli.php dev`.

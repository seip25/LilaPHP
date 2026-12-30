<p align="center"><img src="public/images/lila.png" width="96" alt="LilaPHP"></p>

<h1 align="center">LilaPHP</h1>

<p align="center">
  Apps web y de escritorio en PHP que se sienten como una SPA — sin Docker ni infraestructura pesada.<br>
  <a href="https://seip25.github.io/LilaPHP/"><strong>Documentación</strong></a> ·
  <a href="https://seip25.github.io/LilaPHP/tutorial.html">Tutorial</a> ·
  <a href="https://seip25.github.io/LilaPHP/deploy.html">Deploy</a>
</p>

---

LilaPHP es un framework chico y directo para paneles administrativos, landings, sistemas contables/gestorías y apps offline de escritorio: **una página es un archivo PHP** (ruta + lógica + acciones + HTML con `<x-*>`), y `bluebird-client.js` se encarga de la navegación sin recarga, formularios, toasts, tablas y modales. Si necesitás interactividad compleja en `/dashboard`, podés sumar islas **React + Vite** opcionales.

> **EN:** Minimal PHP framework: file-based pages with server actions, `<x-*>` components + optional React/Vite islands, SPA navigation without writing JavaScript, SQLite by default, TOTP 2FA, roles/permissions, SMTP mail, TableQuery, CSV export, one-command VPS deploy over SSH (PHP-FPM or FrankenPHP), and lightweight desktop apps. Docs are in Spanish; code and APIs are in English.

```php
<?php // app/pages/clientes/index.php  →  /clientes
page(['title' => 'Clientes', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class]]);

action('crear', function () {
    $data = validate(['nombre' => 'required|min_length:2', 'email' => 'required|email']);
    DB::insert('clientes', $data);
    redirect('/clientes', 'Cliente creado');
});

$clientes = DB::fetchAll('SELECT id, nombre, email FROM clientes ORDER BY id DESC');
?>
<h1>Clientes</h1>
<x-form action="crear" reset>
    <x-input name="nombre" label="Nombre" required />
    <x-input name="email" label="Email" type="email" />
    <x-button type="submit">Guardar</x-button>
</x-form>
<x-datatable :rows="$clientes" :columns="['id' => '#', 'nombre' => 'Nombre', 'email' => 'Email']" />
```
*(También podés usar `<?= UI::form(...) ?>` directamente si preferís PHP plano).*

## Inicio rápido

Requisitos: **PHP 8.3+ con el parche de PHP2Shell** (8.3.36+, 8.4.27+, 8.5.12+ o el paquete actualizado de tu distro) y `pdo_sqlite`, `mbstring`, `openssl`.

> ⚠️ **PHP2Shell (CVE-2026-109618 / CVE-2026-109619):** las versiones anteriores a 8.3.36, 8.4.27 y 8.5.12 son vulnerables. Aplica también al PHP que trae FrankenPHP y al PHP portable de la app de escritorio. Ubuntu/Debian aplican el parche sin cambiar la versión (ej. `8.5.4-0ubuntu1.5`): `php cli.php doctor` y `deploy:setup` lo detectan leyendo el changelog del paquete (o con `PHP_SECURITY_PATCHED=true` en `.env` si lo verificaste a mano).

**Con Composer (recomendado — mantiene el core en `vendor/`):**

```bash
mkdir mi-app && cd mi-app
composer require seip25/lila-php
vendor/bin/lila init   # elegí auth (none/login/full) y React opcional
php cli.php dev
```

**O clonando el repo completo:**

```bash
git clone https://github.com/seip25/LilaPHP.git mi-app
cd mi-app
php cli.php dev
```

La primera vez `dev` crea `.env`, `APP_KEY`, la base SQLite y las tablas. Abrí http://localhost:8000.

## Qué trae

| | |
|---|---|
| **Páginas y UI** | `app/pages/**.php` (`[id]`, `[...slug]`), `page()`/`action()` + `app/ui/{layouts,components,assets}` (compatible con `app/{layouts,components,assets}`) |
| **Rutas y APIs** | `app/routes/**.php` mapeado 1:1 (`routes/api/v1/products.php` → `/api/v1/products`, `routes/webhooks/`), 405 automático |
| **SPA sin JS + React** | `bluebird-client.js` (prefetch, toasts Top Layer, drawer auto) + soporte opcional **React + Vite** (`<x-react>`, `react:init`) |
| **Componentes `<x-*>` y temas** | `<x-form>`, `<x-input>`, `<x-select>`, `<x-button>`, `<x-card>`, `<x-modal>`, `<x-datatable>`... con autocompletado en VS Code (`php cli.php ide`). Temas para **Tailwind** (`lila` por defecto, `shadcn`, `material`) o **Bootstrap 5.3** (`material`, `bootstrap`), con las mismas clases (`.btn`, `.card`, `.input`): `php cli.php theme` |
| **Base de datos y CSV** | SQLite (WAL), MySQL/PgSQL, `migrate --plan`, `LILA_AUTO_MIGRATE`, `TableQuery` y `Export::csv` seguro |
| **Seguridad, 2FA y Admin** | CSRF, throttle, **2FA TOTP en `/profile` (con QR) y `/login`**, panel `/admin` (`admin:init`, `admin:create`, métricas y caché), **SMTP (`Core\Mail`)**, JWT |
| **Deploy VPS** | `php cli.php deploy` desde Windows/Mac/Linux: **PHP-FPM** en `/var/www/<app>` con un usuario por app, Nginx, HTTPS, backup previo y vuelta atrás automática si la release falla. `server:setup` prepara el servidor (extensiones, MySQL, PostgreSQL, Redis); `--no-ssh` arma un paquete para subir a mano |
| **Tiempo real y caché** | WebSockets en PHP con salas y permisos (`Ws::publish`, Workerman), caché APCu por defecto y colas en la base o Redis, con claves separadas por proyecto |
| **Escritorio v2** | `desktop:init` + `desktop:dev` + `desktop:build`: `.exe` con menú nativo de Windows, actualizaciones, paquete para la **Microsoft Store** (`--store`), `desktop/.secrets` (nunca `.env`), `routes.php`, `manual.md` y `about.md` |
| **Soporte IA nativo** | `AGENTS.md` + 4 skills en `.agents/skills/` (`lilaphp-app`, `lilaphp-auth-admin`, `lilaphp-desktop`, `lilaphp-deploy`), copiados automáticamente por `lila init` |
| **Binario** | `php cli.php build:binary`: runtime + app en un archivo (FrankenPHP embed) |

## Estructura (proyecto creado con `lila init`)

```
app/
  pages/            páginas (index.php, login.php, profile.php, dashboard/, admin/...)
  routes/           APIs y webhooks (api/v1/, webhooks/, logout.php...)
  ui/               layouts/, components/ (<x-*> propios), assets/app.css (fallback a app/{layouts,components,assets})
  models/           modelos con getSchema() (User.php...)
  middleware/       Auth.php...
public/             document root (index.php, js/, build/)
storage/            base SQLite, caché, sesiones, logs
desktop/            (opcional) .secrets, desktop.json, routes.php, pages/, database/, manual.md, about.md
cli.php             php cli.php help (o vendor/bin/lila)
```

## Comandos

```bash
vendor/bin/lila init                              # scaffold minimalista (--auth=none|login|full --framework=tailwind|bootstrap --theme=lila|shadcn --accent=<paleta> --react [--no-ai])
php cli.php theme                                 # cambia el tema (o directo: theme shadcn · theme lila violet)
php cli.php ide                                   # autocompletado de <x-*> en VS Code
php cli.php admin:init                            # agrega panel /admin (métricas, purge caché, modelos)
php cli.php admin:create                          # crea usuario admin y verifica 2FA TOTP en consola
php cli.php dev                                   # desarrollo con hot reload
php cli.php react:init                            # agrega React + Vite opcional (<x-react>)
php cli.php make:crud Producto --fields=nombre:string,precio:decimal,activo:bool
php cli.php migrate --plan                        # previsualiza cambios sin tocar la BD
php cli.php migrate                               # sincroniza tablas desde los modelos
php cli.php server:setup --check                  # qué tiene y qué le falta a tu servidor (sin --check lo instala)
php cli.php deploy                                # publica en tu VPS por SSH (--no-ssh: paquete para subir a mano)
php cli.php deploy:rollback                       # vuelve a la release anterior
php cli.php desktop:init                          # configura desktop/ (--auto-login --start=/dashboard)
php cli.php desktop:dev                           # abre app desktop sin Rust/Go · desktop:build [--store]
php cli.php doctor                                # diagnóstico
```

## Servidores soportados

**PHP-FPM + Nginx** (por defecto en producción, `pm = ondemand`: ~0 MB en reposo) y `php -S` (desarrollo y escritorio). También funciona con Apache y, de forma opcional, con FrankenPHP (`--runtime=frankenphp`). El document root es siempre `public/`.

## Licencia

MIT

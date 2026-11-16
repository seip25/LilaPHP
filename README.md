<p align="center"><img src="public/images/lila.png" width="96" alt="LilaPHP"></p>

<h1 align="center">LilaPHP</h1>

<p align="center">
  Apps web en PHP que se sienten como una SPA — sin build, sin Docker, sin Node en producción.<br>
  <a href="https://seip25.github.io/LilaPHP/"><strong>Documentación</strong></a> ·
  <a href="https://seip25.github.io/LilaPHP/tutorial.html">Tutorial</a> ·
  <a href="https://seip25.github.io/LilaPHP/deploy.html">Deploy</a>
</p>

---

LilaPHP es un framework chico y directo para paneles administrativos, landings, logins y formularios: **una página es un archivo PHP** (ruta + lógica + acciones + HTML), y `bluebird-client.js` se encarga de la navegación sin recarga, formularios, toasts, tablas y modales. Escribís el 90% en PHP.

> **EN:** Minimal PHP framework: file-based pages with server actions, SPA navigation without writing JavaScript, SQLite by default, one-command Linux deploy (systemd + Nginx + HTTPS), FrankenPHP single binary and Tauri desktop apps. Docs are in Spanish; code and APIs are in English.

```php
<?php // app/pages/clientes/index.php  →  /clientes
use Core\UI;

page(['title' => 'Clientes', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class]]);

action('crear', function () {
    $data = validate(['nombre' => 'required|min_length:2', 'email' => 'required|email']);
    DB::insert('clientes', $data);
    redirect('/clientes', 'Cliente creado');
});

$clientes = DB::fetchAll('SELECT id, nombre, email FROM clientes ORDER BY id DESC');
?>
<h1>Clientes</h1>
<?= UI::form(['action' => 'crear', 'reset' => true], function () { ?>
    <?= UI::input('nombre', 'Nombre', ['required' => true]) ?>
    <?= UI::input('email', 'Email', ['type' => 'email']) ?>
    <?= UI::button('Guardar', ['type' => 'submit']) ?>
<?php }) ?>
<?= UI::datatable($clientes, ['id' => '#', 'nombre' => 'Nombre', 'email' => 'Email']) ?>
```

## Inicio rápido

Requisitos: **PHP 8.3+ con el parche de PHP2Shell** (8.3.36+, 8.4.27+, 8.5.12+ o el paquete actualizado de tu distro) y `pdo_sqlite`, `mbstring`, `openssl`.

> ⚠️ **PHP2Shell (CVE-2026-109618 / CVE-2026-109619):** las versiones anteriores a 8.3.36, 8.4.27 y 8.5.12 son vulnerables. Aplica también al PHP que trae FrankenPHP y al PHP estático de la app de escritorio. Ubuntu/Debian aplican el parche sin cambiar la versión (ej. `8.5.4-0ubuntu1.5`): `php cli.php doctor` y `deploy:setup` lo detectan leyendo el changelog del paquete (o con `PHP_SECURITY_PATCHED=true` en `.env` si lo verificaste a mano).

```bash
composer create-project seip25/lila-php
#O
git clone https://github.com/seip25/LilaPHP.git mi-app
cd mi-app
php cli.php dev
```

La primera vez crea `.env`, `APP_KEY`, la base SQLite y las tablas. Abrí http://localhost:8000 — el esqueleto trae landing, registro, login y un panel con un CRUD de ejemplo.

## Qué trae

| | |
|---|---|
| **Páginas** | `app/pages/**.php` → URLs, `[id]` y `[...slug]`, `page()` para SEO/layout/caché, `action()` para formularios |
| **Rutas y APIs** | `app/routes/**.php` mapeado 1:1 (`routes/v2/api/products.php` → `/v2/api/products`), 405 automático |
| **SPA sin JS** | Solo cambia el contenido; title, meta, canonical y JSON-LD se sincronizan; prefetch al hover; hot reload |
| **Formularios** | Validación en servidor, errores por campo, toasts, redirect; funcionan también sin JavaScript |
| **Componentes PHP** | `UI::datatable`, `carousel`, `modal`, `drawer`, `tabs`, `form`, `input`, `card`, `stat`... |
| **Base de datos** | SQLite (WAL) por defecto, MySQL/PostgreSQL; modelos con esquema y `migrate` que agrega columnas |
| **Seguridad** | CSRF automático, sesiones aisladas por app, rate limit, auth con throttle, AES-256-GCM, JWT |
| **Deploy** | `sudo php cli.php deploy:setup`: systemd + Nginx + Certbot; cada app es un servicio independiente |
| **Escritorio** | `php cli.php desktop:init`: Tauri + PHP estático + SQLite local, mismo código |
| **Binario** | `php cli.php build:binary`: FrankenPHP embed (runtime + app en un archivo) |

## Estructura

```
app/
  pages/        páginas (la mayoría de la app)        layouts/     app.php, admin.php
  routes/       APIs, webhooks, endpoints              components/  componentes PHP
  models/       modelos + esquema                      middleware/  Auth, Admin
  jobs/         tareas en segundo plano                assets/      app.css (Tailwind)
public/         document root (index.php, js, css)
storage/        base SQLite, caché, sesiones, logs
_core/          framework
cli.php         php cli.php help
```

## Comandos

```bash
php cli.php dev                                   # desarrollo con hot reload
php cli.php make:page contacto                    # nueva página
php cli.php make:crud Producto --fields=nombre:string,precio:decimal,activo:bool
php cli.php migrate                               # tablas desde los modelos
php cli.php css:build                             # Tailwind de producción (sin Node)
sudo php cli.php deploy:setup                     # online en tu VPS
sudo php cli.php deploy:update                    # actualizar (solo esta app)
php cli.php deploy:status                         # estado · deploy:restart · deploy:logs · deploy:remove
php cli.php desktop:init                          # app de escritorio
php cli.php doctor                                # diagnóstico
```

## Servidores soportados

`php -S` (desarrollo y apps chicas), **FrankenPHP** (recomendado; worker mode opcional), php-fpm y Apache. El document root es siempre `public/`.

## Licencia

MIT

<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila init [--auth=none|login|full] [--react] [--name=...] [--force] [--yes]`
 *
 * Scaffolds a minimal LilaPHP project with only the requested pieces.
 */
class Init extends Command
{
    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $root = Config::$DIR_PROJECT;
        $pkg = Config::$DIR_PACKAGE ?: dirname(__DIR__, 2);

        $this->banner($this->t('Inicializar proyecto LilaPHP', 'Initialize LilaPHP project'));

        $defaultName = trim((string) ($this->option($args, 'name') ?: basename($root))) ?: 'LilaApp';
        $appName = $this->ask($this->t('Nombre de la aplicación', 'Application name'), $defaultName);
        $slug = $this->slug($appName);

        $authOpt = $this->option($args, 'auth');
        if (is_string($authOpt) && in_array($authOpt, ['none', 'login', 'full'], true)) {
            $auth = $authOpt;
        } else {
            $auth = $this->choice($this->t('Autenticación inicial', 'Starter authentication'), [
                'none' => $this->t('Ninguna (proyecto en blanco)', 'None (blank project)'),
                'login' => $this->t('Solo login + /dashboard', 'Login only + /dashboard'),
                'full' => $this->t('Completa (login + registro + recuperar clave + /dashboard)', 'Full (login + register + forgot password + /dashboard)'),
            ], 'none');
        }

        $withReact = $this->hasFlag($args, 'react')
            ? true
            : $this->confirm($this->t('¿Agregar soporte opcional de React + Vite?', 'Add optional React + Vite support?'), false);

        // Ensure runtime storage skeleton exists
        foreach (['cache', 'database', 'logs', 'sessions', 'uploads'] as $dir) {
            $keep = "{$root}/storage/{$dir}/.gitkeep";
            if (!is_file($keep)) {
                @mkdir(dirname($keep), 0775, true);
                file_put_contents($keep, '');
            }
        }

        // Copy browser runtime assets from package
        foreach (['bluebird-client.js', 'tailwind.js'] as $asset) {
            $src = "{$pkg}/public/js/{$asset}";
            $dst = "{$root}/public/js/{$asset}";
            if (is_file($src) && (!is_file($dst) || $force)) {
                @mkdir(dirname($dst), 0775, true);
                copy($src, $dst);
                $this->success("public/js/{$asset}");
            }
        }

        $files = [
            'public/index.php' => $this->frontController(),
            'cli.php' => $this->cliWrapper(),
            '.env_example' => $this->envTemplate($pkg, $appName, $slug),
            'app/assets/app.css' => $this->appCssTemplate($root),
            'app/layouts/app.php' => $this->layoutTemplate($appName, $auth),
            'app/pages/index.php' => $this->indexPage($appName, $auth, $withReact),
        ];

        if ($auth !== 'none') {
            $files['app/models/User.php'] = $this->userModel();
            $files['app/middleware/Auth.php'] = $this->authMiddleware();
            $files['app/pages/login.php'] = $this->loginPage($auth === 'full');
            $files['app/pages/dashboard.php'] = $this->dashboardPage($withReact);
        }

        if ($auth === 'full') {
            $files['app/pages/register.php'] = $this->registerPage();
            $files['app/pages/forgot.php'] = $this->forgotPage();
            $files['app/pages/reset.php'] = $this->resetPage();
        }

        foreach ($files as $rel => $content) {
            $path = "{$root}/{$rel}";
            if (is_file($path) && !$force) {
                $this->warning($this->t("{$rel} ya existe (se omite).", "{$rel} already exists (skipped)."));
                continue;
            }
            @mkdir(dirname($path), 0775, true);
            file_put_contents($path, $content);
            $this->success($rel);
        }

        $this->ensureGitignore("{$root}/.gitignore", $force);

        $envFile = "{$root}/.env";
        if (!is_file($envFile) || $force) {
            file_put_contents($envFile, $files['.env_example']);
            Config::reload();
            $this->writeEnv(['APP_KEY' => KeyGen::newKey()]);
            $this->success('.env (APP_KEY)');
        }

        Config::set('APP_NAME', $appName);

        if ($withReact) {
            $reactArgs = $force ? ['--force'] : [];
            (new ReactInit())->run($reactArgs);
        }

        if ($auth !== 'none') {
            $this->info($this->t('Sincronizando tabla users en SQLite...', 'Syncing users table in SQLite...'));
            (new Migrate())->run(['--quiet', '--yes']);
        }

        $this->line();
        $this->success($this->t('Proyecto listo.', 'Project ready.'));
        $this->line('  php cli.php dev');
        if ($withReact) {
            $this->line('  npm install && npm run dev');
        }

        return 0;
    }

    private function frontController(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $file = __DIR__ . (is_string($path) ? rawurldecode($path) : '/');
    if ($path !== '/' && is_file($file) && !str_ends_with(strtolower($file), '.php')) {
        return false;
    }
}

$root = dirname(__DIR__);
if (!defined('LILA_ROOT')) {
    define('LILA_ROOT', $root);
}

$bootstrap = is_file($root . '/vendor/seip25/lila-php/_core/bootstrap.php')
    ? $root . '/vendor/seip25/lila-php/_core/bootstrap.php'
    : $root . '/_core/bootstrap.php';

require $bootstrap;

Core\App::run();
PHP . "\n";
    }

    private function cliWrapper(): string
    {
        return <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!defined('LILA_ROOT')) {
    define('LILA_ROOT', __DIR__);
}

$bootstrap = is_file(__DIR__ . '/vendor/seip25/lila-php/_core/bootstrap.php')
    ? __DIR__ . '/vendor/seip25/lila-php/_core/bootstrap.php'
    : __DIR__ . '/_core/bootstrap.php';

if (!is_file($bootstrap)) {
    fwrite(STDERR, "LilaPHP bootstrap not found. Run `composer install`.\n");
    exit(1);
}

require $bootstrap;

exit(\Cli\Runner::run($argv));
PHP . "\n";
    }

    private function envTemplate(string $pkg, string $appName, string $slug): string
    {
        $example = $pkg . '/.env_example';
        $raw = is_file($example)
            ? (string) file_get_contents($example)
            : "APP_NAME=LilaPHP\nAPP_ENV=development\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\nAPP_LANG=es\nHOST=127.0.0.1\nPORT=8000\nSERVICE_NAME=lilaphp\nAPP_KEY=\nDB_TYPE=sqlite\nDB_FILE=storage/database/app.sqlite\n";

        $quotedName = preg_match('/[\s#"\']/', $appName) ? '"' . str_replace('"', '\"', $appName) . '"' : $appName;
        $raw = (string) preg_replace('/^APP_NAME=.*$/m', 'APP_NAME=' . $quotedName, $raw);
        $raw = (string) preg_replace('/^SERVICE_NAME=.*$/m', 'SERVICE_NAME=' . $slug, $raw);
        return $raw;
    }

    private function ensureGitignore(string $file, bool $force): void
    {
        if (!is_file($file) || $force) {
            file_put_contents($file, $this->gitignoreTemplate());
            $this->success('.gitignore');
            return;
        }

        $existing = (string) file_get_contents($file);
        $required = ['vendor/', '.env', '.env.bak', 'storage/*/*', '!storage/*/.gitkeep', '*.sqlite*', 'desktop/php/*', '!desktop/php/.gitkeep'];
        $toAdd = [];
        foreach ($required as $entry) {
            if (!preg_match('/^' . preg_quote($entry, '/') . '$/m', $existing)) {
                $toAdd[] = $entry;
            }
        }

        if ($toAdd !== []) {
            $updated = rtrim($existing) . "\n\n# LilaPHP\n" . implode("\n", $toAdd) . "\n";
            file_put_contents($file, $updated);
            $this->success('.gitignore ' . $this->t('(reglas de LilaPHP agregadas)', '(LilaPHP rules merged)'));
        }
    }

    private function gitignoreTemplate(): string
    {
        return <<<'GIT'
vendor/
node_modules/
composer.lock
.env
.env.bak
storage/*/*
!storage/*/.gitkeep
*.sqlite
*.sqlite3
*.sqlite-wal
*.sqlite-shm
*.db
deploy/
build/
dist/
desktop/php/*
!desktop/php/.gitkeep
public/build/
public/hot
.DS_Store
Thumbs.db
*.log
GIT . "\n";
    }

    private function appCssTemplate(string $root): string
    {
        $coreSource = is_dir($root . '/vendor/seip25/lila-php/_core')
            ? '@source "../../vendor/seip25/lila-php/_core";'
            : '@source "../../_core";';

        return <<<CSS
@import "tailwindcss";

@source "../../app";
{$coreSource}
@source "../../public/js/bluebird-client.js";

@custom-variant dark (&:where(.dark, .dark *));

@theme {
    --font-sans: "Inter", ui-sans-serif, system-ui, sans-serif;
}

@layer base {
    :root { color-scheme: light; }
    .dark { color-scheme: dark; }
}
CSS . "\n";
    }

    private function layoutTemplate(string $appName, string $auth): string
    {
        $navLinks = $auth !== 'none'
            ? <<<'PHP'
                <?php if (\Core\Auth::check()): ?>
                    <a href="/dashboard" class="text-sm font-medium text-zinc-600 hover:text-zinc-950 dark:text-zinc-400 dark:hover:text-zinc-50">Dashboard</a>
                <?php else: ?>
                    <a href="/login" class="text-sm font-medium text-zinc-600 hover:text-zinc-950 dark:text-zinc-400 dark:hover:text-zinc-50">Ingresar</a>
                <?php endif ?>
PHP
            : '';

        return <<<PHP
<?php
/**
 * Main layout. Required pieces: \$head, \$bodyAttrs, \$outlet.
 */
?>
<!DOCTYPE html>
<html lang="<?= e(config('APP_LANG', 'es')) ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= \$head ?>
    <?= \\Core\\View::tailwind() ?>
</head>
<body <?= \$bodyAttrs ?> class="min-h-screen bg-white text-zinc-950 antialiased dark:bg-zinc-950 dark:text-zinc-50">
    <header class="border-b border-zinc-200 bg-white/80 backdrop-blur dark:border-zinc-800 dark:bg-zinc-950/80">
        <nav class="mx-auto flex max-w-6xl items-center justify-between px-4 py-3 sm:px-6">
            <a href="/" data-no-active class="text-base font-semibold tracking-tight text-zinc-950 dark:text-zinc-50"><?= e(config('APP_NAME', '{$appName}')) ?></a>
            <div class="flex items-center gap-4">
{$navLinks}
            </div>
        </nav>
    </header>

    <main class="mx-auto w-full max-w-6xl px-4 py-10 sm:px-6">
        <?= \$outlet ?>
    </main>

    <script src="<?= asset('/js/bluebird-client.js') ?>" data-persist="true"></script>
</body>
</html>
PHP . "\n";
    }

    private function indexPage(string $appName, string $auth, bool $withReact): string
    {
        $cta = $auth !== 'none'
            ? '<x-button href="/login" size="lg">Ingresar</x-button>'
            : '<x-button href="/" variant="secondary" size="lg">Inicio</x-button>';

        $reactBlock = ($withReact && $auth === 'none')
            ? "\n<div class=\"mt-8\">\n    <x-react name=\"App\" :props=\"['title' => 'Isla React lista']\" />\n</div>\n"
            : '';

        return <<<PHP
<?php

page([
    'title' => config('APP_NAME', '{$appName}'),
    'description' => 'Aplicación construida con LilaPHP.',
]);
?>
<section class="py-12 text-center">
    <h1 class="text-4xl font-bold tracking-tight text-zinc-950 dark:text-zinc-50">
        <?= e(config('APP_NAME', '{$appName}')) ?>
    </h1>
    <p class="mx-auto mt-4 max-w-xl text-base text-zinc-500 dark:text-zinc-400">
        Proyecto minimalista listo. Editá <code class="font-mono text-zinc-900 dark:text-zinc-100">app/pages/index.php</code> para empezar.
    </p>
    <div class="mt-6 flex justify-center gap-3">
        {$cta}
    </div>
</section>

<div class="mx-auto max-w-xl">
    <x-card title="Componentes x-* listos">
        <p class="text-sm text-zinc-500 dark:text-zinc-400">
            Usá etiquetas declarativas como <code>&lt;x-card&gt;</code>, <code>&lt;x-form&gt;</code>, <code>&lt;x-input&gt;</code> y <code>&lt;x-button&gt;</code> directamente en tus páginas PHP.
        </p>
    </x-card>
</div>
{$reactBlock}
PHP . "\n";
    }

    private function userModel(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace Models;

use Core\Model;

class User extends Model
{
    protected string $table = 'users';

    public ?int $id = null;
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $role = 'user';
    public ?string $created_at = null;
    public ?string $updated_at = null;
    public ?string $deleted_at = null;

    public function jsonSerialize(): array
    {
        $data = parent::jsonSerialize();
        unset($data['password']);
        return $data;
    }

    public static function getSchema(): array
    {
        return [
            'id' => ['type' => 'int', 'unsigned' => true, 'nullable' => false, 'autoIncrement' => true, 'primaryKey' => true],
            'name' => ['type' => 'string', 'length' => 100, 'nullable' => false],
            'email' => ['type' => 'string', 'length' => 150, 'nullable' => false, 'unique' => true],
            'password' => ['type' => 'string', 'length' => 255, 'nullable' => false],
            'role' => ['type' => 'string', 'length' => 20, 'nullable' => false, 'default' => 'user'],
        ];
    }
}
PHP . "\n";
    }

    private function authMiddleware(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace Middleware;

class Auth
{
    public static function handle(): bool
    {
        \Core\Auth::require('/login');
        return true;
    }
}
PHP . "\n";
    }

    private function loginPage(bool $fullAuth): string
    {
        $links = $fullAuth
            ? "\n    <div class=\"mt-4 flex justify-between text-sm text-zinc-500 dark:text-zinc-400\">\n        <a href=\"/register\" class=\"font-medium text-zinc-900 underline underline-offset-4 dark:text-zinc-100\">Crear cuenta</a>\n        <a href=\"/forgot\" class=\"font-medium text-zinc-900 underline underline-offset-4 dark:text-zinc-100\">Olvidé mi contraseña</a>\n    </div>"
            : '';

        return <<<PHP
<?php

use Core\Auth;

page(['title' => 'Ingresar', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/dashboard');
}

action('login', function () {
    \$data = validate(['email' => 'required|email', 'password' => 'required']);

    if (!Auth::attempt((string) \$data['email'], (string) \$data['password'])) {
        fail('Email o contraseña incorrectos.', ['password' => ['Email o contraseña incorrectos.']]);
    }

    redirect(Auth::intended('/dashboard'), '¡Bienvenido!');
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Ingresar</h1>
    <x-card>
        <x-form action="login" loading="Ingresando..." :toast="false">
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="current-password" required />
            <x-button type="submit" class="w-full">Ingresar</x-button>
        </x-form>
    </x-card>{$links}
</div>
PHP . "\n";
    }

    private function registerPage(): string
    {
        return <<<'PHP'
<?php

use Core\Auth;

page(['title' => 'Crear cuenta', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/dashboard');
}

action('register', function () {
    $data = validate([
        'name' => 'required|min_length:2|max_length:100',
        'email' => 'required|email|max_length:150|unique:users,email',
        'password' => 'required|min_length:8|confirmed',
    ]);

    $id = DB::insert('users', [
        'name' => $data['name'],
        'email' => strtolower((string) $data['email']),
        'password' => password_hash((string) $data['password'], PASSWORD_DEFAULT),
        'role' => 'user',
    ]);

    Auth::login(DB::fetch('SELECT * FROM users WHERE id = ?', [$id]) ?? []);
    redirect('/dashboard', 'Cuenta creada. ¡Bienvenido!');
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Crear cuenta</h1>
    <x-card>
        <x-form action="register" loading="Creando..." :toast="false">
            <x-input name="name" label="Nombre" autocomplete="name" required />
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="new-password" hint="Mínimo 8 caracteres" required />
            <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
            <x-button type="submit" class="w-full">Crear cuenta</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm text-zinc-500 dark:text-zinc-400">¿Ya tenés cuenta? <a href="/login" class="font-medium text-zinc-900 underline underline-offset-4 dark:text-zinc-100">Ingresá</a></p>
</div>
PHP . "\n";
    }

    private function forgotPage(): string
    {
        return <<<'PHP'
<?php

use Core\Auth;
use Core\Mail;
use Core\Security;

page(['title' => 'Recuperar contraseña', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/dashboard');
}

action('forgot', function () {
    $data = validate(['email' => 'required|email']);
    $email = strtolower(trim((string) $data['email']));
    $user = DB::fetch('SELECT id, name, email FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL LIMIT 1', [$email]);

    if ($user !== null) {
        $token = Security::signToken([
            'purpose' => 'password_reset',
            'uid' => $user['id'],
            'email' => $user['email'],
        ], 1800);
        $link = url('/reset', ['token' => $token]);
        Mail::send(
            (string) $user['email'],
            'Restablecer contraseña · ' . config('APP_NAME', 'LilaPHP'),
            '<p>Hola ' . e($user['name'] ?? '') . ',</p>'
            . '<p>Usá este enlace (válido por 30 minutos) para elegir una nueva contraseña:</p>'
            . '<p><a href="' . e($link) . '">' . e($link) . '</a></p>'
        );
    }

    return ['message' => 'Si el email existe, te enviamos un enlace para restablecer tu clave.'];
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Recuperar contraseña</h1>
    <x-card>
        <x-form action="forgot" loading="Enviando..." reset>
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-button type="submit" class="w-full">Enviar instrucciones</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm text-zinc-500 dark:text-zinc-400"><a href="/login" class="font-medium text-zinc-900 underline underline-offset-4 dark:text-zinc-100">Volver a ingresar</a></p>
</div>
PHP . "\n";
    }

    private function resetPage(): string
    {
        return <<<'PHP'
<?php

use Core\Auth;
use Core\Security;

page(['title' => 'Nueva contraseña', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/dashboard');
}

$token = (string) input('token', '');
$claims = $token !== '' ? Security::verifyToken($token) : null;
$validToken = is_array($claims) && ($claims['purpose'] ?? '') === 'password_reset' && !empty($claims['uid']);

action('reset', function () {
    $token = (string) input('token', '');
    $claims = $token !== '' ? Security::verifyToken($token) : null;
    if (!is_array($claims) || ($claims['purpose'] ?? '') !== 'password_reset' || empty($claims['uid'])) {
        fail('El enlace expiró o es inválido.');
    }

    $data = validate(['password' => 'required|min_length:8|confirmed']);
    DB::update('users', ['password' => Security::hashPassword((string) $data['password'])], 'id = ?', [$claims['uid']]);
    redirect('/login', 'Contraseña actualizada. Ya podés ingresar.');
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Nueva contraseña</h1>
    <x-card>
        <?php if (!$validToken): ?>
            <x-alert type="danger" title="Enlace inválido">Este enlace venció o no es válido. Solicitá uno nuevo.</x-alert>
            <div class="mt-4">
                <x-button href="/forgot" variant="secondary" class="w-full">Solicitar nuevo enlace</x-button>
            </div>
        <?php else: ?>
            <x-form action="reset" loading="Actualizando..." :toast="false">
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <x-input name="password" label="Nueva contraseña" type="password" autocomplete="new-password" hint="Mínimo 8 caracteres" required />
                <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
                <x-button type="submit" class="w-full">Guardar contraseña</x-button>
            </x-form>
        <?php endif; ?>
    </x-card>
</div>
PHP . "\n";
    }

    private function dashboardPage(bool $withReact): string
    {
        $body = $withReact
            ? '<x-react name="App" :props="[\'title\' => \'Dashboard\', \'user\' => $user]" />'
            : <<<'HTML'
<div class="grid gap-4 sm:grid-cols-3">
    <x-stat label="Usuario" :value="$user['name'] ?? 'Admin'" />
    <x-stat label="Rol" :value="$user['role'] ?? 'user'" />
    <x-stat label="Entorno" :value="\Core\Config::$APP_ENV" />
</div>

<div class="mt-6">
    <x-card title="Bienvenido al dashboard">
        <p>Ya podés empezar a crear tus páginas en <code>app/pages/</code> y tus modelos en <code>app/models/</code>.</p>
    </x-card>
</div>
HTML;

        return <<<PHP
<?php

use Core\Auth;

page([
    'title' => 'Dashboard',
    'robots' => 'noindex',
    'middleware' => [Middleware\Auth::class],
]);

action('logout', function () {
    Auth::logout();
    redirect('/login', 'Sesión cerrada');
});

\$user = Auth::user() ?? [];
?>
<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-zinc-950 dark:text-zinc-50">Dashboard</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">Sesión iniciada como <?= e(\$user['email'] ?? '') ?></p>
    </div>
    <x-button action="logout" variant="secondary" size="sm">Cerrar sesión</x-button>
</div>

{$body}
PHP . "\n";
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
        return $slug !== '' ? $slug : 'lilaphp';
    }
}

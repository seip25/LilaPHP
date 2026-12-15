<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila init [--auth=none|login|full] [--theme=material|shadcn] [--accent=<palette>] [--react] [--no-ai] [--name=...] [--force] [--yes]`
 *
 * Scaffolds a minimal LilaPHP project with only the requested pieces.
 */
class Init extends Command
{
    /**
     * Browser runtime files copied from the package into the project's public/js/.
     *
     * @return array<int, string>
     */
    public static function runtimeAssets(): array
    {
        return ['bluebird-client.js', 'tailwind.js'];
    }

    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $root = Config::$DIR_PROJECT;
        $pkg = Config::$DIR_PACKAGE ?: dirname(__DIR__, 2);

        // `init --assets`: after `composer update`, refresh only the browser runtime copied into public/js/
        // (bluebird-client.js, tailwind.js). Nothing else in the project is touched.
        if ($this->hasFlag($args, 'assets')) {
            $this->banner($this->t('Actualizar assets del runtime', 'Refresh runtime assets'));
            foreach (self::runtimeAssets() as $asset) {
                $src = "{$pkg}/public/js/{$asset}";
                $dst = "{$root}/public/js/{$asset}";
                if (!is_file($src)) {
                    continue;
                }
                if (is_file($dst) && hash_file('sha256', $src) === hash_file('sha256', $dst)) {
                    $this->info("public/js/{$asset} " . $this->t('ya está al día', 'is up to date'));
                    continue;
                }
                @mkdir(dirname($dst), 0775, true);
                copy($src, $dst);
                $this->success("public/js/{$asset}");
            }
            return 0;
        }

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

        $themeOpt = strtolower(trim((string) ($this->option($args, 'theme') ?: '')));
        if (in_array($themeOpt, Config::UI_THEMES, true)) {
            $uiTheme = $themeOpt;
        } else {
            $uiTheme = $this->choice($this->t('Tema visual', 'UI theme'), [
                'material' => $this->t('Material Design (AppBar, sombras, ripple, inputs con etiqueta flotante) [recomendado]', 'Material Design (app bar, elevations, ripple, floating-label inputs) [recommended]'),
                'shadcn' => $this->t('Shadcn (minimalista zinc)', 'Shadcn (minimal zinc)'),
            ], 'material');
        }

        $accents = Config::UI_THEME_ACCENTS[$uiTheme];
        $accentOpt = strtolower(trim((string) ($this->option($args, 'accent') ?: '')));
        if (in_array($accentOpt, $accents, true)) {
            $uiAccent = $accentOpt;
        } elseif ($accentOpt !== '' || $this->assumeYes) {
            if ($accentOpt !== '') {
                $this->warning($this->t("--accent={$accentOpt} no existe en {$uiTheme}: se usa ", "--accent={$accentOpt} is not a {$uiTheme} palette: using ") . $accents[0]);
            }
            $uiAccent = $accents[0];
        } else {
            $labels = $uiTheme === 'material'
                ? [
                    'indigo' => $this->t('Indigo + Pink clásico [recomendado]', 'Classic Indigo + Pink [recommended]'),
                    'soft' => $this->t('Indigo + Pink suave', 'Soft Indigo + Pink'),
                    'pastel' => 'Pastel',
                    'deep-purple' => 'Deep Purple + Pink',
                    'teal' => 'Teal + Pink',
                ]
                : [
                    'black' => $this->t('Negro (monocromo) [recomendado]', 'Black (monochrome) [recommended]'),
                    'blue' => $this->t('Azul', 'Blue'),
                    'indigo' => 'Indigo',
                    'teal' => 'Teal',
                    'pink' => $this->t('Rosa', 'Pink'),
                    'violet' => $this->t('Violeta', 'Violet'),
                    'orange' => $this->t('Naranja', 'Orange'),
                ];
            $uiAccent = $this->choice($this->t('Paleta de colores', 'Color palette'), $labels, $accents[0]);
        }

        $withReact = $this->hasFlag($args, 'react')
            ? true
            : $this->confirm($this->t('¿Agregar soporte opcional de React + Vite?', 'Add optional React + Vite support?'), false);

        if ($this->hasFlag($args, 'no-ai')) {
            $withAi = false;
        } elseif ($this->hasFlag($args, 'ai') || $this->assumeYes) {
            $withAi = true;
        } else {
            $withAi = $this->confirm($this->t(
                '¿Agregar AGENTS.md y skills de IA (.agents/skills/) para Antigravity, Claude Code y Codex?',
                'Add AGENTS.md and AI skills (.agents/skills/) for Antigravity, Claude Code & Codex?'
            ), true);
        }

        // Ensure runtime storage skeleton exists
        foreach (['cache', 'database', 'logs', 'sessions', 'uploads'] as $dir) {
            $keep = "{$root}/storage/{$dir}/.gitkeep";
            if (!is_file($keep)) {
                @mkdir(dirname($keep), 0775, true);
                file_put_contents($keep, '');
            }
        }

        // Copy browser runtime assets from package
        foreach (self::runtimeAssets() as $asset) {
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
            '.env_example' => $this->envTemplate($pkg, $appName, $slug, $uiTheme, $uiAccent),
            'app/ui/assets/app.css' => $this->appCssTemplate($root),
            'app/ui/components/.gitkeep' => '',
            'app/ui/layouts/app.php' => $this->layoutTemplate($appName, $auth),
            'app/ui/layouts/admin.php' => self::adminLayoutStub($appName),
            'app/pages/index.php' => $this->indexPage($appName, $auth, $withReact),
            'app/routes/api/health.php' => $this->healthRoute(),
        ];

        if ($auth !== 'none') {
            $files['app/models/User.php'] = $this->userModel();
            $files['app/middleware/Auth.php'] = $this->authMiddleware();
            $files['app/pages/login.php'] = $this->loginPage($auth === 'full');
            $files['app/pages/dashboard/index.php'] = $this->dashboardPage($withReact);
            $files['app/pages/profile.php'] = $this->profilePage();
            $files['app/routes/logout.php'] = $this->logoutRoute();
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
            $this->writeEnv(['APP_KEY' => KeyGen::newKey(), 'UI_THEME' => $uiTheme, 'UI_ACCENT' => $uiAccent]);
            $this->success(".env (APP_KEY, UI_THEME={$uiTheme}, UI_ACCENT={$uiAccent})");
        }

        Config::set('APP_NAME', $appName);
        Config::set('UI_THEME', $uiTheme);
        Config::set('UI_ACCENT', $uiAccent);

        if ($withReact) {
            $reactArgs = $force ? ['--force'] : [];
            (new ReactInit())->run($reactArgs);
        }

        if ($withAi) {
            $this->copyAiGuides($pkg, $root, $force);
        }

        if ($auth !== 'none') {
            $this->info($this->t('Sincronizando tabla users en SQLite...', 'Syncing users table in SQLite...'));
            (new Migrate())->run(['--quiet', '--yes']);
            if (!$this->assumeYes && $this->interactive() && $this->confirm($this->t('¿Agregar también el panel /admin con 2FA y métricas?', 'Also scaffold the /admin panel with 2FA and metrics?'), false)) {
                (new AdminInit())->run($force ? ['--force', '--yes'] : ['--yes']);
            }
        }

        $this->line();
        $this->success($this->t('Proyecto listo.', 'Project ready.'));
        $this->line('  php cli.php dev');
        if ($withReact) {
            $this->line('  npm install && npm run dev');
        }

        return 0;
    }

    private function copyAiGuides(string $pkg, string $root, bool $force): void
    {
        if (realpath($pkg) === realpath($root)) {
            return;
        }

        $agentsSrc = "{$pkg}/AGENTS.md";
        $agentsDst = "{$root}/AGENTS.md";
        if (is_file($agentsSrc) && (!is_file($agentsDst) || $force)) {
            copy($agentsSrc, $agentsDst);
            $this->success('AGENTS.md');
        }

        foreach (['lilaphp-app', 'lilaphp-auth-admin', 'lilaphp-desktop', 'lilaphp-deploy'] as $skill) {
            $src = "{$pkg}/.agents/skills/{$skill}/SKILL.md";
            $dst = "{$root}/.agents/skills/{$skill}/SKILL.md";
            if (!is_file($src) || (is_file($dst) && !$force)) {
                continue;
            }
            @mkdir(dirname($dst), 0775, true);
            copy($src, $dst);
            $this->success(".agents/skills/{$skill}/SKILL.md");
        }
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

    private function envTemplate(string $pkg, string $appName, string $slug, string $uiTheme = 'material', string $uiAccent = 'indigo'): string
    {
        $example = $pkg . '/.env_example';
        $raw = is_file($example)
            ? (string) file_get_contents($example)
            : "APP_NAME=LilaPHP\nAPP_ENV=development\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\nAPP_LANG=es\nHOST=127.0.0.1\nPORT=8000\nSERVICE_NAME=lilaphp\nUI_THEME=material\nUI_ACCENT=indigo\nAPP_KEY=\nDB_TYPE=sqlite\nDB_FILE=storage/database/app.sqlite\n";

        $quotedName = preg_match('/[\s#"\']/', $appName) ? '"' . str_replace('"', '\"', $appName) . '"' : $appName;
        $raw = (string) preg_replace('/^APP_NAME=.*$/m', 'APP_NAME=' . $quotedName, $raw);
        $raw = (string) preg_replace('/^SERVICE_NAME=.*$/m', 'SERVICE_NAME=' . $slug, $raw);
        foreach (['UI_THEME' => $uiTheme, 'UI_ACCENT' => $uiAccent] as $key => $value) {
            if (preg_match('/^' . $key . '=.*$/m', $raw)) {
                $raw = (string) preg_replace('/^' . $key . '=.*$/m', $key . '=' . $value, $raw);
            } else {
                $raw .= "\n{$key}={$value}\n";
            }
        }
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
        $required = ['vendor/', '.env', '.env.bak', 'storage/*/*', '!storage/*/.gitkeep', '*.sqlite*', 'desktop/php/*', '!desktop/php/.gitkeep', 'desktop/.data/'];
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
desktop/.data/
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
            ? '@source "../../../vendor/seip25/lila-php/_core";'
            : '@source "../../../_core";';

        return <<<CSS
/*
 * Tailwind CSS v4 entry point.
 * The core theme (UI_THEME=material|shadcn) loads before these rules and UI_ACCENT
 * picks its palette. To use your own colors, override the tokens, e.g.
 *   material: [data-accent] { --mdl-primary: #009688; --mdl-primary-rgb: 0, 150, 136; --mdl-accent: #ff5722; }
 *   shadcn:   [data-accent] { --lila-accent: #0ea5e9; --lila-accent-hover: #0284c7; --lila-accent-fg: #fff; }
 * or add custom Tailwind rules right here.
 */
@import "tailwindcss";

@source "../../../app";
{$coreSource}
@source "../../../public/js/bluebird-client.js";

@custom-variant dark (&:where(.dark, .dark *));

@layer base {
    :root { color-scheme: light; }
    .dark { color-scheme: dark; }
}
CSS . "\n";
    }

    public static function adminLayoutStub(string $appName): string
    {
        return <<<PHP
<?php
/**
 * Admin layout: sidebar + topbar. Responsive drawer handled automatically by bluebird-client.js.
 * Styled by the core theme (UI_THEME / UI_ACCENT in .env).
 */
\$user = \\Core\\Auth::user();
\$isDesktop = \\Core\\Config::isDesktop();
\$links = [
    '/dashboard' => 'Dashboard',
    '/profile' => 'Perfil & 2FA',
];
if (is_file(\\Core\\Config::\$DIR_APP . '/pages/admin/index.php') && \\Core\\Auth::hasRole('admin')) {
    \$links['/admin'] = 'Admin Sistema';
}
// Hide links the desktop build excludes (desktop/routes.php); always true on the web.
\$links = array_filter(\$links, static fn (string \$label, string \$href): bool => route_enabled(\$href), ARRAY_FILTER_USE_BOTH);
?>
<!DOCTYPE html>
<html lang="<?= e(config('APP_LANG', 'es')) ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= \$head ?>
    <?= \\Core\\View::tailwind() ?>
</head>
<body <?= \$bodyAttrs ?> class="app-body">
    <header class="app-header">
        <nav class="flex h-14 items-center gap-3 px-4">
            <a href="/dashboard" data-no-active class="app-brand">
                <span><?= e(config('APP_NAME', '{$appName}')) ?></span>
            </a>
            <div class="ml-auto flex items-center gap-2 text-sm">
                <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Tema">◐</button>
                <span class="hidden opacity-85 sm:inline"><?= e(\$user['name'] ?? '') ?></span>
                <?php if (route_enabled('/logout')): ?>
                    <a href="/logout" data-no-prefetch data-no-router data-no-active class="app-nav-btn text-sm">Salir</a>
                <?php endif; ?>
            </div>
        </nav>
    </header>

    <main class="flex">
        <aside data-auto-drawer class="app-sidebar sticky top-14 hidden h-[calc(100vh-3.5rem)] w-60 shrink-0 flex-col gap-1 p-3 md:flex">
            <?php foreach (\$links as \$href => \$label): ?>
                <a href="<?= e(\$href) ?>" data-exact="<?= \$href === '/dashboard' || \$href === '/admin' ? 'true' : 'false' ?>"
                   class="app-nav-link <?= is_active(\$href, \$href === '/dashboard' || \$href === '/admin') ? 'is-active' : '' ?>"
                   <?= is_active(\$href, \$href === '/dashboard' || \$href === '/admin') ? 'aria-current="page"' : '' ?>><?= e(\$label) ?></a>
            <?php endforeach; ?>
        </aside>

        <section class="min-w-0 flex-1 p-4 sm:p-8">
            <?= \$outlet ?>
        </section>
    </main>

    <script src="<?= asset('/js/bluebird-client.js') ?>" data-persist="true"></script>
</body>
</html>
PHP . "\n";
    }

    private function layoutTemplate(string $appName, string $auth): string
    {
        $navLinks = $auth !== 'none'
            ? <<<'PHP'
                <?php if (\Core\Auth::check()): ?>
                    <a href="/dashboard" class="app-header-link">Dashboard</a>
                <?php else: ?>
                    <a href="/login" class="app-header-link">Ingresar</a>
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
<body <?= \$bodyAttrs ?> class="app-body">
    <header class="app-header">
        <nav class="mx-auto flex h-14 max-w-6xl items-center justify-between px-4 sm:px-6">
            <a href="/" data-no-active class="app-brand"><?= e(config('APP_NAME', '{$appName}')) ?></a>
            <div class="flex items-center gap-4">
{$navLinks}
                <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Tema">◐</button>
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
    <h1 class="page-title text-4xl">
        <?= e(config('APP_NAME', '{$appName}')) ?>
    </h1>
    <p class="mx-auto mt-4 max-w-xl text-base muted">
        Proyecto minimalista listo. Editá <code class="font-mono">app/pages/index.php</code> para empezar.
    </p>
    <div class="mt-6 flex justify-center gap-3">
        {$cta}
    </div>
</section>

<div class="mx-auto max-w-xl">
    <x-card title="Componentes x-* listos">
        <p class="text-sm muted">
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
    public ?string $totp_secret = null;
    public int $totp_enabled = 0;
    public ?string $recovery_codes = null;
    public ?string $created_at = null;
    public ?string $updated_at = null;
    public ?string $deleted_at = null;

    public function jsonSerialize(): array
    {
        $data = parent::jsonSerialize();
        unset($data['password'], $data['totp_secret'], $data['recovery_codes']);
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
            'totp_secret' => ['type' => 'string', 'length' => 64, 'nullable' => true],
            'totp_enabled' => ['type' => 'int', 'nullable' => false, 'default' => 0],
            'recovery_codes' => ['type' => 'text', 'nullable' => true],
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
            ? "\n    <div class=\"mt-4 flex justify-between text-sm muted\">\n        <a href=\"/register\" class=\"link\">Crear cuenta</a>\n        <a href=\"/forgot\" class=\"link\">Olvidé mi contraseña</a>\n    </div>"
            : '';

        return <<<PHP
<?php

use Core\Auth;
use Core\Otp;
use Core\Session;

page(['title' => 'Ingresar', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/dashboard');
}

action('login', function () {
    \$data = validate(['email' => 'required|email', 'password' => 'required']);

    if (!Auth::attempt((string) \$data['email'], (string) \$data['password'])) {
        fail('Email o contraseña incorrectos.', ['password' => ['Email o contraseña incorrectos.']]);
    }

    \$user = Auth::user() ?? [];
    if (!empty(\$user['totp_enabled']) && !empty(\$user['totp_secret'])) {
        \$uid = \$user['id'];
        Auth::logout();
        Session::set('_pending_2fa', ['uid' => \$uid, 'exp' => time() + 300]);
        redirect('/login?step=2fa', 'Ingresá tu código 2FA para continuar.', 'info');
    }

    redirect(Auth::intended('/dashboard'), '¡Bienvenido!');
});

action('verify2fa', function () {
    \$pending = Session::get('_pending_2fa');
    if (!is_array(\$pending) || empty(\$pending['uid']) || (int) (\$pending['exp'] ?? 0) < time()) {
        Session::forget('_pending_2fa');
        fail('La verificación 2FA expiró. Iniciá sesión de nuevo.');
    }

    \$data = validate(['code' => 'required']);
    \$code = trim((string) \$data['code']);
    \$user = DB::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [\$pending['uid']]);
    if (!\$user || empty(\$user['totp_secret'])) {
        fail('Usuario inválido.');
    }

    \$ok = Otp::verify((string) \$user['totp_secret'], \$code);
    if (!\$ok && !empty(\$user['recovery_codes'])) {
        \$hashes = json_decode((string) \$user['recovery_codes'], true) ?: [];
        if (is_array(\$hashes) && Otp::consumeRecoveryCode(\$code, \$hashes)) {
            DB::update('users', ['recovery_codes' => json_encode(\$hashes)], 'id = ?', [\$user['id']]);
            \$ok = true;
        }
    }

    if (!\$ok) {
        fail('Código 2FA inválido.', ['code' => ['Código TOTP o de recuperación incorrecto.']]);
    }

    Session::forget('_pending_2fa');
    Auth::login(\$user);
    redirect(Auth::intended('/dashboard'), '¡Bienvenido!');
});

\$pending = Session::get('_pending_2fa');
\$step2fa = input('step') === '2fa' && is_array(\$pending) && (int) (\$pending['exp'] ?? 0) >= time();
?>
<div class="mx-auto max-w-sm">
    <h1 class="page-title mb-6 text-center">
        <?= \$step2fa ? 'Verificación 2FA' : 'Ingresar' ?>
    </h1>
    <x-card>
        <?php if (\$step2fa): ?>
            <x-form action="verify2fa" loading="Verificando..." :toast="false">
                <x-input name="code" label="Código 2FA o código de recuperación" placeholder="123456" autocomplete="one-time-code" required />
                <x-button type="submit" class="w-full">Verificar</x-button>
            </x-form>
        <?php else: ?>
            <x-form action="login" loading="Ingresando..." :toast="false">
                <x-input name="email" label="Email" type="email" autocomplete="email" required />
                <x-input name="password" label="Contraseña" type="password" autocomplete="current-password" required />
                <x-button type="submit" class="w-full">Ingresar</x-button>
            </x-form>
        <?php endif; ?>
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
    <h1 class="page-title mb-6 text-center">Crear cuenta</h1>
    <x-card>
        <x-form action="register" loading="Creando..." :toast="false">
            <x-input name="name" label="Nombre" autocomplete="name" required />
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="new-password" hint="Mínimo 8 caracteres" required />
            <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
            <x-button type="submit" class="w-full">Crear cuenta</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm muted">¿Ya tenés cuenta? <a href="/login" class="link">Ingresá</a></p>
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
    <h1 class="page-title mb-6 text-center">Recuperar contraseña</h1>
    <x-card>
        <x-form action="forgot" loading="Enviando..." reset>
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-button type="submit" class="w-full">Enviar instrucciones</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm muted"><a href="/login" class="link">Volver a ingresar</a></p>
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
    <h1 class="page-title mb-6 text-center">Nueva contraseña</h1>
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
<?php if (empty($user['totp_enabled']) && !\Core\Config::isDesktop()): ?>
    <div class="mb-6">
        <x-alert type="warning" title="2FA no activado" message="Protegé tu cuenta activando la autenticación en dos pasos desde tu perfil." />
        <div class="mt-2">
            <x-button href="/profile?setup_2fa=1" size="sm" variant="secondary">Activar 2FA ahora</x-button>
        </div>
    </div>
<?php endif; ?>

<div class="grid gap-4 sm:grid-cols-3">
    <x-stat label="Usuario" :value="$user['name'] ?? 'Admin'" />
    <x-stat label="Rol" :value="$user['role'] ?? 'user'" />
    <x-stat label="2FA" :value="!empty($user['totp_enabled']) ? 'Activo' : 'Inactivo'" />
</div>

<div class="mt-6">
    <x-card title="Bienvenido al dashboard">
        <p>Ya podés empezar a crear tus páginas en <code>app/pages/</code>, tus vistas en <code>app/ui/</code> y tus modelos en <code>app/models/</code>.</p>
    </x-card>
</div>
HTML;

        return <<<PHP
<?php

use Core\Auth;

page([
    'title' => 'Dashboard',
    'layout' => 'admin',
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
        <h1 class="page-title">Dashboard</h1>
        <p class="text-sm muted">Sesión iniciada como <?= e(\$user['email'] ?? '') ?></p>
    </div>
    <div class="flex gap-2">
        <x-button href="/profile" variant="outline" size="sm">Perfil &amp; 2FA</x-button>
        <?php if (route_enabled('/logout')): ?>
            <x-button action="logout" variant="secondary" size="sm">Cerrar sesión</x-button>
        <?php endif; ?>
    </div>
</div>

{$body}
PHP . "\n";
    }

    private function profilePage(): string
    {
        return <<<'PHP'
<?php

use Core\Auth;
use Core\Otp;
use Core\Security;
use Core\Session;

page([
    'title' => 'Mi Perfil & 2FA',
    'layout' => 'admin',
    'robots' => 'noindex',
    'middleware' => [Middleware\Auth::class],
]);

$sessionUser = Auth::user() ?? [];
$dbUser = DB::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [$sessionUser['id'] ?? 0]) ?? $sessionUser;

action('updateProfile', function () use ($dbUser) {
    $data = validate([
        'name' => 'required|min_length:2|max_length:100',
        'password' => 'min_length:8',
    ]);
    $update = ['name' => trim((string) $data['name'])];
    if (!empty($data['password'])) {
        $update['password'] = Security::hashPassword((string) $data['password']);
    }
    DB::update('users', $update, 'id = ?', [$dbUser['id']]);
    Auth::refresh(['name' => $update['name']]);
    return ['message' => 'Perfil actualizado.'];
});

action('enable2fa', function () use ($dbUser) {
    $data = validate(['code' => 'required']);
    $secret = (string) Session::get('_setup_totp_secret', '');
    if ($secret === '') {
        fail('Generá un secreto nuevo antes de activar 2FA.');
    }
    if (!Otp::verify($secret, (string) $data['code'])) {
        fail('Código TOTP incorrecto.', ['code' => ['El código de 6 dígitos no coincide.']]);
    }
    $recovery = Otp::generateRecoveryCodes(6);
    $hashed = Otp::hashRecoveryCodes($recovery);
    DB::update('users', [
        'totp_secret' => $secret,
        'totp_enabled' => 1,
        'recovery_codes' => json_encode($hashed),
    ], 'id = ?', [$dbUser['id']]);
    Auth::refresh(['totp_enabled' => 1]);
    Session::forget('_setup_totp_secret');
    Session::set('_last_recovery_codes', $recovery);
    redirect('/profile', '2FA activado correctamente.');
});

action('disable2fa', function () use ($dbUser) {
    DB::update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'recovery_codes' => null], 'id = ?', [$dbUser['id']]);
    Auth::refresh(['totp_enabled' => 0]);
    redirect('/profile', '2FA desactivado.');
});

$enabled = !empty($dbUser['totp_enabled']);
$setupSecret = (string) Session::get('_setup_totp_secret', '');
if (!$enabled && $setupSecret === '') {
    $setupSecret = Otp::generateSecret();
    Session::set('_setup_totp_secret', $setupSecret);
}
$uri = !$enabled ? Otp::provisioningUri($setupSecret, (string) ($dbUser['email'] ?? '')) : '';
$recoveryShown = Session::pull('_last_recovery_codes', []);
?>

<h1 class="page-title mb-6">Mi Perfil y Seguridad</h1>

<?php if (!empty($recoveryShown) && is_array($recoveryShown)): ?>
    <div class="mb-6">
        <x-alert type="success" title="Guardá tus códigos de recuperación (uso único)" :message="implode(' · ', $recoveryShown)" />
    </div>
<?php endif; ?>

<div class="grid gap-6 lg:grid-cols-2">
    <x-card title="Datos de la cuenta">
        <x-form action="updateProfile">
            <x-input name="name" label="Nombre" :value="(string) ($dbUser['name'] ?? '')" required />
            <x-input name="password" label="Nueva contraseña (opcional)" type="password" autocomplete="new-password" hint="Dejá vacío para mantener la actual" />
            <x-button type="submit">Guardar cambios</x-button>
        </x-form>
    </x-card>

    <x-card title="Autenticación en dos pasos (2FA)">
        <?php if ($enabled): ?>
            <div class="mb-4"><x-badge type="success" text="2FA Activo" /></div>
            <p class="mb-4 text-sm muted">Tu cuenta solicita código TOTP al iniciar sesión.</p>
            <x-button action="disable2fa" variant="soft-danger" confirm="¿Desactivar 2FA en tu cuenta?">Desactivar 2FA</x-button>
        <?php else: ?>
            <div class="mb-4"><x-badge type="warning" text="2FA Inactivo" /></div>
            <p class="mb-2 text-sm muted">Escaneá o copiá esta clave en tu app autenticadora (Google Authenticator / Authy):</p>
            <div class="code-box mb-4 space-y-2">
                <p><strong>Secreto:</strong> <code class="break-all font-mono"><?= e($setupSecret) ?></code></p>
                <p><strong>URI:</strong> <code class="break-all font-mono"><?= e($uri) ?></code></p>
            </div>
            <x-form action="enable2fa" loading="Verificando...">
                <x-input name="code" label="Código de verificación (6 dígitos)" placeholder="123456" autocomplete="one-time-code" required />
                <x-button type="submit">Activar 2FA</x-button>
            </x-form>
        <?php endif; ?>
    </x-card>
</div>
PHP . "\n";
    }

    private function logoutRoute(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Core\Auth;
use Core\Request;

Request::GET(function () {
    Auth::logout();
    redirect('/', 'Sesión cerrada.', 'info');
});
PHP . "\n";
    }

    private function healthRoute(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Request;
use Core\Response;

Request::GET(function () {
    $db = ['driver' => Config::$DB_TYPE, 'connected' => false];
    try {
        Database::fetchColumn('SELECT 1');
        $db['connected'] = true;
    } catch (\Throwable $e) {
        $db['error'] = Config::$DEBUG ? $e->getMessage() : 'unavailable';
    }
    $healthy = $db['connected'];
    Response::json([
        'status' => $healthy ? 'healthy' : 'degraded',
        'time' => date('c'),
        'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI],
        'cache' => Cache::resolve(),
        'database' => $db,
    ], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
});
PHP . "\n";
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
        return $slug !== '' ? $slug : 'lilaphp';
    }
}

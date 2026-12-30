<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila init [--auth=none|login|full] [--framework=tailwind|bootstrap] [--theme=lila|shadcn|material|bootstrap] [--accent=<palette>] [--icons=material|none] [--react] [--no-ai] [--name=...] [--force] [--yes]`
 *
 * Scaffolds a minimal LilaPHP project with only the requested pieces.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Init extends Command
{
    use PicksTheme;

    /**
     * Browser runtime files copied from the package into the project's public/js/.
     *
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public static function runtimeAssets(): array
    {
        return ['bluebird-client.js', 'tailwind.js'];
    }

    /**
     * Runs `php cli.php init`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php init --auth=full --theme=lila
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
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

        [$uiFramework, $uiTheme, $uiAccent] = $this->pickTheme(
            (string) ($this->option($args, 'framework') ?: ''),
            (string) ($this->option($args, 'theme') ?: ''),
            (string) ($this->option($args, 'accent') ?: '')
        );

        // Material Icons (Google font, icon() / <x-icon>): recommended with material, optional with the rest.
        $iconsOpt = strtolower(trim((string) ($this->option($args, 'icons') ?: '')));
        if (in_array($iconsOpt, ['material', 'none'], true)) {
            $uiIcons = $iconsOpt;
        } elseif ($this->assumeYes) {
            $uiIcons = $uiTheme === 'material' ? 'material' : 'none';
        } else {
            $uiIcons = $this->confirm($this->t(
                '¿Usar Material Icons (icon(), <x-icon>, íconos en menús y botones)?',
                'Use Material Icons (icon(), <x-icon>, icons in menus and buttons)?'
            ), $uiTheme === 'material') ? 'material' : 'none';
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
            '.env_example' => $this->envTemplate($pkg, $appName, $slug, $uiFramework, $uiTheme, $uiAccent, $uiIcons),
            'app/ui/assets/app.css' => $this->appCssTemplate($root, $uiFramework),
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
            $this->writeEnv(['APP_KEY' => KeyGen::newKey(), 'UI_FRAMEWORK' => $uiFramework, 'UI_THEME' => $uiTheme, 'UI_ACCENT' => $uiAccent, 'UI_ICONS' => $uiIcons]);
            $this->success(".env (APP_KEY, UI_FRAMEWORK={$uiFramework}, UI_THEME={$uiTheme}, UI_ACCENT={$uiAccent}, UI_ICONS={$uiIcons})");
        }

        Config::set('APP_NAME', $appName);
        Config::set('UI_FRAMEWORK', $uiFramework);
        Config::set('UI_THEME', $uiTheme);
        Config::set('UI_ACCENT', $uiAccent);
        Config::set('UI_ICONS', $uiIcons);

        if ($withReact) {
            $reactArgs = $force ? ['--force'] : [];
            (new ReactInit())->run($reactArgs);
        }

        if ($withAi) {
            $this->copyAiGuides($pkg, $root, $force);
        }

        if (!$this->hasFlag($args, 'no-ide') && (new Ide())->generate()) {
            $this->success('.vscode/ ' . $this->t('(autocompletado de <x-*>)', '(<x-*> autocomplete)'));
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

    /**
     * Copies AGENTS.md and the AI skills.
     *
     * @param string $pkg
     * @param string $root
     * @param bool $force
     */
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

    /**
     * Code of public/index.php.
     *
     * @return string
     */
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

    /**
     * Code of cli.php.
     *
     * @return string
     */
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

    /**
     * Text of .env_example with the chosen options.
     *
     * @param string $pkg
     * @param string $appName
     * @param string $slug
     * @param string $uiFramework
     * @param string $uiTheme
     * @param string $uiAccent
     * @param string $uiIcons
     * @return string
     */
    private function envTemplate(string $pkg, string $appName, string $slug, string $uiFramework = 'tailwind', string $uiTheme = 'lila', string $uiAccent = 'blue', string $uiIcons = 'none'): string
    {
        $example = $pkg . '/.env_example';
        $raw = is_file($example)
            ? (string) file_get_contents($example)
            : "APP_NAME=LilaPHP\nAPP_ENV=development\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\nAPP_LANG=es\nHOST=127.0.0.1\nPORT=8000\nSERVICE_NAME=lilaphp\nUI_FRAMEWORK=tailwind\nUI_THEME=lila\nUI_ACCENT=blue\nUI_ICONS=none\nAPP_KEY=\nDB_TYPE=sqlite\nDB_FILE=storage/database/app.sqlite\n";

        $quotedName = preg_match('/[\s#"\']/', $appName) ? '"' . str_replace('"', '\"', $appName) . '"' : $appName;
        $raw = (string) preg_replace('/^APP_NAME=.*$/m', 'APP_NAME=' . $quotedName, $raw);
        $raw = (string) preg_replace('/^SERVICE_NAME=.*$/m', 'SERVICE_NAME=' . $slug, $raw);
        foreach (['UI_FRAMEWORK' => $uiFramework, 'UI_THEME' => $uiTheme, 'UI_ACCENT' => $uiAccent, 'UI_ICONS' => $uiIcons] as $key => $value) {
            if (preg_match('/^' . $key . '=.*$/m', $raw)) {
                $raw = (string) preg_replace('/^' . $key . '=.*$/m', $key . '=' . $value, $raw);
            } elseif (preg_match('/^UI_ACCENT=.*$/m', $raw)) {
                $raw = (string) preg_replace('/^(UI_ACCENT=.*)$/m', "\$1\n{$key}={$value}", $raw, 1);
            } else {
                $raw .= "\n{$key}={$value}\n";
            }
        }
        return $raw;
    }

    /**
     * Creates .gitignore or adds the missing rules.
     *
     * @param string $file
     * @param bool $force
     */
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

    /**
     * Text of .gitignore.
     *
     * @return string
     */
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

    /**
     * Code of app/ui/assets/app.css.
     *
     * @param string $root
     * @param string $framework
     * @return string
     */
    private function appCssTemplate(string $root, string $framework = 'tailwind'): string
    {
        if ($framework === 'bootstrap') {
            return <<<'CSS'
/*
 * Your styles. They load after Bootstrap 5.3 and the core theme, so you can override any --bs-* variable, e.g.
 *   body { --bs-primary: #0d9488; --bs-primary-rgb: 13, 148, 136; }
 * In production `php cli.php css:build` joins the theme and this file in public/css/app.css.
 */
CSS . "\n";
        }
        $coreSource = is_dir($root . '/vendor/seip25/lila-php/_core')
            ? '@source "../../../vendor/seip25/lila-php/_core";'
            : '@source "../../../_core";';

        return <<<CSS
/*
 * Tailwind CSS v4 entry point.
 * The core theme (UI_THEME=lila|shadcn|material) loads before these rules and UI_ACCENT
 * picks its palette. To use your own colors, override the tokens, e.g.
 *   material:      [data-accent] { --mdl-primary: #009688; --mdl-primary-rgb: 0, 150, 136; --mdl-accent: #ff5722; }
 *   lila / shadcn: [data-accent] { --lila-accent: #0ea5e9; --lila-accent-hover: #0284c7; --lila-accent-fg: #fff; }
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

    /**
     * Code of app/ui/layouts/admin.php for a new project.
     *
     * @param string $appName Name of the app.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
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
// Material Icons per link (shown when UI_ICONS=material).
\$icons = ['/dashboard' => 'dashboard', '/profile' => 'security', '/admin' => 'admin_panel_settings'];
// Hide links the desktop build excludes (desktop/routes.php); always true on the web.
\$links = array_filter(\$links, static fn (string \$label, string \$href): bool => route_enabled(\$href), ARRAY_FILTER_USE_BOTH);
?>
<!DOCTYPE html>
<html lang="<?= e(config('APP_LANG', 'es')) ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= \$head ?>
    <?= \\Core\\View::styles() ?>
</head>
<body <?= \$bodyAttrs ?> class="app-body">
    <header class="app-header">
        <nav class="flex h-14 items-center gap-3 px-4">
            <a href="/dashboard" data-no-active class="app-brand">
                <span><?= e(config('APP_NAME', '{$appName}')) ?></span>
            </a>
            <div class="ml-auto flex items-center gap-2 text-sm">
                <div class="hidden md:block"><x-theme-switch /></div>
                <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Tema"><?= icon('dark_mode', '◐') ?></button>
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
                   <?= is_active(\$href, \$href === '/dashboard' || \$href === '/admin') ? 'aria-current="page"' : '' ?>><?= icon(\$icons[\$href] ?? 'chevron_right') ?><span><?= e(\$label) ?></span></a>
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

    /**
     * Code of app/ui/layouts/app.php.
     *
     * @param string $appName
     * @param string $auth
     * @return string
     */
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
    <?= \\Core\\View::styles() ?>
</head>
<body <?= \$bodyAttrs ?> class="app-body">
    <header class="app-header">
        <nav class="mx-auto flex h-14 max-w-6xl items-center justify-between px-4 sm:px-6">
            <a href="/" data-no-active class="app-brand"><?= e(config('APP_NAME', '{$appName}')) ?></a>
            <div class="flex items-center gap-4">
{$navLinks}
                <div class="hidden md:block"><x-theme-switch /></div>
                <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Tema"><?= icon('dark_mode', '◐') ?></button>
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

    /**
     * Code of the home page.
     *
     * @param string $appName
     * @param string $auth
     * @param bool $withReact
     * @return string
     */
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
<section class="hero">
    <h1 class="hero-title">
        <?= e(config('APP_NAME', '{$appName}')) ?>
    </h1>
    <p class="hero-lead">
        Proyecto minimalista listo. Editá <code class="font-mono">app/pages/index.php</code> para empezar.
    </p>
    <div class="hero-actions">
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

    /**
     * Code of app/models/User.php.
     *
     * @return string
     */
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

    /**
     * Code of app/middleware/Auth.php.
     *
     * @return string
     */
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

    /**
     * Code of the login page, with the 2FA step.
     *
     * @param bool $fullAuth
     * @return string
     */
    private function loginPage(bool $fullAuth): string
    {
        $links = $fullAuth
            ? "\n            <div class=\"card-footer auth-links\">\n                <x-button href=\"/register\" variant=\"flat-primary\" size=\"sm\">Crear cuenta</x-button>\n                <x-button href=\"/forgot\" variant=\"flat-primary\" size=\"sm\">Olvidé mi contraseña</x-button>\n            </div>"
            : '';

        return <<<PHP
<?php

use Core\Auth;
use Core\Cache;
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

    // The session never holds totp_secret (Auth::SENSITIVE): read the 2FA state from the database.
    \$uid = Auth::id();
    \$twoFactor = DB::fetch('SELECT totp_enabled, totp_secret FROM users WHERE id = ? LIMIT 1', [\$uid]);
    if (!empty(\$twoFactor['totp_enabled']) && !empty(\$twoFactor['totp_secret'])) {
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

    // 6 digits can be guessed by trying: 10 attempts every 5 minutes per account.
    if (Cache::increment('2fa:' . \$user['id'], 300) > 10) {
        fail('Demasiados intentos. Probá de nuevo en unos minutos.');
    }

    \$ok = Otp::verifyOnce((string) \$user['totp_secret'], \$code);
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
    Cache::delete('2fa:' . \$user['id']);
    Auth::login(\$user, 'users');
    redirect(Auth::intended('/dashboard'), '¡Bienvenido!');
});

\$pending = Session::get('_pending_2fa');
\$step2fa = input('step') === '2fa' && is_array(\$pending) && (int) (\$pending['exp'] ?? 0) >= time();
?>
<div class="auth-page">
    <section class="card auth-card">
        <?php if (\$step2fa): ?>
            <div class="auth-header">
                <?php if (\Core\View::iconsEnabled()): ?><span class="auth-icon"><?= icon('verified_user') ?></span><?php endif; ?>
                <h1 class="auth-title">Verificación en dos pasos</h1>
                <p class="auth-subtitle">Ingresá el código de 6 dígitos de tu app autenticadora o un código de recuperación.</p>
            </div>
            <x-form action="verify2fa" loading="Verificando..." :toast="false">
                <x-input name="code" label="Código" inputmode="numeric" autocomplete="one-time-code" autofocus required />
                <x-button type="submit" class="auth-submit">Verificar</x-button>
            </x-form>
            <div class="card-footer auth-links">
                <x-button href="/login" variant="flat-primary" size="sm">Volver</x-button>
            </div>
        <?php else: ?>
            <div class="auth-header">
                <?php if (\Core\View::iconsEnabled()): ?><span class="auth-icon"><?= icon('lock') ?></span><?php endif; ?>
                <h1 class="auth-title">Ingresar</h1>
                <p class="auth-subtitle">Accedé a tu cuenta para continuar.</p>
            </div>
            <x-form action="login" loading="Ingresando..." :toast="false">
                <x-input name="email" label="Email" type="email" autocomplete="email" required />
                <x-input name="password" label="Contraseña" type="password" autocomplete="current-password" required />
                <x-button type="submit" class="auth-submit">Ingresar</x-button>
            </x-form>{$links}
        <?php endif; ?>
    </section>
</div>
PHP . "\n";
    }

    /**
     * Code of the register page.
     *
     * @return string
     */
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

    Auth::login(DB::fetch('SELECT * FROM users WHERE id = ?', [$id]) ?? [], 'users');
    redirect('/dashboard', 'Cuenta creada. ¡Bienvenido!');
});
?>
<div class="auth-page">
    <section class="card auth-card">
        <div class="auth-header">
            <?php if (\Core\View::iconsEnabled()): ?><span class="auth-icon"><?= icon('person_add') ?></span><?php endif; ?>
            <h1 class="auth-title">Crear cuenta</h1>
            <p class="auth-subtitle">Completá tus datos para empezar.</p>
        </div>
        <x-form action="register" loading="Creando..." :toast="false">
            <x-input name="name" label="Nombre" autocomplete="name" required />
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="new-password" hint="Mínimo 8 caracteres" required />
            <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
            <x-button type="submit" class="auth-submit">Crear cuenta</x-button>
        </x-form>
        <div class="card-footer auth-links">
            <x-button href="/login" variant="flat-primary" size="sm">Ya tengo cuenta</x-button>
        </div>
    </section>
</div>
PHP . "\n";
    }

    /**
     * Code of the page that sends the reset link.
     *
     * @return string
     */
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
    if (!Security::rateLimit(5, 600, 'forgot')) {
        fail('Demasiados pedidos. Probá de nuevo en unos minutos.');
    }
    $email = strtolower(trim((string) $data['email']));
    $user = DB::fetch('SELECT id, name, email, password FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL LIMIT 1', [$email]);

    if ($user !== null) {
        $token = Security::signToken([
            'purpose' => 'password_reset',
            'uid' => $user['id'],
            // Tied to the current password: once it changes, the link stops working (single use).
            'pw' => substr(hash('sha256', (string) $user['password']), 0, 24),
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
<div class="auth-page">
    <section class="card auth-card">
        <div class="auth-header">
            <?php if (\Core\View::iconsEnabled()): ?><span class="auth-icon"><?= icon('lock_reset') ?></span><?php endif; ?>
            <h1 class="auth-title">Recuperar contraseña</h1>
            <p class="auth-subtitle">Te enviamos un enlace para elegir una nueva.</p>
        </div>
        <x-form action="forgot" loading="Enviando..." reset>
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-button type="submit" class="auth-submit">Enviar instrucciones</x-button>
        </x-form>
        <div class="card-footer auth-links">
            <x-button href="/login" variant="flat-primary" size="sm">Volver a ingresar</x-button>
        </div>
    </section>
</div>
PHP . "\n";
    }

    /**
     * Code of the page that sets the new password.
     *
     * @return string
     */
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
    $user = DB::fetch('SELECT password FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$claims['uid']]);
    if ($user === null || !hash_equals(substr(hash('sha256', (string) $user['password']), 0, 24), (string) ($claims['pw'] ?? ''))) {
        fail('Este enlace ya se usó. Pedí uno nuevo.');
    }

    $data = validate(['password' => 'required|min_length:8|confirmed']);
    DB::update('users', ['password' => Security::hashPassword((string) $data['password'])], 'id = ?', [$claims['uid']]);
    redirect('/login', 'Contraseña actualizada. Ya podés ingresar.');
});
?>
<div class="auth-page">
    <section class="card auth-card">
        <div class="auth-header">
            <?php if (\Core\View::iconsEnabled()): ?><span class="auth-icon"><?= icon('password') ?></span><?php endif; ?>
            <h1 class="auth-title">Nueva contraseña</h1>
            <p class="auth-subtitle">Elegí una contraseña de al menos 8 caracteres.</p>
        </div>
        <?php if (!$validToken): ?>
            <x-alert type="danger" title="Enlace inválido">Este enlace venció o no es válido. Solicitá uno nuevo.</x-alert>
            <div class="card-footer auth-links">
                <x-button href="/forgot" variant="flat-primary" size="sm">Solicitar nuevo enlace</x-button>
            </div>
        <?php else: ?>
            <x-form action="reset" loading="Actualizando..." :toast="false">
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <x-input name="password" label="Nueva contraseña" type="password" autocomplete="new-password" required />
                <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
                <x-button type="submit" class="auth-submit">Guardar contraseña</x-button>
            </x-form>
        <?php endif; ?>
    </section>
</div>
PHP . "\n";
    }

    /**
     * Code of the dashboard.
     *
     * @param bool $withReact
     * @return string
     */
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

    /**
     * Code of the profile page, with 2FA.
     *
     * @return string
     */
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
        // An open session is not enough to take over the account: ask for the current password too.
        $hash = (string) DB::fetchColumn('SELECT password FROM users WHERE id = ?', [Auth::id()]);
        if (!Security::verifyPassword((string) input('current_password_check', ''), $hash)) {
            fail('Contraseña actual incorrecta.', ['current_password_check' => ['Escribí tu contraseña actual para cambiarla.']]);
        }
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
    // An open session is not enough to remove the second factor.
    $data = validate(['current_password' => 'required']);
    if (!Security::verifyPassword((string) $data['current_password'], (string) ($dbUser['password'] ?? ''))) {
        fail('Contraseña incorrecta.', ['current_password' => ['Contraseña incorrecta.']]);
    }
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
        <x-alert type="success" title="2FA activado: guardá tus códigos de recuperación">
            Cada código sirve una sola vez para ingresar si perdés el celular. No los vas a volver a ver.
        </x-alert>
        <div class="code-box mt-3">
            <div id="recovery-codes" class="grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-sm sm:grid-cols-3"><?php foreach ($recoveryShown as $code): ?><div><?= e($code) ?></div><?php endforeach; ?></div>
        </div>
        <div class="mt-2">
            <x-button variant="flat-primary" size="sm" icon="content_copy" data-copy="#recovery-codes">Copiar códigos</x-button>
        </div>
    </div>
<?php endif; ?>

<div class="grid gap-6 lg:grid-cols-2">
    <x-card title="Datos de la cuenta">
        <x-form action="updateProfile">
            <x-input name="name" label="Nombre" :value="(string) ($dbUser['name'] ?? '')" required />
            <x-input name="password" label="Nueva contraseña (opcional)" type="password" autocomplete="new-password" hint="Dejá vacío para mantener la actual" />
            <x-input name="current_password_check" label="Contraseña actual" type="password" autocomplete="current-password" hint="Solo si vas a cambiarla" />
            <x-button type="submit">Guardar cambios</x-button>
        </x-form>
    </x-card>

    <x-card title="Autenticación en dos pasos (2FA)">
        <?php if ($enabled): ?>
            <div class="mb-4"><x-badge type="success" text="2FA Activo" /></div>
            <p class="mb-4 text-sm muted">Tu cuenta solicita código TOTP al iniciar sesión.</p>
            <x-form action="disable2fa" confirm="¿Desactivar 2FA en tu cuenta?">
                <x-input name="current_password" label="Tu contraseña" type="password" autocomplete="current-password" required />
                <x-button type="submit" variant="soft-danger">Desactivar 2FA</x-button>
            </x-form>
        <?php else: ?>
            <div class="mb-4"><x-badge type="warning" text="2FA Inactivo" /></div>
            <p class="mb-3 text-sm muted"><strong>1.</strong> Escaneá el código con tu app autenticadora (Google Authenticator, Microsoft Authenticator, Authy, 1Password...).</p>
            <div class="mb-3 text-center">
                <x-qr :value="$uri" :size="184" label="Código QR para configurar 2FA" />
            </div>
            <div class="mb-1 flex flex-wrap justify-center gap-1">
                <x-button :href="$uri" variant="flat-primary" size="sm" icon="open_in_new" data-no-router>Abrir en la app</x-button>
                <x-button variant="flat-primary" size="sm" icon="link" :data-copy="$uri">Copiar enlace</x-button>
            </div>
            <p class="mb-2 mt-3 text-sm muted">¿No podés escanear? Cargá esta clave a mano (tipo: basada en tiempo):</p>
            <div class="code-box copy-field mb-5">
                <code><?= e(trim(chunk_split($setupSecret, 4, ' '))) ?></code>
                <x-button variant="flat-primary" size="sm" icon="content_copy" :data-copy="$setupSecret">Copiar</x-button>
            </div>
            <p class="mb-2 text-sm muted"><strong>2.</strong> Ingresá el código de 6 dígitos que muestra la app.</p>
            <x-form action="enable2fa" loading="Verificando...">
                <x-input name="code" label="Código de verificación" inputmode="numeric" autocomplete="one-time-code" required />
                <x-button type="submit" icon="verified_user">Activar 2FA</x-button>
            </x-form>
        <?php endif; ?>
    </x-card>
</div>
PHP . "\n";
    }

    /**
     * Code of the logout route.
     *
     * @return string
     */
    private function logoutRoute(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Core\Auth;
use Core\Request;

Request::GET(function () {
    // Links on other sites cannot sign your users out.
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        redirect('/');
    }
    Auth::logout();
    redirect('/', 'Sesión cerrada.', 'info');
});
PHP . "\n";
    }

    /**
     * Code of /api/health.
     *
     * @return string
     */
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

    /**
     * Name for services: lower case letters, numbers and dashes.
     *
     * @param string $value
     * @return string
     */
    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
        return $slug !== '' ? $slug : 'lilaphp';
    }
}

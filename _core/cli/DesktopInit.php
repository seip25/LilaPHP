<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Desktop;

/**
 * Desktop apps reusing the same `app/` code (offline, local SQLite in AppData).
 *
 *   lila desktop:init [--mode=app|tauri] [--auto-login] [--start=/dashboard] [--update-url=...]
 *   lila desktop:dev     launches local PHP + Edge/Chrome `--app` window (no Rust/Go needed)
 *   lila desktop:build   packages `dist/desktop/` + Inno Setup script (or builds Tauri if present)
 *
 * @link https://seip25.github.io/LilaPHP/desktop.html#modo-liviano
 */
class DesktopInit extends Command
{
    use DesktopWindows;

    /**
     * Runs `php cli.php desktop:init`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php desktop:init --mode=app
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#modo-liviano
     */
    public function run(array $args): int
    {
        $command = strtolower((string) ($_SERVER['argv'][1] ?? 'desktop:init'));
        return match ($command) {
            'desktop:dev' => $this->dev($args),
            'desktop:build' => $this->build($args),
            default => $this->init($args),
        };
    }

    // ------------------------------------------------------------------
    // desktop:init
    // ------------------------------------------------------------------

    /**
     * `desktop:init`.
     *
     * @param array $args
     * @return int
     */
    private function init(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $modeOpt = $this->option($args, 'mode');
        $mode = is_string($modeOpt) && in_array(strtolower($modeOpt), ['app', 'tauri'], true)
            ? strtolower($modeOpt)
            : 'app';

        if ($mode === 'tauri') {
            return $this->initTauri($args);
        }

        $root = Config::$DIR_PROJECT . '/desktop';
        $name = Config::$APP_NAME !== '' ? Config::$APP_NAME : basename(Config::$DIR_PROJECT);
        $slug = $this->slug($name, 'lilaapp');

        $this->banner('desktop:init (app)');
        // desktop:dev keeps the browser profile, logs, sessions and a .secrets copy in desktop/.data/: never commit it.
        $gitignore = Config::$DIR_PROJECT . '/.gitignore';
        foreach (['desktop/.data/', 'desktop/host/', 'desktop/php/*'] as $entry) {
            if (is_file($gitignore) && !preg_match('#^/?' . preg_quote(rtrim($entry, '/*'), '#') . '(/\*?)?$#m', (string) file_get_contents($gitignore))) {
                file_put_contents($gitignore, rtrim((string) file_get_contents($gitignore)) . "\n{$entry}\n");
                $this->success(".gitignore ({$entry})");
            }
        }
        $exists = is_file($root . '/desktop.json');
        if ($exists && !$force) {
            // Re-running on an existing project only refreshes framework-owned files (launcher.php, README.md),
            // so upgrading LilaPHP never overwrites desktop.json, .secrets, seed.php, routes.php, manual.md...
            if (!$this->confirm($this->t(
                'desktop/ ya existe. ¿Actualizar launcher.php y README.md a esta versión de LilaPHP? (tu configuración no se toca; usá --force para regenerar todo)',
                'desktop/ already exists. Refresh launcher.php and README.md to this LilaPHP version? (your config is kept; use --force to regenerate everything)'
            ), true)) {
                $this->info($this->t('Sin cambios.', 'No changes.'));
                return 0;
            }
            $cfg = Desktop::config();
            $name = (string) ($cfg['name'] ?? $name);
            $slug = (string) ($cfg['slug'] ?? $slug);
            foreach (['launcher.php' => $this->launcherScript(), 'README.md' => $this->appReadme($name, $slug)] as $rel => $content) {
                file_put_contents("{$root}/{$rel}", str_replace("\r\n", "\n", $content));
                $this->success("desktop/{$rel}");
            }
            // Recreate user-owned files only when they are missing (deleted, or added by a newer LilaPHP).
            $version = (string) ($cfg['version'] ?? '0.1.0');
            $missing = [
                '.secrets' => fn (): string => $this->safeSecrets(),
                'routes.php' => fn (): string => $this->routesPolicyStub(!empty($cfg['autoLogin']), is_dir(Config::$DIR_APP . '/pages/admin')),
                'seed.php' => fn (): string => $this->seedStub(),
                'manual.md' => fn (): string => $this->manualStub($name),
                'about.md' => fn (): string => $this->aboutStub($name, $version),
                'bootstrap.php' => fn (): string => $this->bootstrapHook(),
                'installer.iss' => fn (): string => $this->innoSetupScript($name, $slug, $version),
            ];
            foreach ($missing as $rel => $make) {
                if (!is_file("{$root}/{$rel}")) {
                    file_put_contents("{$root}/{$rel}", str_replace("\r\n", "\n", $make()));
                    $this->success("desktop/{$rel} " . $this->t('(faltaba)', '(was missing)'));
                }
            }
            return 0;
        }

        $autoLogin = $this->hasFlag($args, 'auto-login')
            ? true
            : $this->confirm($this->t('¿Activar auto-login local en 127.0.0.1 (ideal para apps offline)?', 'Enable local auto-login on 127.0.0.1 (ideal for offline apps)?'), false);

        $startOpt = $this->option($args, 'start');
        $startUrl = is_string($startOpt) && $startOpt !== ''
            ? $startOpt
            : $this->ask($this->t('Ruta inicial al abrir la ventana', 'Start URL when opening window'), $autoLogin ? '/dashboard' : '/');
        // Git Bash (MSYS) rewrites `--start=/x` into `C:/Program Files/Git/x`: undo it.
        if (preg_match('#^/?[A-Za-z]:[/\\\\].*?/Git(/.*)?$#i', $startUrl, $m)) {
            $this->warning($this->t(
                "Git Bash convirtió la ruta en \"{$startUrl}\". Usá --start=//x o MSYS_NO_PATHCONV=1; se usa \"" . ($m[1] ?? '/') . '".',
                "Git Bash rewrote the path to \"{$startUrl}\". Use --start=//x or MSYS_NO_PATHCONV=1; using \"" . ($m[1] ?? '/') . '".'
            ));
            $startUrl = $m[1] ?? '/';
        }
        $startUrl = '/' . ltrim($startUrl, '/');

        $updateUrl = (string) ($this->option($args, 'update-url') ?: $this->ask(
            $this->t('URL de manifest latest.json para updates (opcional)', 'Optional latest.json update manifest URL'),
            ''
        ));

        $desktopJson = [
            'name' => $name,
            'slug' => $slug,
            'version' => '0.1.0',
            'startUrl' => $startUrl,
            'width' => 1280,
            'height' => 820,
            'autoLogin' => $autoLogin,
            'updateUrl' => $updateUrl,
            'browser' => 'auto',
            // Native menu: "go" adds pages to it. Items: {"label", "route", "shortcut"}.
            'menu' => ['go' => [['label' => $this->t('Inicio de la app', 'App home'), 'route' => $startUrl, 'shortcut' => 'Ctrl+1']], 'preferences' => '', 'hide' => []],
            // Names of your own variables of .env that the desktop version needs (`MI_*`). Nothing else is copied.
            'env' => [],
        ];

        $files = [
            'desktop.json' => json_encode($desktopJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            '.secrets' => $this->safeSecrets(),
            'routes.php' => $this->routesPolicyStub($autoLogin, is_dir(Config::$DIR_APP . '/pages/admin')),
            'seed.php' => $this->seedStub(),
            'manual.md' => $this->manualStub($name),
            'about.md' => $this->aboutStub($name, '0.1.0'),
            'bootstrap.php' => $this->bootstrapHook(),
            'launcher.php' => $this->launcherScript(),
            'installer.iss' => $this->innoSetupScript($name, $slug, '0.1.0'),
            'pages/.gitkeep' => '',
            'routes/.gitkeep' => '',
            'database/.gitkeep' => '',
            'php/.gitkeep' => '',
            'README.md' => $this->appReadme($name, $slug),
        ];

        foreach ($files as $rel => $content) {
            $file = "{$root}/{$rel}";
            @mkdir(dirname($file), 0775, true);
            $normalized = str_ends_with($rel, '.vbs') || str_ends_with($rel, '.bat')
                ? $content
                : str_replace("\r\n", "\n", $content);
            file_put_contents($file, $normalized);
            $this->success("desktop/{$rel}");
        }

        $this->line();
        $this->info($this->t('Probar en vivo:', 'Run in dev mode:'));
        $this->line('  php cli.php desktop:dev');
        $this->info($this->t('Empaquetar para distribución:', 'Package for distribution:'));
        $this->line('  php cli.php desktop:build');

        return 0;
    }

    // ------------------------------------------------------------------
    // desktop:dev
    // ------------------------------------------------------------------

    /**
     * `desktop:dev`.
     *
     * @param array $args
     * @return int
     */
    private function dev(array $args): int
    {
        $project = Config::$DIR_PROJECT;
        $launcher = $project . '/desktop/launcher.php';

        if (!is_file($launcher)) {
            if (is_dir($project . '/desktop/src-tauri')) {
                $this->info($this->t('Proyecto Tauri detectado. Ejecutá: cd desktop/src-tauri && cargo tauri dev', 'Tauri project detected. Run: cd desktop/src-tauri && cargo tauri dev'));
                return 0;
            }
            $this->error($this->t('Falta desktop/launcher.php. Ejecutá primero: php cli.php desktop:init', 'Missing desktop/launcher.php. Run `php cli.php desktop:init` first.'));
            return 1;
        }

        $this->banner('desktop:dev');
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $cfg = Desktop::config();
        $host = $this->hasFlag($args, 'edge') ? null : $this->nativeWindow((string) ($cfg['name'] ?? Config::$APP_NAME), (string) ($cfg['version'] ?? '0.1.0'), $args);
        if ($host !== null) {
            $this->info($this->t('La consola queda libre cuando cerrás la ventana.', 'The console is free again when you close the window.'));
            return $this->execShell(escapeshellarg($host . '/' . $this->exeName((string) ($cfg['name'] ?? Config::$APP_NAME)))
                . ' --dev ' . escapeshellarg('--php=' . PHP_BINARY) . ' ' . escapeshellarg('--launcher=' . $launcher));
        }
        return $this->execShell($this->phpCommand() . ' ' . escapeshellarg($launcher) . ' --dev');
    }

    // ------------------------------------------------------------------
    // desktop:build
    // ------------------------------------------------------------------

    /**
     * `desktop:build`.
     *
     * @param array $args
     * @return int
     */
    private function build(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $project = Config::$DIR_PROJECT;
        if (is_dir($project . '/desktop/src-tauri') && (!is_file($project . '/desktop/desktop.json') || $this->hasFlag($args, 'tauri'))) {
            return $this->buildTauri($args);
        }

        $jsonFile = $project . '/desktop/desktop.json';
        if (!is_file($jsonFile)) {
            $this->error($this->t('Primero ejecutá: php cli.php desktop:init', 'First run: php cli.php desktop:init'));
            return 1;
        }

        $this->banner('desktop:build');
        $cfg = Desktop::config();
        $name = (string) ($cfg['name'] ?? Config::$APP_NAME);
        $slug = (string) ($cfg['slug'] ?? 'lilaapp');
        $version = (string) ($cfg['version'] ?? '0.1.0');

        if (!$this->assumeYes && $this->interactive()) {
            $newVersion = trim($this->ask($this->t('Versión del build desktop', 'Desktop build version'), $version));
            if ($newVersion !== '' && $newVersion !== $version) {
                $version = $newVersion;
                $cfg['version'] = $version;
                file_put_contents($jsonFile, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $this->success("desktop/desktop.json (v{$version})");
            }
            $binWin = $project . '/bin/tailwindcss.exe';
            $binUnix = $project . '/bin/tailwindcss';
            if ((is_file($binWin) || is_file($binUnix) || $this->which('tailwindcss') !== null)
                && $this->confirm($this->t('¿Compilar CSS Tailwind (`css:build`) antes de empaquetar?', 'Build Tailwind CSS (`css:build`) before packaging?'), true)
            ) {
                (new CssBuild())->run(['--yes']);
            }
        }

        if (is_file($project . '/package.json') && is_file($project . '/vite.config.ts')) {
            $hasManifest = is_file($project . '/public/build/.vite/manifest.json') || is_file($project . '/public/build/manifest.json');
            if (!$hasManifest && !$this->assumeYes && $this->interactive()
                && $this->confirm($this->t('Se detectó React + Vite sin build en public/build/. ¿Ejecutar `npm run build` ahora?', 'React + Vite detected without public/build/ manifest. Run `npm run build` now?'), true)
            ) {
                $this->execShell('npm run build');
                $hasManifest = is_file($project . '/public/build/.vite/manifest.json') || is_file($project . '/public/build/manifest.json');
            }
            if (!$hasManifest) {
                $this->warning($this->t(
                    'Falta public/build/.vite/manifest.json: ejecutá `npm run build` antes de empaquetar para que `<x-react>` funcione offline.',
                    'Missing public/build/.vite/manifest.json: run `npm run build` before packaging so `<x-react>` works offline.'
                ));
            }
        }

        if (is_file($project . '/public/hot')) {
            $this->info($this->t(
                'Se excluyó public/hot del paquete desktop para cargar los assets locales de public/build/.',
                'Excluded public/hot from desktop bundle so local public/build/ assets are used.'
            ));
        }

        $toStore = $this->hasFlag($args, 'store');
        if ($toStore && PHP_OS_FAMILY !== 'Windows') {
            $this->error($this->t('El paquete de la Microsoft Store se arma en Windows.', 'The Microsoft Store package is built on Windows.'));
            return 1;
        }
        $phpSrc = $project . '/desktop/php';
        if (!is_file($phpSrc . '/php.exe') && !is_file($phpSrc . '/php') && !is_file($phpSrc . '/bin/php') && !$this->hasFlag($args, 'no-php')) {
            $this->copyLocalPhp();
        }
        $host = $this->hasFlag($args, 'edge') ? null : $this->nativeWindow($name, $version, $args);
        if ($toStore && $host === null) {
            $this->error($this->t('El paquete de la Store necesita la ventana nativa.', 'The Store package needs the native window.'));
            return 1;
        }

        $distRoot = $project . '/dist/desktop';
        $appOut = $distRoot . '/app';
        BuildBinary::removeTree($distRoot);
        @mkdir($appOut, 0775, true);

        $this->copyAppForDesktop($project, $appOut);
        foreach (['cache/data', 'logs', 'sessions', 'database', 'uploads', 'backups'] as $dir) {
            $keepDir = "{$appOut}/storage/{$dir}";
            @mkdir($keepDir, 0775, true);
            file_put_contents("{$keepDir}/.gitkeep", '');
        }

        // Write sanitized desktop/.secrets (NEVER copy web .env or server credentials)
        $secretsSource = is_file($project . '/desktop/.secrets') ? $project . '/desktop/.secrets' : Config::envFile();
        $overrides = ['APP_MODE' => 'desktop', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false'];
        // Keep the APP_KEY of desktop/.secrets stable across builds: a new key per release would break
        // Security::encrypt() data, JWTs and OTP recovery codes already stored on users' PCs after an update.
        if ($secretsSource !== Config::envFile()) {
            $desktopKey = (string) (Config::parseEnvFile($secretsSource)['APP_KEY'] ?? '');
            if ($desktopKey !== '') {
                $overrides['APP_KEY'] = $desktopKey;
            }
        }
        $secrets = $secretsSource === Config::envFile() ? $this->safeSecrets($overrides) : Desktop::buildSafeSecrets($secretsSource, $overrides);
        @mkdir($appOut . '/desktop', 0775, true);
        file_put_contents($appOut . '/desktop/.secrets', str_replace("\r\n", "\n", $secrets));
        @unlink($appOut . '/.env');
        // Last check: no value of the web .env may be inside what every customer receives.
        $leaks = $this->leakedSecrets($appOut);
        if ($leaks !== []) {
            BuildBinary::removeTree($distRoot);
            $this->error($this->t('Hay valores secretos de tu .env dentro de la app: no se generó el paquete.', 'There are secret values of your .env inside the app: the package was not created.'));
            foreach ($leaks as $leak) {
                $this->line('  - ' . $leak);
            }
            $this->line('  ' . $this->t('Sacalos de esos archivos (usá env() en el servidor) y repetí.', 'Remove them from those files (use env() on the server) and try again.'));
            return 1;
        }
        $this->success($this->t('dist/desktop/app/ (desktop/.secrets propio; nada del .env adentro)', 'dist/desktop/app/ (its own desktop/.secrets; nothing of .env inside)'));

        // Bundle portable PHP if present in desktop/php/
        $hasPortable = is_file($phpSrc . '/php.exe') || is_file($phpSrc . '/php') || is_file($phpSrc . '/bin/php');
        if ($hasPortable) {
            $phpDst = $distRoot . '/php';
            $this->copyDirectory($phpSrc, $phpDst);
            if (!is_file($phpDst . '/php.ini')) {
                file_put_contents($phpDst . '/php.ini', $this->portableIni());
            }
            $this->success('dist/desktop/php/');
        } else {
            $this->warning($this->t(
                'desktop/php/ no contiene PHP portable: en esta PC usará el PHP del PATH; para distribuir a clientes descomprimí PHP NTS x64 en desktop/php/.',
                'desktop/php/ has no portable PHP: this PC will use PHP from PATH; for end-user distribution unzip portable PHP NTS x64 into desktop/php/.'
            ));
        }

        if ($host !== null) {
            $this->copyWindow($host, $distRoot, $name);
            $this->success('dist/desktop/' . $this->exeName($name) . $this->t(' (abrila con doble clic)', ' (double click to open it)'));
        }

        // Launchers & Windows installer script
        file_put_contents($distRoot . '/start.vbs', $this->startVbs());
        file_put_contents($distRoot . '/start.bat', $this->startBat());
        file_put_contents($distRoot . '/start.sh', str_replace("\r\n", "\n", $this->startSh()));
        @chmod($distRoot . '/start.sh', 0755);

        $issSrc = $project . '/desktop/installer.iss';
        $issContent = is_file($issSrc) ? (string) file_get_contents($issSrc) : '';
        // The installer script that desktop:init wrote opens start.vbs; one edited by hand stays as it is.
        $stock = static fn (string $iss): string => (string) preg_replace(['/^(AppVersion|OutputBaseFilename)=.*$/m', '/\s+/'], ['', ' '], $iss);
        if ($issContent === '' || $stock($issContent) === $stock($this->innoSetupScript($name, $slug, $version))) {
            $issContent = $this->innoSetupScript($name, $slug, $version, $host !== null ? $this->exeName($name) : '');
        }
        $issContent = (string) preg_replace('/^AppVersion=.*$/m', "AppVersion={$version}", $issContent);
        $issContent = (string) preg_replace('/^OutputBaseFilename=.*$/m', "OutputBaseFilename={$slug}-setup-{$version}", $issContent);
        file_put_contents($distRoot . '/installer.iss', $issContent);

        $this->success('dist/desktop/start.vbs · start.bat · start.sh · installer.iss');

        // Update manifest: `url` is the package next to latest.json on the update server (updateUrl's folder).
        $notes = (string) ($this->option($args, 'notes') ?: "Release v{$version}");
        $writeManifest = function (string $package) use ($distRoot, $cfg, $version, $notes): void {
            $updateUrl = Desktop::manifestUrl((string) ($cfg['updateUrl'] ?? ''));
            $base = $updateUrl !== '' ? substr($updateUrl, 0, (int) strrpos($updateUrl, '/') + 1) : '';
            file_put_contents($distRoot . '/latest.json', json_encode([
                'version' => $version,
                'url' => $base . basename($package),
                'sha256' => (string) hash_file('sha256', $package),
                'notes' => $notes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        };

        // Portable update package (app/ only, no PHP runtime): applied by the launcher when the window closes.
        $zipPath = "{$distRoot}/{$slug}-{$version}.zip";
        if ($this->zipDirectory($appOut, $zipPath)) {
            $writeManifest($zipPath);
            $this->success("dist/desktop/{$slug}-{$version}.zip + latest.json " . $this->t('(actualización portable)', '(portable update)'));
        }

        if ($toStore && $host !== null) {
            return $this->storePackage($cfg, $version, $distRoot, $host, $args) ? 0 : 1;
        }

        $iscc = $this->findInnoSetup();
        if ($iscc !== null && $this->confirm($this->t('Inno Setup detectado. ¿Compilar el instalador .exe ahora?', 'Inno Setup detected. Compile .exe installer now?'), false)) {
            $code = $this->execShell(escapeshellarg($iscc) . ' ' . escapeshellarg($distRoot . '/installer.iss'));
            $exePath = "{$distRoot}/{$slug}-setup-{$version}.exe";
            if ($code === 0 && is_file($exePath)) {
                $writeManifest($exePath); // installers also update the bundled PHP: prefer them
                $this->success("dist/desktop/{$slug}-setup-{$version}.exe (SHA-256 + latest.json)");
            }
        }
        if (is_file($distRoot . '/latest.json')) {
            $this->info($this->t(
                'Publicá latest.json y el paquete en la carpeta de updateUrl (' . ($cfg['updateUrl'] ?? '-') . ').',
                'Upload latest.json and the package to the updateUrl folder (' . ($cfg['updateUrl'] ?? '-') . ').'
            ));
        }

        $this->line();
        $this->info($this->t(
            'Para generar el instalador .exe en Windows (Inno Setup): abrí dist/desktop/installer.iss y compilalo. Los datos del usuario quedan seguros en %APPDATA%\\' . $slug,
            'To build a Windows .exe installer (Inno Setup): open and compile dist/desktop/installer.iss. User data stays safe in %APPDATA%\\' . $slug
        ));

        return 0;
    }

    /**
     * `.secrets` made from the web .env, saying which of its variables stay out.
     *
     * @param array<string, string> $overrides
     * @return string
     */
    private function safeSecrets(array $overrides = []): string
    {
        $secrets = Desktop::buildSafeSecrets(Config::envFile(), $overrides);
        $web = is_file(Config::envFile()) ? array_keys(Config::parseEnvFile(Config::envFile())) : [];
        preg_match_all('/^([A-Za-z_][A-Za-z0-9_]*)=/m', $secrets, $m);
        $known = array_keys(Config::parseEnvFile(Config::$DIR_PACKAGE . '/.env_example'));
        $left = array_values(array_diff($web, $m[1], $known, ['SERVICE_NAME', 'PORT']));
        if ($left !== []) {
            $this->info($this->t('No pasan al .secrets del escritorio (si alguna hace falta, agregá su nombre a "env" en desktop.json): ', 'Left out of the desktop .secrets (if one is needed, add its name to "env" in desktop.json): ') . implode(', ', $left));
        }
        return $secrets;
    }

    /**
     * Files of the packaged app that contain a secret value of the web .env (keys, passwords, tokens or unknown variables).
     *
     * @param string $dir
     * @return array<int, string> `VARIABLE → file`.
     */
    private function leakedSecrets(string $dir): array
    {
        $values = [];
        foreach ([Config::envFile(), Config::$DIR_PROJECT . '/deploy/.env.production'] as $file) {
            foreach (is_file($file) ? Config::parseEnvFile($file) : [] as $key => $value) {
                $secret = preg_match('/SECRET|PASSW|PWD|TOKEN|PRIVATE|CREDENTIAL|(^|_)KEY$|_DSN$|WEBHOOK/i', (string) $key) === 1
                    || preg_match('#^[a-z][a-z0-9+.-]*://[^/\s]*@#i', (string) $value) === 1;
                // Short values would match by chance.
                if ($secret && strlen((string) $value) >= 8) {
                    $values[(string) $value] = (string) $key;
                }
            }
        }
        $found = [];
        $files = $values === [] ? [] : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getSize() > 5 * 1048576) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            foreach ($values as $value => $key) {
                if (str_contains($content, (string) $value)) {
                    $found[] = "{$key} → " . str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
                }
            }
        }
        return $found;
    }

    // ------------------------------------------------------------------
    // Lightweight mode templates
    // ------------------------------------------------------------------

    /**
     * Code of the desktop bootstrap file.
     *
     * @return string
     */
    private function bootstrapHook(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Optional desktop-only startup hook (runs once per request in APP_MODE=desktop).
 * Your web code inside `app/` stays clean and unaware of desktop-specific setup.
 *
 * Example:
 *   // \Core\Desktop::autoAuth(); // force auto-login with custom resolver
 */
PHP . "\n";
    }

    /**
     * Code of the launcher (PHP server + browser window).
     *
     * @return string
     */
    private function launcherScript(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

/**
 * LilaPHP lightweight desktop launcher (no Rust/Go compiler required).
 * Starts `php -S` on a free loopback port with persistent AppData storage and opens Edge/Chrome in `--app` mode.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$appDir = dirname(__DIR__);
$publicDir = $appDir . DIRECTORY_SEPARATOR . 'public';
$isDev = in_array('--dev', $argv ?? [], true);
// Started by the native window (<App>.exe): it shows the pages and closes our stdin when it exits.
$isHost = in_array('--host', $argv ?? [], true);

$cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'desktop.json';
$cfg = [];
if (is_file($cfgFile)) {
    // Strip a UTF-8 BOM; an unreadable desktop.json must never silently switch to another data folder.
    $cfg = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($cfgFile)), true);
    if (!is_array($cfg)) {
        fwrite(STDERR, "Invalid desktop/desktop.json: " . json_last_error_msg() . "\n");
        exit(1);
    }
}

$name = (string) ($cfg['name'] ?? 'LilaApp');
$slug = (string) ($cfg['slug'] ?? (strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'lilaapp'));
$startUrl = '/' . ltrim((string) ($cfg['startUrl'] ?? '/'), '/');
$width = max(640, (int) ($cfg['width'] ?? 1280));
$height = max(480, (int) ($cfg['height'] ?? 820));
$preferredBrowser = strtolower((string) ($cfg['browser'] ?? 'auto'));

// Persistent OS user data directory in packaged mode; isolated `desktop/.data` + `desktop/database/` in dev
if ($isDev) {
    $dataDir = __DIR__ . DIRECTORY_SEPARATOR . '.data';
} elseif (!empty($cfg['dataDir'])) {
    $dataDir = (string) $cfg['dataDir'];
} elseif (PHP_OS_FAMILY === 'Windows') {
    $base = getenv('APPDATA') ?: ((getenv('USERPROFILE') ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'AppData' . DIRECTORY_SEPARATOR . 'Roaming');
    $dataDir = rtrim($base, '\\/') . DIRECTORY_SEPARATOR . $slug;
} elseif (PHP_OS_FAMILY === 'Darwin') {
    $home = getenv('HOME') ?: sys_get_temp_dir();
    $dataDir = rtrim($home, '/') . '/Library/Application Support/' . $slug;
} else {
    $xdg = getenv('XDG_DATA_HOME');
    $base = (is_string($xdg) && $xdg !== '') ? rtrim($xdg, '/') : (rtrim(getenv('HOME') ?: sys_get_temp_dir(), '/') . '/.local/share');
    $dataDir = $base . '/' . $slug;
}

foreach (['database', 'backups', 'logs', 'sessions', 'cache', 'uploads', 'browser-profile'] as $sub) {
    $dir = $dataDir . DIRECTORY_SEPARATOR . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

// Every request (ping included) must carry the desktop token: Security::guardDesktop() answers 401 otherwise.
$ping = static function (int $port, string $token): bool {
    $ctx = stream_context_create(['http' => [
        'timeout' => 1,
        'ignore_errors' => true,
        'header' => "X-Desktop-Token: {$token}\r\n",
    ]]);
    $pong = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping", false, $ctx);
    return is_string($pong) && str_contains($pong, '"ok"');
};

// Locate Edge / Chrome / Chromium
$candidates = [];
if (PHP_OS_FAMILY === 'Windows') {
    $pf = getenv('ProgramFiles') ?: 'C:\\Program Files';
    $pf86 = getenv('ProgramFiles(x86)') ?: 'C:\\Program Files (x86)';
    $local = getenv('LOCALAPPDATA') ?: '';
    $edge = [
        "{$pf86}\\Microsoft\\Edge\\Application\\msedge.exe",
        "{$pf}\\Microsoft\\Edge\\Application\\msedge.exe",
        "{$local}\\Microsoft\\Edge\\Application\\msedge.exe",
    ];
    $chrome = [
        "{$pf}\\Google\\Chrome\\Application\\chrome.exe",
        "{$pf86}\\Google\\Chrome\\Application\\chrome.exe",
        "{$local}\\Google\\Chrome\\Application\\chrome.exe",
        "{$pf}\\BraveSoftware\\Brave-Browser\\Application\\brave.exe",
    ];
    $candidates = $preferredBrowser === 'chrome' ? array_merge($chrome, $edge) : array_merge($edge, $chrome);
} elseif (PHP_OS_FAMILY === 'Darwin') {
    $candidates = [
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
    ];
} else {
    foreach (['microsoft-edge', 'google-chrome', 'chromium', 'chromium-browser'] as $bin) {
        $found = trim((string) @shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
        if ($found !== '') {
            $candidates[] = $found;
        }
    }
}

$browser = null;
foreach ($candidates as $path) {
    if ($path !== '' && is_file($path)) {
        $browser = $path;
        break;
    }
}

$profileDir = $dataDir . DIRECTORY_SEPARATOR . 'browser-profile';
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
// The browser runs from the data dir, never from app/: Chromium helper processes outlive the window
// for a few seconds and would keep app/ busy, blocking the folder swap of a portable update.
$openWindow = static function (string $url) use ($browser, $profileDir, $width, $height, $dataDir, $null) {
    return proc_open(
        [
            $browser,
            "--app={$url}",
            "--user-data-dir={$profileDir}",
            "--window-size={$width},{$height}",
            '--new-window',
            '--no-first-run',
            '--no-default-browser-check',
        ],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $bPipes,
        $dataDir
    );
};

// True while a Chromium process still owns the isolated profile (window open).
$profileInUse = static function () use ($profileDir): bool {
    if (PHP_OS_FAMILY === 'Windows') {
        $lock = $profileDir . DIRECTORY_SEPARATOR . 'lockfile';
        if (!is_file($lock)) {
            return false;
        }
        // Chromium holds `lockfile` with FILE_SHARE_READ + DELETE_ON_CLOSE: a write open fails while it runs.
        $h = @fopen($lock, 'a');
        if ($h === false) {
            return true;
        }
        fclose($h);
        return false;
    }
    return is_link($profileDir . '/SingletonLock') || is_file($profileDir . '/SingletonLock');
};

// Single-instance reuse: if a running server responds on desktop.lock, open a window on it instead of spawning another.
// The native window already makes sure that there is only one.
$lockFile = $dataDir . DIRECTORY_SEPARATOR . 'desktop.lock';
if (is_file($lockFile) && !$isHost) {
    $lock = json_decode((string) @file_get_contents($lockFile), true);
    if (is_array($lock) && !empty($lock['port']) && !empty($lock['token']) && $ping((int) $lock['port'], (string) $lock['token'])) {
        $sep = str_contains($startUrl, '?') ? '&' : '?';
        $reuseUrl = 'http://127.0.0.1:' . (int) $lock['port'] . "{$startUrl}{$sep}_desktop_token=" . $lock['token'];
        if ($browser !== null) {
            $proc = $openWindow($reuseUrl);
            if (is_resource($proc)) {
                proc_close($proc);
            }
        } else {
            fwrite(STDOUT, "Existing desktop instance active: {$reuseUrl}\n");
        }
        exit(0);
    }
    @unlink($lockFile);
}

// Pick an available loopback port
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($sock === false) {
    fwrite(STDERR, "Could not bind a free loopback port: {$errstr}\n");
    exit(1);
}
$addr = stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) substr((string) strrchr((string) $addr, ':'), 1);
if ($port <= 0) {
    $port = 48231;
}

$token = bin2hex(random_bytes(32));
$phpBin = PHP_BINARY;
$portableDir = dirname($appDir) . DIRECTORY_SEPARATOR . 'php';
$portableWin = $portableDir . DIRECTORY_SEPARATOR . 'php.exe';
$portableUnix = $portableDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php';
$portableDirect = $portableDir . DIRECTORY_SEPARATOR . 'php';
if (is_file($portableWin)) {
    $phpBin = $portableWin;
} elseif (is_file($portableUnix)) {
    $phpBin = $portableUnix;
} elseif (is_file($portableDirect)) {
    $phpBin = $portableDirect;
}

$phpArgs = [$phpBin];
$portableIni = $portableDir . DIRECTORY_SEPARATOR . 'php.ini';
$portableExt = $portableDir . DIRECTORY_SEPARATOR . 'ext';
if (is_file($portableIni) && ($phpBin === $portableWin || $phpBin === $portableUnix || $phpBin === $portableDirect)) {
    $phpArgs[] = '-c';
    $phpArgs[] = $portableIni;
    if (is_dir($portableExt)) {
        $phpArgs[] = '-d';
        $phpArgs[] = 'extension_dir=' . $portableExt;
    }
}
array_push($phpArgs, '-S', "127.0.0.1:{$port}", '-t', $publicDir, $publicDir . DIRECTORY_SEPARATOR . 'index.php');

$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['APP_MODE'] = 'desktop';
$env['APP_ENV'] = $isDev ? 'development' : 'production';
$env['APP_DEBUG'] = $isDev ? 'true' : 'false';
$env['DATA_DIR'] = $dataDir;
$env['DESKTOP_TOKEN'] = $token;
$env['LILA_AUTO_MIGRATE'] = 'true';
$env['PORT'] = (string) $port;
if ($isDev) {
    $devDbDir = __DIR__ . DIRECTORY_SEPARATOR . 'database';
    if (!is_dir($devDbDir)) {
        @mkdir($devDbDir, 0775, true);
    }
    $env['DB_FILE'] = 'desktop/database/desktop.sqlite';
}

$logFile = $dataDir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'desktop-server.log';
$serverProc = proc_open(
    $phpArgs,
    [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ],
    $pipes,
    $appDir,
    $env
);

if (!is_resource($serverProc)) {
    fwrite(STDERR, "Failed to start local PHP server.\n");
    exit(1);
}

$shutdown = static function () use (&$serverProc, $lockFile): void {
    @unlink($lockFile);
    if (!is_resource($serverProc)) {
        return;
    }
    $status = proc_get_status($serverProc);
    if (!empty($status['running'])) {
        if (PHP_OS_FAMILY === 'Windows' && !empty($status['pid'])) {
            @exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' >NUL 2>&1');
        } else {
            @proc_terminate($serverProc);
        }
    }
    @proc_close($serverProc);
    $serverProc = null;
};

register_shutdown_function($shutdown);

// Wait for server /_lila/ping
$ready = false;
for ($i = 0; $i < 80; $i++) {
    if ($ping($port, $token)) {
        $ready = true;
        break;
    }
    usleep(125000);
}

if ($ready) {
    @file_put_contents($lockFile, json_encode(['port' => $port, 'token' => $token, 'pid' => getmypid()]));
}

if (!$ready) {
    fwrite(STDERR, "PHP server did not respond on 127.0.0.1:{$port}. Check {$logFile}\n");
    $shutdown();
    exit(1);
}

$sep = str_contains($startUrl, '?') ? '&' : '?';
$launchUrl = "http://127.0.0.1:{$port}{$startUrl}{$sep}_desktop_token={$token}";

if ($isHost) {
    $info = @file_get_contents("http://127.0.0.1:{$port}/_lila/desktop/info", false, stream_context_create(['http' => [
        'timeout' => 10,
        'ignore_errors' => true,
        'header' => "X-Desktop-Token: {$token}\r\n",
    ]]));
    $info = json_decode((string) $info, true);
    fwrite(STDOUT, 'LILA_HOST ' . json_encode(
        ['url' => $launchUrl, 'base' => "http://127.0.0.1:{$port}", 'token' => $token, 'dataDir' => $dataDir] + (is_array($info) ? $info : []),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ) . "\n");
    fflush(STDOUT);
    // Returns false when the window closes, or when it is killed.
    while (fgets(STDIN) !== false) {
    }
} elseif ($browser === null) {
    fwrite(STDOUT, "Open in browser: {$launchUrl}\nPress Ctrl+C to quit.\n");
    while (true) {
        $st = proc_get_status($serverProc);
        if (empty($st['running'])) {
            break;
        }
        sleep(1);
    }
    $shutdown();
    exit(0);
} else {
    $browserProc = $openWindow($launchUrl);
    if (is_resource($browserProc)) {
        proc_close($browserProc);
    }

    // Chromium may hand the window to an already-running process of the same profile and exit at once:
    // keep the PHP server alive until the profile is released (all app windows closed).
    sleep(1);
    while ($profileInUse()) {
        $st = proc_get_status($serverProc);
        if (empty($st['running'])) {
            break;
        }
        sleep(1);
    }
}

$shutdown();

// Apply an update staged by POST /_lila/desktop/update (Core\Desktop::downloadUpdate) now that the window is closed.
$pendingFile = $dataDir . DIRECTORY_SEPARATOR . 'updates' . DIRECTORY_SEPARATOR . 'pending.json';
$pending = is_file($pendingFile) ? json_decode((string) @file_get_contents($pendingFile), true) : null;
if (is_array($pending) && !empty($pending['file']) && is_file((string) $pending['file'])
    && hash_equals(strtolower((string) ($pending['sha256'] ?? '')), (string) hash_file('sha256', (string) $pending['file']))) {
    $pkg = (string) $pending['file'];
    $updLog = $dataDir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'desktop-update.log';
    // Keep the package for a retry on the next close (max 3 attempts), unless it is applied.
    $pending['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;
    if ($pending['attempts'] >= 3) {
        @unlink($pendingFile);
    } else {
        @file_put_contents($pendingFile, json_encode($pending, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    if (in_array($pending['type'] ?? '', ['exe', 'msi'], true) && PHP_OS_FAMILY === 'Windows') {
        // Inno Setup closes nothing of ours (server already stopped) and reopens the app itself ([Run] Check: WizardSilent).
        $cmd = ($pending['type'] === 'msi')
            ? 'start "" msiexec /i "' . $pkg . '" /qn'
            : 'start "" "' . $pkg . '" /VERYSILENT /SUPPRESSMSGBOXES /NORESTART';
        @unlink($pendingFile); // the installer reports its own errors
        pclose(popen($cmd, 'r'));
        @file_put_contents($updLog, date('c') . " installer started for {$pending['version']}\n", FILE_APPEND);
        exit(0);
    }
    if (($pending['type'] ?? '') === 'zip') {
        // Portable update: the zip holds the new app/ folder contents. This launcher runs from app/ and on
        // Windows PHP keeps its own script open, so app/ cannot be renamed from here: a small updater copied
        // to DATA_DIR/updates swaps the folders once we exit, then reopens the app.
        $updater = $dataDir . DIRECTORY_SEPARATOR . 'updates' . DIRECTORY_SEPARATOR . 'apply-update.php';
        file_put_contents($updater, <<<'UPDATER'
<?php
// Generated by the LilaPHP desktop launcher: applies a portable (.zip) update. Safe to delete.
[, $pendingFile, $appDir, $updLog, $phpJson, $window] = $argv + array_fill(0, 6, '');
$pending = json_decode((string) @file_get_contents($pendingFile), true);
if (!is_array($pending) || !is_file((string) ($pending['file'] ?? ''))) {
    exit(1);
}
$pkg = (string) $pending['file'];
$newDir = $appDir . '.new';
$oldDir = $appDir . '.old';
$rm = static function (string $dir) use (&$rm): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
};
// The launcher, the stopped server and browser helpers release app/ a moment after exiting: retry.
$move = static function (string $from, string $to): bool {
    for ($i = 0; $i < 120; $i++) {
        if (@rename($from, $to)) {
            return true;
        }
        usleep(250000);
    }
    return false;
};
chdir(dirname($appDir));
$rm($newDir);
$rm($oldDir);
$ok = false;
$why = '';
try {
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        $ok = $zip->open($pkg) === true && $zip->extractTo($newDir);
        $zip->close();
    } else {
        $ok = (new PharData($pkg))->extractTo($newDir, null, true);
    }
    $why = $ok ? '' : 'extract failed';
    if ($ok && !is_file($newDir . '/public/index.php')) {
        [$ok, $why] = [false, 'package has no public/index.php'];
    }
    if ($ok && !$move($appDir, $oldDir)) {
        [$ok, $why] = [false, "cannot rename {$appDir} (folder in use?)"];
    }
    if ($ok && !$move($newDir, $appDir)) {
        $move($oldDir, $appDir);
        [$ok, $why] = [false, 'cannot move the new version into place'];
    }
} catch (Throwable $e) {
    [$ok, $why] = [false, $e->getMessage()];
}
@file_put_contents($updLog, date('c') . ' zip update to ' . ($pending['version'] ?? '?')
    . ($ok ? ' applied' : " FAILED: {$why} (kept current version, attempt " . ($pending['attempts'] ?? 1) . '/3)') . "\n", FILE_APPEND);
if ($ok) {
    @unlink($pendingFile);
    $rm($oldDir);
    @unlink($pkg);
} else {
    $rm($newDir);
}
// Reopen the app (updated or not): its window, or the same PHP binary and flags as before.
if ($window !== '' && is_file($window)) {
    pclose(popen('start "" "' . $window . '"', 'r'));
    exit;
}
$php = json_decode((string) base64_decode($phpJson), true) ?: [PHP_BINARY];
$cmd = implode(' ', array_map('escapeshellarg', array_merge($php, [$appDir . DIRECTORY_SEPARATOR . 'desktop' . DIRECTORY_SEPARATOR . 'launcher.php'])));
PHP_OS_FAMILY === 'Windows' ? pclose(popen('start "" /B ' . $cmd, 'r')) : exec($cmd . ' > /dev/null 2>&1 &');
UPDATER);
        $phpPrefix = array_slice($phpArgs, 0, (int) array_search('-S', $phpArgs, true));
        $cmd = implode(' ', array_map('escapeshellarg', array_merge($phpPrefix, [$updater, $pendingFile, $appDir, $updLog, base64_encode((string) json_encode($phpPrefix)), $isHost ? (string) getenv('LILA_HOST_EXE') : ''])));
        chdir($dataDir);
        PHP_OS_FAMILY === 'Windows' ? pclose(popen('start "" /B ' . $cmd, 'r')) : exec('nohup ' . $cmd . ' > /dev/null 2>&1 &');
        exit(0);
    }
}
PHP . "\n";
    }

    /**
     * Script of the Windows installer.
     *
     * @param string $name
     * @param string $slug
     * @param string $version
     * @param string $exe Native window; empty = start.vbs.
     * @return string
     */
    private function innoSetupScript(string $name, string $slug, string $version, string $exe = ''): string
    {
        $file = $exe !== '' ? "{app}\\{$exe}" : 'wscript.exe';
        $params = $exe !== '' ? '' : ' Parameters: """{app}\\start.vbs""";';
        $program = $exe !== '' ? "Source: \"{$exe}\"; DestDir: \"{app}\"; Flags: ignoreversion\nSource: \"*.dll\"; DestDir: \"{app}\"; Flags: ignoreversion" : 'Source: "start.vbs"; DestDir: "{app}"; Flags: ignoreversion';
        // Stable GUID per app slug: Inno Setup recognizes later installers as updates of the same app.
        $guid = strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('lilaphp-desktop:' . $slug), 4)));
        return <<<ISS
; Inno Setup script for {$name} (LilaPHP Desktop)
; User data lives in %APPDATA%\\{$slug} and is NEVER touched on install, update or uninstall.
; Silent update (used by /_lila/desktop/update): setup.exe /VERYSILENT /SUPPRESSMSGBOXES /NORESTART

[Setup]
AppId={{{$guid}}
AppName={$name}
AppVersion={$version}
DefaultDirName={localappdata}\\Programs\\{$slug}
DefaultGroupName={$name}
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
OutputDir=.
OutputBaseFilename={$slug}-setup-{$version}
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
CloseApplications=yes
RestartApplications=no

[Languages]
Name: "spanish"; MessagesFile: "compiler:Languages\\Spanish.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"

[InstallDelete]
; Replace the whole app/ folder on update so pages/routes removed in the new version disappear.
Type: filesandordirs; Name: "{app}\\app"

[Files]
Source: "app\\*"; DestDir: "{app}\\app"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "php\\*"; DestDir: "{app}\\php"; Flags: ignoreversion recursesubdirs createallsubdirs skipifsourcedoesntexist
{$program}
Source: "start.bat"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{group}\\{$name}"; Filename: "{$file}";{$params} WorkingDir: "{app}"
Name: "{autodesktop}\\{$name}"; Filename: "{$file}";{$params} WorkingDir: "{app}"

[Run]
Filename: "{$file}";{$params} Description: "Abrir {$name}"; Flags: nowait postinstall skipifsilent
; Silent auto-update: reopen the app when the new version is installed.
Filename: "{$file}";{$params} Flags: nowait; Check: WizardSilent
ISS . "\n";
    }

    /**
     * Launcher for Windows without a console window.
     *
     * @return string
     */
    private function startVbs(): string
    {
        return <<<'VBS'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
baseDir = fso.GetParentFolderName(WScript.ScriptFullName)
phpExe = baseDir & "\php\php.exe"
phpIni = baseDir & "\php\php.ini"
phpExt = baseDir & "\php\ext"
launcher = baseDir & "\app\desktop\launcher.php"
shell.CurrentDirectory = baseDir & "\app"
If fso.FileExists(phpExe) Then
  cmd = """" & phpExe & """"
  If fso.FileExists(phpIni) Then
    cmd = cmd & " -c """ & phpIni & """"
  End If
  If fso.FolderExists(phpExt) Then
    cmd = cmd & " -d ""extension_dir=" & phpExt & """"
  End If
  cmd = cmd & " """ & launcher & """"
Else
  cmd = "php """ & launcher & """"
End If
shell.Run cmd, 0, False
VBS . "\r\n";
    }

    /**
     * Code of desktop/routes.php.
     *
     * @param bool $autoLogin
     * @param bool $hasAdmin
     * @return string
     */
    private function routesPolicyStub(bool $autoLogin, bool $hasAdmin = false): string
    {
        $exclude = [];
        if ($autoLogin) {
            // Single local user signed in automatically: account pages make no sense offline.
            array_push($exclude, 'login', 'register', 'forgot', 'reset', 'reset/*', 'logout');
        }
        if ($hasAdmin) {
            // The /admin backend (users, roles, 2FA, server metrics) stays in the web/server build.
            array_push($exclude, 'admin', 'admin/*');
        }
        $list = $exclude === [] ? '[]' : "[\n        '" . implode("',\n        '", $exclude) . "',\n    ]";
        return <<<PHP
<?php

/**
 * Desktop route visibility policy (evaluated when APP_MODE=desktop).
 * Globs over the URL path without the leading slash: 'admin/*', 'api/*', 'reports/??'.
 * `exclude` wins over `include`; excluded paths answer 404 in the desktop app.
 * `desktop/pages/` and `desktop/routes/` always take precedence over `app/`.
 */
return [
    'include' => ['*'],
    'exclude' => {$list},
];
PHP . "\n";
    }

    /**
     * Code of desktop/seed.php.
     *
     * @return string
     */
    private function seedStub(): string
    {
        return <<<'PHP'
<?php

/**
 * Runs automatically once when the Desktop SQLite database is first initialized.
 * Example: seed default chart of accounts, settings, or catalog items.
 */
PHP . "\n";
    }

    /**
     * Text of desktop/manual.md.
     *
     * @param string $name
     * @return string
     */
    private function manualStub(string $name): string
    {
        return <<<MD
# Manual de {$name}

## Primeros pasos

- Usá el menú lateral para navegar entre módulos.
- Los datos se almacenan localmente en SQLite WAL con respaldos automáticos antes de cada actualización.

## Respaldos y actualizaciones

- Podés crear una copia cuando quieras desde **Archivo → Crear copia de seguridad**.
MD . "\n";
    }

    /**
     * Text of desktop/about.md.
     *
     * @param string $name
     * @param string $version
     * @return string
     */
    private function aboutStub(string $name, string $version): string
    {
        return <<<MD
# {$name}

Escribí acá de qué se trata la app, quién la hace y cómo pedir ayuda. La versión se muestra sola abajo.
MD . "\n";
    }

    /**
     * Path of the Inno Setup compiler, or null.
     *
     * @return string|null
     */
    private function findInnoSetup(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $candidates = [
            (getenv('ProgramFiles(x86)') ?: 'C:\\Program Files (x86)') . '\\Inno Setup 6\\ISCC.exe',
            (getenv('ProgramFiles') ?: 'C:\\Program Files') . '\\Inno Setup 6\\ISCC.exe',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return $this->which('ISCC');
    }

    /**
     * Launcher for Windows with a console.
     *
     * @return string
     */
    private function startBat(): string
    {
        return <<<'BAT'
@echo off
cd /d "%~dp0"
if exist "php\php.exe" (
  "php\php.exe" -c "php\php.ini" -d "extension_dir=%~dp0php\ext" "app\desktop\launcher.php"
) else (
  php "app\desktop\launcher.php"
)
BAT . "\r\n";
    }

    /**
     * Launcher for macOS and Linux.
     *
     * @return string
     */
    private function startSh(): string
    {
        return <<<'SH'
#!/usr/bin/env bash
DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$DIR/app"
if [ -x "$DIR/php/bin/php" ]; then
  exec "$DIR/php/bin/php" "$DIR/app/desktop/launcher.php"
elif [ -x "$DIR/php/php" ]; then
  exec "$DIR/php/php" "$DIR/app/desktop/launcher.php"
else
  exec php "$DIR/app/desktop/launcher.php"
fi
SH . "\n";
    }

    /**
     * README of the packaged app.
     *
     * @param string $name
     * @param string $slug
     * @return string
     */
    private function appReadme(string $name, string $slug): string
    {
        return <<<MD
# {$name} — Desktop (Modo liviano)

Ejecuta la misma aplicación PHP de `app/` offline en `127.0.0.1:<puerto libre>` dentro de una ventana Edge/Chrome (`--app`), sin compilar Rust ni Go.

## Probar en desarrollo

```bash
php cli.php desktop:dev
```

## Dónde se guardan los datos

- **Windows:** `%APPDATA%\\{$slug}`
- **macOS:** `~/Library/Application Support/{$slug}`
- **Linux:** `~/.local/share/{$slug}`

Las actualizaciones reemplazan el código del programa, nunca esa carpeta de datos. Antes de migrar tras cambiar `version` en `desktop/desktop.json`, LilaPHP crea un backup automático SQLite en `backups/`.

## Empaquetar para Windows

1. (Opcional para PCs sin PHP) Descargá PHP 8.4+ NTS x64 zip de `windows.php.net/download` y descomprimilo en `desktop/php/` (debe existir `desktop/php/php.exe`).
2. Ejecutá `php cli.php desktop:build`.
3. Se genera `dist/desktop/` con `start.vbs` (sin consola) e `installer.iss` (Inno Setup) listo para compilar un `.exe`.
MD . "\n";
    }

    /**
     * Copies the app without server or development files.
     *
     * @param string $from
     * @param string $to
     */
    private function copyAppForDesktop(string $from, string $to): void
    {
        // Dev-only folders/files never ship inside the installed desktop app.
        $excludeTop = ['.git', '.github', 'node_modules', 'deploy', 'build', 'dist', '.idea', '.vscode', '.agents', '.claude', '.cursor', 'tests'];
        $excludeFiles = ['AGENTS.md', 'CLAUDE.md', 'GEMINI.md', '.env_example', '.gitignore', '.gitattributes', 'desktop/README.md', 'desktop/installer.iss'];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $f) use ($from, $excludeTop, $excludeFiles): bool {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
                    $top = explode('/', $rel)[0];
                    if (in_array($top, $excludeTop, true) || in_array($rel, $excludeFiles, true) || str_starts_with($rel, 'bin/tailwindcss')) {
                        return false;
                    }
                    if (in_array($rel, ['public/hot', 'desktop/php', 'desktop/host', 'desktop/.data', 'desktop/database'], true)) {
                        return false;
                    }
                    // Secrets of the developer or the server: any .env*, keys, certificates, Composer and npm tokens.
                    if ($f->isFile() && preg_match('/^(\.env.*|auth\.json|\.npmrc|\.htpasswd|id_(rsa|ed25519|ecdsa).*|.*\.(pem|key|p12|pfx|ppk|kdbx|sql\.gz|bak|log))$/i', $f->getFilename()) === 1) {
                        return false;
                    }
                    if (str_starts_with($rel, 'desktop/src-tauri/') || str_starts_with($rel, 'desktop/php/') || str_starts_with($rel, 'desktop/.data/') || str_starts_with($rel, 'desktop/database/')) {
                        return false;
                    }
                    if (str_starts_with($rel, 'storage/') && $f->isFile() && $f->getFilename() !== '.gitkeep') {
                        return false;
                    }
                    return !str_ends_with($rel, '.sqlite')
                        && !str_ends_with($rel, '.sqlite3')
                        && !str_ends_with($rel, '.sqlite-wal')
                        && !str_ends_with($rel, '.sqlite-shm')
                        && !str_ends_with($rel, '.db');
                }
            ),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($from) + 1);
            $target = $to . DIRECTORY_SEPARATOR . $rel;
            if ($item->isDir()) {
                @mkdir($target, 0775, true);
            } else {
                @mkdir(dirname($target), 0775, true);
                copy($item->getPathname(), $target);
            }
        }
    }

    /**
     * Zips the contents of `$dir` (paths relative to it). ZipArchive when available, PharData otherwise.
     *
     * @param string $dir
     * @param string $zipPath
     * @return bool
     */
    private function zipDirectory(string $dir, string $zipPath): bool
    {
        @unlink($zipPath);
        try {
            if (class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                    return false;
                }
                $base = strlen(rtrim(str_replace('\\', '/', $dir), '/')) + 1;
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file->isFile()) {
                        $zip->addFile($file->getPathname(), substr(str_replace('\\', '/', $file->getPathname()), $base));
                    }
                }
                return $zip->close();
            }
            if (!class_exists(\PharData::class)) { // phar.readonly only restricts Phar, not PharData
                return false;
            }
            (new \PharData($zipPath, 0, null, \Phar::ZIP))->buildFromDirectory($dir);
            return is_file($zipPath);
        } catch (\Throwable $e) {
            $this->warning('zip: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Copies a folder.
     *
     * @param string $from
     * @param string $to
     */
    private function copyDirectory(string $from, string $to): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
            if ($item->isDir()) {
                @mkdir($target, 0775, true);
            } else {
                @mkdir(dirname($target), 0775, true);
                copy($item->getPathname(), $target);
            }
        }
    }

    // ------------------------------------------------------------------
    // Tauri v2 mode (--mode=tauri)
    // ------------------------------------------------------------------

    /**
     * `desktop:init --mode=tauri`.
     *
     * @param array $args
     * @return int
     */
    private function initTauri(array $args): int
    {
        $root = Config::$DIR_PROJECT . '/desktop';
        $name = Config::$APP_NAME;
        $slug = $this->slug($name, 'app');
        $identifier = (string) ($this->option($args, 'id') ?: "com.lilaphp.{$slug}");

        $this->banner('desktop:init (tauri)');
        if (is_dir($root . '/src-tauri') && !$this->hasFlag($args, 'force')) {
            $this->warning($this->t('desktop/src-tauri ya existe. Usá --force para regenerarlo.', 'desktop/src-tauri already exists. Use --force to regenerate it.'));
            return 1;
        }

        $files = [
            'src-tauri/Cargo.toml' => $this->cargo($slug),
            'src-tauri/build.rs' => "fn main() {\n    tauri_build::build()\n}\n",
            'src-tauri/tauri.conf.json' => $this->tauriConf($name, $identifier),
            'src-tauri/src/main.rs' => $this->mainRs($name),
            'src-tauri/binaries/.gitkeep' => '',
            'src-tauri/php/.gitkeep' => '',
            'src-tauri/icons/.gitkeep' => '',
            'loading/index.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><title>{$name}</title></head><body style=\"margin:0;display:grid;place-items:center;height:100vh;font-family:system-ui;background:#09090b;color:#a1a1aa\">Cargando…</body></html>\n",
            'README.md' => $this->readme($name),
        ];

        foreach ($files as $path => $content) {
            $file = "{$root}/{$path}";
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, $content);
            $this->success("desktop/{$path}");
        }

        $this->line();
        $this->info($this->t('Siguiente: leé desktop/README.md (PHP estático + íconos + cargo tauri dev).', 'Next: read desktop/README.md (static PHP + icons + cargo tauri dev).'));
        return 0;
    }

    /**
     * Builds the Tauri bundle.
     *
     * @param array $args
     * @return int
     */
    private function buildTauri(array $args): int
    {
        $this->banner('desktop:build (tauri)');
        $tauri = Config::$DIR_PROJECT . '/desktop/src-tauri';
        if (!is_dir($tauri)) {
            $this->error($this->t('Primero: php cli.php desktop:init --mode=tauri', 'First: php cli.php desktop:init --mode=tauri'));
            return 1;
        }

        $static = glob($tauri . '/binaries/php-*') ?: [];
        $portable = is_file($tauri . '/php/php.exe') || is_file($tauri . '/php/bin/php') || is_file($tauri . '/php/php');
        if ($static === [] && !$portable) {
            $this->error($this->t('Falta PHP para el escritorio. Opciones (ver desktop/README.md):', 'PHP for the desktop app is missing. Options (see desktop/README.md):'));
            $this->line('  a) ' . $this->t('PHP portable de https://windows.php.net/download (zip NTS x64) descomprimido en desktop/src-tauri/php/', 'Portable PHP from https://windows.php.net/download (NTS x64 zip) unzipped into desktop/src-tauri/php/'));
            $this->line('  b) ' . $this->t('PHP estático (static-php-cli) en desktop/src-tauri/binaries/php-<target-triple>[.exe]', 'Static PHP (static-php-cli) at desktop/src-tauri/binaries/php-<target-triple>[.exe]'));
            return 1;
        }

        $confFile = $tauri . '/tauri.conf.json';
        $conf = json_decode((string) file_get_contents($confFile), true) ?: [];
        $resources = ['../../build/app/' => 'app/'];
        if ($portable) {
            $resources['php/'] = 'php/';
            unset($conf['bundle']['externalBin']);
            $ini = $tauri . '/php/php.ini';
            if (!is_file($ini)) {
                file_put_contents($ini, $this->portableIni());
                $this->success('desktop/src-tauri/php/php.ini');
            }
            $this->info($this->t('Modo: PHP portable (desktop/src-tauri/php/)', 'Mode: portable PHP (desktop/src-tauri/php/)'));
        } else {
            $conf['bundle']['externalBin'] = ['binaries/php'];
            $this->info($this->t('Modo: PHP estático como sidecar (', 'Mode: static PHP sidecar (') . basename($static[0]) . ')');
        }
        $conf['bundle']['resources'] = $resources;
        file_put_contents($confFile, json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        (new BuildBinary())->prepareApp();
        $this->success('build/app/');

        $next = $this->t('Ahora en Windows (PowerShell): ', 'Now on Windows (PowerShell): ') . 'cd desktop\src-tauri ; cargo tauri dev   (' . $this->t('o', 'or') . ' cargo tauri build)';
        if ($this->hasFlag($args, 'prepare') || $this->which('cargo') === null) {
            $this->line();
            $this->info($next);
            return 0;
        }
        return $this->execShell('cd ' . escapeshellarg($tauri) . ' && cargo tauri build');
    }

    /**
     * php.ini of the bundled PHP.
     *
     * @return string
     */
    private function portableIni(): string
    {
        return <<<'INI'
[PHP]
extension=pdo_sqlite
extension=sqlite3
extension=mbstring
extension=openssl
extension=fileinfo
extension=curl
extension=zip
memory_limit=256M
display_errors=Off
log_errors=On
expose_php=Off
upload_max_filesize=25M
post_max_size=25M

INI;
    }

    /**
     * Cargo.toml.
     *
     * @param string $slug
     * @return string
     */
    private function cargo(string $slug): string
    {
        return <<<TOML
[package]
name = "{$slug}-desktop"
version = "0.1.0"
edition = "2021"

[build-dependencies]
tauri-build = { version = "2", features = [] }

[dependencies]
tauri = { version = "2", features = [] }
tauri-plugin-shell = "2"
getrandom = "0.2"

[profile.release]
strip = true
lto = true
opt-level = "s"

TOML;
    }

    /**
     * tauri.conf.json.
     *
     * @param string $name
     * @param string $identifier
     * @return string
     */
    private function tauriConf(string $name, string $identifier): string
    {
        $conf = [
            '$schema' => 'https://schema.tauri.app/config/2',
            'productName' => $name,
            'version' => '0.1.0',
            'identifier' => $identifier,
            'build' => ['frontendDist' => '../loading'],
            'app' => ['windows' => [], 'security' => ['csp' => null]],
            'bundle' => [
                'active' => true,
                'targets' => 'all',
                'icon' => ['icons/32x32.png', 'icons/128x128.png', 'icons/128x128@2x.png', 'icons/icon.icns', 'icons/icon.ico'],
                'resources' => ['../../build/app/' => 'app/'],
            ],
        ];
        return json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Rust entry point.
     *
     * @param string $name
     * @return string
     */
    private function mainRs(string $name): string
    {
        $title = addslashes($name);
        return <<<RUST
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

use std::net::{TcpListener, TcpStream};
use std::path::{Path, PathBuf};
use std::sync::Mutex;
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager, RunEvent, WebviewUrl, WebviewWindowBuilder};
use tauri_plugin_shell::process::{Command, CommandChild};
use tauri_plugin_shell::ShellExt;

struct Sidecar(Mutex<Option<CommandChild>>);

fn clean(p: &Path) -> String {
    let s = p.to_string_lossy().to_string();
    let bs = 92u8 as char;
    let prefix = format!("{bs}{bs}?{bs}");
    s.strip_prefix(prefix.as_str()).map(|x| x.to_string()).unwrap_or(s)
}

fn php_command(app: &AppHandle) -> Result<Command, Box<dyn std::error::Error>> {
    let dir: PathBuf = app.path().resource_dir()?.join("php");
    let exe = [dir.join("php.exe"), dir.join("bin").join("php"), dir.join("php")]
        .into_iter()
        .find(|p| p.is_file());
    if let Some(exe) = exe {
        return Ok(app.shell().command(clean(&exe)).args([
            "-c".to_string(),
            clean(&dir.join("php.ini")),
            "-d".to_string(),
            format!("extension_dir={}", clean(&dir.join("ext"))),
        ]));
    }
    Ok(app.shell().sidecar("php")?)
}

fn free_port() -> u16 {
    TcpListener::bind("127.0.0.1:0")
        .and_then(|l| l.local_addr())
        .map(|a| a.port())
        .unwrap_or(48231)
}

fn random_token() -> String {
    let mut buf = [0u8; 32];
    getrandom::getrandom(&mut buf).expect("random token");
    buf.iter().map(|b| format!("{:02x}", b)).collect()
}

fn wait_for_server(port: u16, timeout: Duration) -> bool {
    let start = Instant::now();
    while start.elapsed() < timeout {
        if TcpStream::connect(("127.0.0.1", port)).is_ok() {
            return true;
        }
        std::thread::sleep(Duration::from_millis(100));
    }
    false
}

fn main() {
    tauri::Builder::default()
        .plugin(tauri_plugin_shell::init())
        .setup(|app| {
            let port = free_port();
            let token = random_token();

            let app_dir = app.path().resource_dir()?.join("app");
            let public = app_dir.join("public");
            let data_dir = app.path().app_data_dir()?.join("data");
            std::fs::create_dir_all(&data_dir)?;

            let envs = vec![
                ("APP_MODE".to_string(), "desktop".to_string()),
                ("APP_ENV".to_string(), "production".to_string()),
                ("APP_DEBUG".to_string(), "false".to_string()),
                ("DATA_DIR".to_string(), clean(&data_dir)),
                ("DESKTOP_TOKEN".to_string(), token.clone()),
                ("PORT".to_string(), port.to_string()),
            ];

            let migrate = php_command(app.handle())?
                .args([clean(&app_dir.join("cli.php")), "migrate".into(), "--yes".into(), "--quiet".into()])
                .current_dir(app_dir.clone())
                .envs(envs.clone());
            let _ = tauri::async_runtime::block_on(migrate.output());

            let (_events, child) = php_command(app.handle())?
                .args([
                    "-S".to_string(),
                    format!("127.0.0.1:{port}"),
                    "-t".to_string(),
                    clean(&public),
                    clean(&public.join("index.php")),
                ])
                .current_dir(app_dir.clone())
                .envs(envs)
                .spawn()?;
            app.manage(Sidecar(Mutex::new(Some(child))));

            if !wait_for_server(port, Duration::from_secs(15)) {
                eprintln!("PHP server did not start on port {port}");
            }

            let url = format!("http://127.0.0.1:{port}/?_desktop_token={token}");
            WebviewWindowBuilder::new(app, "main", WebviewUrl::External(url.parse().expect("url")))
                .title("{$title}")
                .inner_size(1200.0, 800.0)
                .min_inner_size(800.0, 560.0)
                .build()?;
            Ok(())
        })
        .build(tauri::generate_context!())
        .expect("error while building the desktop app")
        .run(|app, event| {
            if let RunEvent::Exit = event {
                if let Some(child) = app.state::<Sidecar>().0.lock().unwrap().take() {
                    let _ = child.kill();
                }
            }
        });
}

RUST;
    }

    /**
     * README of the Tauri project.
     *
     * @param string $name
     * @return string
     */
    private function readme(string $name): string
    {
        return <<<MD
# {$name} — Desktop (Tauri + PHP)

Same LilaPHP code as the web app, running offline with SQLite in the user's data folder.

## 1. Requirements (once)

- Rust: https://rustup.rs
- Tauri CLI: `cargo install tauri-cli --version "^2"`

## 2. PHP for the app

Unzip portable PHP 8.4+ NTS x64 into `src-tauri/php/` (`src-tauri/php/php.exe`) or place a static PHP binary in `src-tauri/binaries/`.

## 3. Build

```bash
php cli.php desktop:build --tauri
```
MD . "\n";
    }
}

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
 */
class DesktopInit extends Command
{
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
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'lilaapp';

        $this->banner('desktop:init (app)');
        if (is_file($root . '/desktop.json') && !$force && !$this->confirm(
            $this->t('desktop/ ya existe. ¿Sobrescribir archivos de escritorio?', 'desktop/ already exists. Overwrite desktop files?'),
            false
        )) {
            $this->info($this->t('Sin cambios.', 'No changes.'));
            return 0;
        }

        $autoLogin = $this->hasFlag($args, 'auto-login')
            ? true
            : $this->confirm($this->t('¿Activar auto-login local en 127.0.0.1 (ideal para apps offline)?', 'Enable local auto-login on 127.0.0.1 (ideal for offline apps)?'), false);

        $startDefault = (string) ($this->option($args, 'start') ?: ($autoLogin ? '/dashboard' : '/'));
        $startUrl = $this->ask($this->t('Ruta inicial al abrir la ventana', 'Start URL when opening window'), $startDefault);
        if (!str_starts_with($startUrl, '/')) {
            $startUrl = '/' . $startUrl;
        }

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
        ];

        $files = [
            'desktop.json' => json_encode($desktopJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            'bootstrap.php' => $this->bootstrapHook(),
            'launcher.php' => $this->launcherScript(),
            'installer.iss' => $this->innoSetupScript($name, $slug, '0.1.0'),
            'php/.gitkeep' => '',
            'README.md' => $this->appReadme($name, $slug),
        ];

        foreach ($files as $rel => $content) {
            $file = "{$root}/{$rel}";
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, $content);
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
        return $this->execShell($this->phpCommand() . ' ' . escapeshellarg($launcher) . ' --dev');
    }

    // ------------------------------------------------------------------
    // desktop:build
    // ------------------------------------------------------------------

    private function build(array $args): int
    {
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

        // Write clean production .env inside dist/desktop/app/.env
        $envSource = is_file($project . '/.env')
            ? (string) file_get_contents($project . '/.env')
            : (is_file($project . '/.env_example') ? (string) file_get_contents($project . '/.env_example') : '');
        $envSource = (string) preg_replace(
            ['/^APP_ENV=.*$/m', '/^APP_DEBUG=.*$/m', '/^APP_MODE=.*$/m'],
            ['APP_ENV=production', 'APP_DEBUG=false', 'APP_MODE=desktop'],
            $envSource
        );
        if (!str_contains($envSource, 'APP_MODE=')) {
            $envSource = rtrim($envSource) . "\nAPP_MODE=desktop\n";
        }
        file_put_contents("{$appOut}/.env", $envSource);
        $this->success('dist/desktop/app/');

        // Bundle portable PHP if present in desktop/php/
        $phpSrc = $project . '/desktop/php';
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

        // Launchers & Windows installer script
        file_put_contents($distRoot . '/start.vbs', $this->startVbs());
        file_put_contents($distRoot . '/start.bat', $this->startBat());
        file_put_contents($distRoot . '/start.sh', $this->startSh());
        @chmod($distRoot . '/start.sh', 0755);

        $issSrc = $project . '/desktop/installer.iss';
        $issContent = is_file($issSrc) ? (string) file_get_contents($issSrc) : $this->innoSetupScript($name, $slug, $version);
        file_put_contents($distRoot . '/installer.iss', $issContent);

        $this->success('dist/desktop/start.vbs · start.bat · start.sh · installer.iss');
        $this->line();
        $this->info($this->t(
            'Para generar el instalador .exe en Windows (Inno Setup): abrí dist/desktop/installer.iss y compilalo. Los datos del usuario quedan seguros en %APPDATA%\\' . $slug,
            'To build a Windows .exe installer (Inno Setup): open and compile dist/desktop/installer.iss. User data stays safe in %APPDATA%\\' . $slug
        ));

        return 0;
    }

    // ------------------------------------------------------------------
    // Lightweight mode templates
    // ------------------------------------------------------------------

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

$cfgFile = __DIR__ . DIRECTORY_SEPARATOR . 'desktop.json';
$cfg = is_file($cfgFile) ? (json_decode((string) file_get_contents($cfgFile), true) ?: []) : [];

$name = (string) ($cfg['name'] ?? 'LilaApp');
$slug = (string) ($cfg['slug'] ?? (strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'lilaapp'));
$startUrl = '/' . ltrim((string) ($cfg['startUrl'] ?? '/'), '/');
$width = max(640, (int) ($cfg['width'] ?? 1280));
$height = max(480, (int) ($cfg['height'] ?? 820));
$preferredBrowser = strtolower((string) ($cfg['browser'] ?? 'auto'));

// Persistent OS user data directory (never inside the install folder)
if (!empty($cfg['dataDir'])) {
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
$portablePhp = dirname($appDir) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
if (is_file($portablePhp)) {
    $phpBin = $portablePhp;
}

$phpArgs = [$phpBin];
$portableIni = dirname($phpBin) . DIRECTORY_SEPARATOR . 'php.ini';
$portableExt = dirname($phpBin) . DIRECTORY_SEPARATOR . 'ext';
if (is_file($portableIni) && dirname($phpBin) === dirname($appDir) . DIRECTORY_SEPARATOR . 'php') {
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

$shutdown = static function () use (&$serverProc): void {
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
$ctx = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
for ($i = 0; $i < 80; $i++) {
    $pong = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping", false, $ctx);
    if (is_string($pong) && str_contains($pong, '"ok"')) {
        $ready = true;
        break;
    }
    usleep(125000);
}

if (!$ready) {
    fwrite(STDERR, "PHP server did not respond on 127.0.0.1:{$port}. Check {$logFile}\n");
    $shutdown();
    exit(1);
}

$sep = str_contains($startUrl, '?') ? '&' : '?';
$launchUrl = "http://127.0.0.1:{$port}{$startUrl}{$sep}_desktop_token={$token}";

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

if ($browser === null) {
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
}

$profileDir = $dataDir . DIRECTORY_SEPARATOR . 'browser-profile';
$browserProc = proc_open(
    [
        $browser,
        "--app={$launchUrl}",
        "--user-data-dir={$profileDir}",
        "--window-size={$width},{$height}",
        '--new-window',
        '--no-first-run',
        '--no-default-browser-check',
    ],
    [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
        1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
    ],
    $bPipes,
    $appDir
);

if (is_resource($browserProc)) {
    proc_close($browserProc);
}

$shutdown();
PHP . "\n";
    }

    private function innoSetupScript(string $name, string $slug, string $version): string
    {
        return <<<ISS
; Inno Setup script for {$name} (LilaPHP Desktop)
; User data lives in %APPDATA%\\{$slug} and is NEVER touched on install, update or uninstall.

[Setup]
AppId={{{strtoupper($slug)}-LILAPHP-APP}}
AppName={$name}
AppVersion={$version}
DefaultDirName={localappdata}\\Programs\\{$slug}
DefaultGroupName={$name}
PrivilegesRequired=lowest
OutputDir=.
OutputBaseFilename={$slug}-setup-{$version}
Compression=lzma2
SolidCompression=yes
WizardStyle=modern

[Languages]
Name: "spanish"; MessagesFile: "compiler:Languages\\Spanish.isl"

[Files]
Source: "app\\*"; DestDir: "{app}\\app"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "php\\*"; DestDir: "{app}\\php"; Flags: ignoreversion recursesubdirs createallsubdirs; Check: DirExists(ExpandConstant('{#SourcePath}\\php'))
Source: "start.vbs"; DestDir: "{app}"; Flags: ignoreversion
Source: "start.bat"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{group}\\{$name}"; Filename: "wscript.exe"; Parameters: """{app}\\start.vbs"""; WorkingDir: "{app}"
Name: "{autodesktop}\\{$name}"; Filename: "wscript.exe"; Parameters: """{app}\\start.vbs"""; WorkingDir: "{app}"

[Run]
Filename: "wscript.exe"; Parameters: """{app}\\start.vbs"""; Description: "Abrir {$name}"; Flags: nowait postinstall skipifsilent
ISS . "\n";
    }

    private function startVbs(): string
    {
        return <<<'VBS'
Set fso = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")
baseDir = fso.GetParentFolderName(WScript.ScriptFullName)
phpExe = baseDir & "\php\php.exe"
If Not fso.FileExists(phpExe) Then
  phpExe = "php"
End If
launcher = baseDir & "\app\desktop\launcher.php"
shell.CurrentDirectory = baseDir & "\app"
shell.Run """" & phpExe & """ """ & launcher & """", 0, False
VBS . "\r\n";
    }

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

    private function copyAppForDesktop(string $from, string $to): void
    {
        $excludeTop = ['.git', '.github', 'node_modules', 'deploy', 'build', 'dist', '.idea', '.vscode'];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $f) use ($from, $excludeTop): bool {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
                    $top = explode('/', $rel)[0];
                    if (in_array($top, $excludeTop, true)) {
                        return false;
                    }
                    if (in_array($rel, ['.env', '.env.bak', 'desktop/php'], true)) {
                        return false;
                    }
                    if (str_starts_with($rel, 'desktop/src-tauri/') || str_starts_with($rel, 'desktop/php/')) {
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

    private function initTauri(array $args): int
    {
        $root = Config::$DIR_PROJECT . '/desktop';
        $name = Config::$APP_NAME;
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'app';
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
            'loading/index.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><title>{$name}</title></head><body style=\"margin:0;display:grid;place-items:center;height:100vh;font-family:system-ui;background:#0b1020;color:#cbd5e1\">Cargando…</body></html>\n",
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

<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Desktop apps with the same PHP code (offline, SQLite local).
 *
 *   php cli.php desktop:init     scaffolds desktop/ (Tauri v2 shell, Rust only as glue)
 *   php cli.php desktop:build    copies the app to build/app and runs `cargo tauri build`
 *
 * Architecture:
 *   Tauri window (WebView2 / WebKit, ~5 MB installer)
 *     └─ sidecar: static PHP binary (static-php-cli) running `php -S 127.0.0.1:<random port>`
 *          └─ LilaPHP with APP_MODE=desktop, SQLite + cache + logs in the user's app-data folder
 *
 * Security: random port, random DESKTOP_TOKEN shared only with the window (cookie), Host header
 * restricted to loopback (blocks DNS rebinding). Other local apps/websites cannot use the server.
 */
class DesktopInit extends Command
{
    public function run(array $args): int
    {
        $command = $_SERVER['argv'][1] ?? 'desktop:init';
        return $command === 'desktop:build' ? $this->build($args) : $this->init($args);
    }

    private function init(array $args): int
    {
        $root = Config::$DIR_PROJECT . '/desktop';
        $name = Config::$APP_NAME;
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'app';
        $identifier = (string) ($this->option($args, 'id') ?: "com.lilaphp.{$slug}");

        $this->banner('desktop:init');
        if (is_dir($root) && !$this->hasFlag($args, 'force')) {
            $this->warning($this->t('desktop/ ya existe. Usá --force para regenerarlo.', 'desktop/ already exists. Use --force to regenerate it.'));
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

    private function build(array $args): int
    {
        $this->banner('desktop:build');
        $tauri = Config::$DIR_PROJECT . '/desktop/src-tauri';
        if (!is_dir($tauri)) {
            $this->error($this->t('Primero: php cli.php desktop:init', 'First: php cli.php desktop:init'));
            return 1;
        }

        // Which PHP will the app ship? (a) static binary as Tauri sidecar, (b) portable PHP folder.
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
     * php.ini for the portable Windows PHP (extension_dir is passed by the shell as an absolute path).
     */
    private function portableIni(): string
    {
        return <<<'INI'
; php.ini for the LilaPHP desktop app (portable PHP).
; The Tauri shell passes -d extension_dir=<this folder>\ext, so paths work wherever the app is installed.
[PHP]
extension=pdo_sqlite
extension=sqlite3
extension=mbstring
extension=openssl
extension=fileinfo
extension=curl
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
// LilaPHP desktop shell (generated by `php cli.php desktop:init`).
// Starts the bundled PHP (sidecar) with the LilaPHP app on a random local port and opens a window.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

use std::net::{TcpListener, TcpStream};
use std::sync::Mutex;
use std::time::{Duration, Instant};

use std::path::{Path, PathBuf};

use tauri::{AppHandle, Manager, RunEvent, WebviewUrl, WebviewWindowBuilder};
use tauri_plugin_shell::process::{Command, CommandChild};
use tauri_plugin_shell::ShellExt;

struct Sidecar(Mutex<Option<CommandChild>>);

/// Path as a plain string (strips the Windows extended-length prefix `\\\\?\\` that PHP does not like).
fn clean(p: &Path) -> String {
    let s = p.to_string_lossy().to_string();
    let bs = 92u8 as char; // backslash
    let prefix = format!("{bs}{bs}?{bs}");
    s.strip_prefix(prefix.as_str()).map(|x| x.to_string()).unwrap_or(s)
}

/// PHP command: portable PHP folder bundled as resource (`php/`), or the static sidecar binary.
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

            // In dev (`cargo tauri dev`) the resources point to build/app as well (run desktop:build once).
            let app_dir = app.path().resource_dir()?.join("app");
            let public = app_dir.join("public");
            let data_dir = app.path().app_data_dir()?.join("data"); // e.g. %APPDATA%\\<identifier>\\data on Windows
            std::fs::create_dir_all(&data_dir)?;

            let envs = vec![
                ("APP_MODE".to_string(), "desktop".to_string()),
                ("APP_ENV".to_string(), "production".to_string()),
                ("APP_DEBUG".to_string(), "false".to_string()),
                ("DATA_DIR".to_string(), clean(&data_dir)),
                ("DESKTOP_TOKEN".to_string(), token.clone()),
                ("PORT".to_string(), port.to_string()),
            ];

            // 1) Create/upgrade the SQLite schema in the user's data folder.
            let migrate = php_command(app.handle())?
                .args([clean(&app_dir.join("cli.php")), "migrate".into(), "--yes".into(), "--quiet".into()])
                .current_dir(app_dir.clone())
                .envs(envs.clone());
            let _ = tauri::async_runtime::block_on(migrate.output());

            // 2) Start the PHP server bound to loopback only.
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

            // 3) Open the window. The token becomes an HttpOnly cookie on the first request.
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
- Tauri CLI (no Node needed): `cargo install tauri-cli --version "^2"`
- Windows: WebView2 is already included in Windows 10/11.
- Windows, if PowerShell says `cargo` is not recognized right after installing Rust, reload the PATH:

```powershell
\$env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
cargo --version
```

## 2. PHP for the app (pick one)

**a) Portable PHP (easiest on Windows).** Download the *VS17 x64 Non Thread Safe* zip of PHP 8.4/8.5
(patched against PHP2Shell: 8.4.27+ / 8.5.12+) from https://windows.php.net/download and unzip it so that
`src-tauri/php/php.exe` exists. `desktop:build` writes `src-tauri/php/php.ini` enabling pdo_sqlite, sqlite3,
mbstring, openssl, fileinfo and curl. Users need the Microsoft Visual C++ Redistributable (already present
on most PCs; bundle `vcruntime140.dll` next to `php.exe` to be safe).

**b) Static PHP (single file)** built with static-php-cli (`spc`), saved with the Rust target triple:

| OS | File |
|----|------|
| Windows x64 | `src-tauri/binaries/php-x86_64-pc-windows-msvc.exe` |
| Linux x64 | `src-tauri/binaries/php-x86_64-unknown-linux-gnu` |
| macOS Apple Silicon | `src-tauri/binaries/php-aarch64-apple-darwin` |

Get your triple with `rustc -vV` (line `host:`). If both exist, the portable folder wins.

## 3. Icons

`cd src-tauri && cargo tauri icon ../../public/images/lila.png`

## 4. Run / build

```bash
php cli.php desktop:build --prepare   # copies the app to build/app and configures tauri.conf.json (WSL is fine)
```

Then on Windows (PowerShell, in the project folder):

```powershell
cd desktop\src-tauri
cargo tauri dev      # opens the app window
cargo tauri build    # installer in target\release\bundle\
```

Run `desktop:build --prepare` again after changing PHP code, so build/app is refreshed.

The installer ends up in `src-tauri/target/release/bundle/`.

## How it works

- A random port and a random `DESKTOP_TOKEN` are generated on each launch.
- PHP runs with `APP_MODE=desktop` and `DATA_DIR=<app data>`: SQLite, cache, sessions and logs live there,
  so updates of the app never touch user data.
- `php cli.php migrate` runs on every start (it only adds what is missing).
- LilaPHP rejects requests without the token cookie or with a non-loopback Host.

MD;
    }
}

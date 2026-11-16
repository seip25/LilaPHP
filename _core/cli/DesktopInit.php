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
        if (!is_dir(Config::$DIR_PROJECT . '/desktop/src-tauri')) {
            $this->error($this->t('Primero: php cli.php desktop:init', 'First: php cli.php desktop:init'));
            return 1;
        }
        $bins = glob(Config::$DIR_PROJECT . '/desktop/src-tauri/binaries/php-*') ?: [];
        if ($bins === []) {
            $this->error($this->t('Falta el PHP estático en desktop/src-tauri/binaries/ (ver desktop/README.md).', 'Missing static PHP in desktop/src-tauri/binaries/ (see desktop/README.md).'));
            return 1;
        }

        (new BuildBinary())->prepareApp();
        $this->success('build/app/');

        if ($this->which('cargo') === null) {
            $this->warning($this->t('Rust/cargo no está instalado: https://rustup.rs — luego: cd desktop/src-tauri && cargo tauri build', 'Rust/cargo is not installed: https://rustup.rs — then: cd desktop/src-tauri && cargo tauri build'));
            return 1;
        }
        return $this->execShell('cd ' . escapeshellarg(Config::$DIR_PROJECT . '/desktop/src-tauri') . ' && cargo tauri build');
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
                'externalBin' => ['binaries/php'],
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

use tauri::{Manager, RunEvent, WebviewUrl, WebviewWindowBuilder};
use tauri_plugin_shell::process::CommandChild;
use tauri_plugin_shell::ShellExt;

struct Sidecar(Mutex<Option<CommandChild>>);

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
            let data_dir = app.path().app_data_dir()?; // e.g. %APPDATA%\\<identifier> on Windows
            std::fs::create_dir_all(&data_dir)?;

            let envs = vec![
                ("APP_MODE".to_string(), "desktop".to_string()),
                ("APP_ENV".to_string(), "production".to_string()),
                ("APP_DEBUG".to_string(), "false".to_string()),
                ("DATA_DIR".to_string(), data_dir.to_string_lossy().to_string()),
                ("DESKTOP_TOKEN".to_string(), token.clone()),
                ("PORT".to_string(), port.to_string()),
            ];

            // 1) Create/upgrade the SQLite schema in the user's data folder.
            let migrate = app
                .shell()
                .sidecar("php")?
                .args([app_dir.join("cli.php").to_string_lossy().to_string(), "migrate".into(), "--yes".into(), "--quiet".into()])
                .current_dir(app_dir.clone())
                .envs(envs.clone());
            let _ = tauri::async_runtime::block_on(migrate.output());

            // 2) Start the PHP server bound to loopback only.
            let (_events, child) = app
                .shell()
                .sidecar("php")?
                .args([
                    "-S".to_string(),
                    format!("127.0.0.1:{port}"),
                    "-t".to_string(),
                    public.to_string_lossy().to_string(),
                    public.join("index.php").to_string_lossy().to_string(),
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

## 2. Static PHP binary (sidecar)

Download a static PHP CLI from https://dl.static-php.dev/static-php-cli/common/ (or build one with
`spc build "ctype,fileinfo,filter,mbstring,openssl,pdo,pdo_sqlite,session,sqlite3,tokenizer" --build-cli`)
and save it with the Rust target triple in the name:

| OS | File |
|----|------|
| Windows x64 | `src-tauri/binaries/php-x86_64-pc-windows-msvc.exe` |
| Linux x64 | `src-tauri/binaries/php-x86_64-unknown-linux-gnu` |
| macOS Apple Silicon | `src-tauri/binaries/php-aarch64-apple-darwin` |

Get your triple with `rustc -vV` (line `host:`).

## 3. Icons

`cd src-tauri && cargo tauri icon ../../public/images/lila.png`

## 4. Run / build

```bash
php cli.php desktop:build          # copies the app to build/app and runs cargo tauri build
cd desktop/src-tauri && cargo tauri dev   # development window (run desktop:build once first)
```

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

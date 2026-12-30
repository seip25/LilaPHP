---
name: lilaphp-desktop
description: >-
  Configure, develop, and package LilaPHP v2.3+ Desktop v2 apps using
  desktop/.secrets (never .env), desktop/routes.php, desktop/pages/, isolated
  SQLite storage, desktop/seed.php, manual.md/about.md, Inno Setup, and offline
  React + Vite builds. Use for any desktop:init, desktop:dev, desktop:build, or
  APP_MODE=desktop task.
---

# LilaPHP Desktop v2 (`desktop/`, `APP_MODE=desktop`)

Use this guide whenever building or debugging a LilaPHP Desktop application.

## 1. Quick Commands
```bash
php cli.php desktop:init --auto-login --start=/dashboard
php cli.php desktop:dev      # runs offline against desktop/database/desktop.sqlite
php cli.php desktop:build    # packages dist/desktop/ (<Name>.exe with native menu, installer.iss, latest.json)
php cli.php desktop:build --store   # also <slug>-<version>.msix for the Microsoft Store (version >= 1, Windows SDK)
```
On Windows the window is a small C# program (WebView2) compiled with the csc.exe of Windows; `--edge` uses the Edge `--app` window instead. Menu: `"menu": {"go": [{"label", "route", "shortcut"}], "preferences": "/ajustes", "hide": ["print"], "extra": [...]}` in `desktop.json`. Icon: `desktop/icon.png` (512x512). When `desktop/php` is empty, `desktop:build` offers to copy the PHP of this PC.
Optional Tauri v2 mode: `php cli.php desktop:init --mode=tauri --id=com.company.app`.
Re-running `desktop:init` on an existing project only refreshes `desktop/launcher.php` and `desktop/README.md` (after upgrading LilaPHP); `--force` regenerates everything. In Git Bash use `--start=//dashboard` (MSYS rewrites `/dashboard`).
For apps without login (`init --auth=none`), `make:crud`/`make:page --auth` generate pages without `Middleware\Auth` (it does not exist there).

## 2. Architecture & Strict Security Rules
```text
desktop/
├── desktop.json     # name, slug, version, width/height, startUrl, autoLogin, updateUrl
├── .secrets         # desktop-only config (NEVER use or ship web .env)
├── routes.php       # declarative route visibility: include / exclude globs (*)
├── pages/           # desktop-only pages (take precedence over app/pages/)
├── routes/          # desktop-only API endpoints (take precedence over app/routes/)
├── database/        # desktop.sqlite used ONLY in desktop:dev (excluded from builds)
├── seed.php         # runs automatically once on fresh DB via Desktop::autoSeedOnce()
├── manual.md        # Help → Manual (F1), GET /_lila/desktop/manual
├── about.md         # Help → About, GET /_lila/desktop/about (?format=html|page)
├── launcher.php     # free loopback port + single-instance desktop.lock + Edge/Chrome --app
└── php/             # optional portable PHP NTS x64 for end-user machines without PHP
```

- **NEVER ship `.env` in Desktop**: when `APP_MODE=desktop`, `Core\Config` loads `DATA_DIR/.secrets` or `desktop/.secrets` instead of `.env`. `desktop:build` generates a sanitized `dist/desktop/app/desktop/.secrets` via `Core\Desktop::buildSafeSecrets()`: only known framework variables pass; name your own ones in `"env": ["MY_*"]` of `desktop.json`. It excludes `.env*`, keys, certificates and `auth.json`, and aborts when a secret value of the web `.env` appears inside the packaged files.
- **Loopback security**: `Security::guardDesktop()` requires a loopback `Host` (`127.0.0.1` / `localhost`) and the random 256-bit `DESKTOP_TOKEN` (exchanged on first load `/?_desktop_token=...` into an `HttpOnly; SameSite=Strict` cookie). Requests without the token return `401`.

## 3. Separating & Sharing Routes Between Web and Desktop
- **`desktop/routes.php`**:
  ```php
  <?php
  return [
      'include' => ['*'],
      'exclude' => ['login', 'register', 'forgot', 'admin/*'],
  ];
  ```
- **Per-page control**: `page(['desktop' => false])` hides a web page in desktop mode; `page(['desktop' => 'only'])` restricts a page to desktop mode (returns 404 on Web).
- **Overrides & reuse**: files in `desktop/pages/` and `desktop/routes/` override `app/pages/` and `app/routes/`. Inside a desktop page, reuse shared web blocks with `desktop_include('app/pages/panel/reportes.php', ['compact' => true])`.
- **Runtime detection**: `Core\Config::isDesktop()` (PHP) and `window.__LILA__.isDesktop` / `window.__LILA__.desktopVersion` (JS/React).

## 4. Storage, Auto-Seed, Backups & Built-in Endpoints
- **Dev isolation**: `desktop:dev` stores SQLite in `desktop/database/desktop.sqlite` and runtime data in `desktop/.data/` so it never overwrites the web `storage/` database.
- **Installed app data**: Windows `%APPDATA%\<slug>`, macOS `~/Library/Application Support/<slug>`, Linux `~/.local/share/<slug>`. Inno Setup (`installer.iss`) installs binaries into `{localappdata}\Programs\<slug>` and never touches `%APPDATA%`.
- **Auto-seed**: put seed inserts in `desktop/seed.php` (prefer models: `(new Nota([...]))->save()` so timestamps use `APP_TIMEZONE`). With `LILA_AUTO_MIGRATE=true`, `Desktop::autoSeedOnce()` runs it once per database inside a transaction; the flag lives in the DB table `lila_desktop_meta`, so deleting `desktop/database/desktop.sqlite` re-seeds in dev.
- **Soft deletes**: `Core\Model::delete()` sets `deleted_at` by default. Raw `DB::fetchAll()` queries must add `WHERE deleted_at IS NULL`.
- **Stable APP_KEY**: `desktop:build` keeps the `APP_KEY` of `desktop/.secrets` across releases (encrypted data, JWTs and OTP recovery codes survive updates). Do not regenerate it after shipping.
- **Auto-backup before upgrade**: bumping `version` in `desktop/desktop.json` triggers `Desktop::backupBeforeMigration()` (`VACUUM INTO`) into `DATA_DIR/backups/`.
- **Live updates**: `desktop:build [--notes="..."]` always writes `dist/desktop/<slug>-<version>.zip` (the `app/` folder) + `latest.json` (`version`, `url` next to `updateUrl`, `sha256`, `notes`; points to the `.exe` when Inno Setup compiled one). Upload both to the `updateUrl` folder. `Desktop::downloadUpdate()` / `POST /_lila/desktop/update` (CSRF) downloads over HTTPS (HTTP only to loopback), verifies SHA-256 and stages `DATA_DIR/updates/pending.json`; `Desktop::pendingUpdate()` reports it. When the window closes, the launcher runs the `.exe` silently, or a detached `DATA_DIR/updates/apply-update.php` swaps `app/` atomically (keeps the old version on failure, 3 attempts, `logs/desktop-update.log`) and reopens the app. Never apply updates from code inside `app/`: on Windows PHP keeps its running script open, so `app/` cannot be renamed.
- **Route separation**: `desktop:init` excludes `admin`/`admin/*` when the panel exists, plus `login`, `register`, `forgot`, `reset`, `reset/*`, `logout` with auto-login. Hide menu links with `route_enabled('/admin')` (always `true` on the web).
- **Loopback endpoints** (403 from non-loopback):
  - `GET /_lila/desktop/info`
  - `GET /_lila/desktop/check-update`
  - `GET /_lila/desktop/update` (status) · `POST /_lila/desktop/update` (download + verify, requires CSRF)
  - `POST /_lila/desktop/backup` (requires `X-CSRF-Token` from browser)
  - `GET /_lila/desktop/manual` (JSON with `markdown` + sanitized `html`)
  - `GET /_lila/desktop/about` (JSON with `name`, `version`, `php`, `dataDir`, `html`)
- **Native OS dialogs**: `Desktop::pickFolder('Title')`, `Desktop::pickFile('Title')`, `Desktop::getPreference()` / `setPreference()`.

## 5. React + Vite Inside Desktop
1. Always run `npm run build` before `php cli.php desktop:build` so `public/build/.vite/manifest.json` exists.
2. `desktop:build` automatically excludes `public/hot` from `dist/desktop/app/` so packaged builds always load local `public/build/` assets offline.
3. Send `X-CSRF-Token: window.__LILA__?.csrf` and `credentials: 'include'` on all `POST`/`PUT`/`DELETE` calls to `/api/*` and `/_lila/desktop/backup`.

## Verification Checklist
- Confirm `dist/desktop/app/.env` and `dist/desktop/app/public/hot` do **not** exist.
- Confirm `dist/desktop/app/desktop/.secrets` exists and contains no web/DB/SMTP secrets.
- Test unauthenticated `GET /` returns `401`, and `GET /dashboard?_desktop_token=<token>` redirects and mounts cleanly.

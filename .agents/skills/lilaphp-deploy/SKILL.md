---
name: lilaphp-deploy
description: >-
  Deploy and manage LilaPHP v2.3+ apps on Linux VPS servers via remote SSH
  (deploy:init, deploy:push, deploy:rollback) or local VPS setup (deploy:setup,
  deploy:update) using FrankenPHP or PHP-FPM ondemand behind Nginx + Certbot.
  Use for any deployment, server troubleshooting, or production readiness task.
---

# LilaPHP VPS Deployment (No Docker)

Use this guide when configuring, deploying, rolling back, or troubleshooting LilaPHP in production.

## 1. Two Supported Workflows

### A) Remote SSH Deploy (from Windows, macOS, or Linux)
```bash
php cli.php deploy:init              # probes VPS via SSH, picks FrankenPHP or PHP-FPM ondemand
php cli.php deploy:push --setup      # first time: provisions VPS, uploads release, activates
php cli.php deploy:push              # subsequent deploys: tarball -> migrate -> optimize -> atomic symlink
php cli.php deploy:rollback          # instant rollback to previous release + /_lila/ping check
```
Useful `deploy:init` flags:
- `--ssh-key=/path/to/id_ed25519` — explicit SSH identity file (recommended on Windows/WSL)
- `--no-certbot` — skip Let's Encrypt (useful for staging, private networks, or behind a reverse proxy/tunnel)
- `--no-nginx` — generate app runtime only without touching Nginx
- `--no-probe` — do not SSH into the VPS during `deploy:init` (by default it detects FrankenPHP and the PHP-FPM version, also with `--yes`)

After a remote deploy, `deploy:status|restart|stop|start|logs|remove` run on the VPS over SSH (they read `deploy/config.json` when the service is not installed locally). `deploy:push --setup` regenerates `deploy/setup.sh` from `config.json` (framework logic); `nginx.conf`, `Caddyfile`, units and `.env.production` are kept as you edited them. Releases skip `tests/`, `.agents/`, `AGENTS.md`, `desktop/`, `deploy/`, `build/`, `dist/` only at the project root.
If port 80 is held by the stock `frankenphp.service` of the apt package (unmodified, no `Caddyfile.d` sites), `setup.sh` disables it; any other custom service on :80 stops the setup with a clear message.

### B) Local Linux VPS Deploy (run directly on the server as root)
```bash
sudo php cli.php deploy:setup
sudo php cli.php deploy:update
php cli.php deploy:status
sudo php cli.php deploy:restart   # or stop / start / remove
php cli.php deploy:logs
```

## 2. Choosing FrankenPHP vs PHP-FPM (`pm = ondemand`)
- **FrankenPHP** (default): dedicated systemd service on `127.0.0.1:<port>` with its own `Caddyfile` (`admin off`). Best for main apps and high throughput (optional `--worker` mode).
  - Note: FrankenPHP ships its own PHP runtime. Check extensions with `frankenphp php-cli -m` (or `php cli.php doctor`). On Ubuntu packages where FrankenPHP is at `/usr/bin/frankenphp` and PHP < 8.6, `setup.sh` / `deploy:push` dynamically resolves the binary path and falls back to system `php` CLI for migrations.
- **PHP-FPM (`pm = ondemand`)**: dedicated pool per app using ~0 MB RAM when idle. Best for hosting many low-traffic sites on one small VPS.
  - `setup.sh` creates an initial `current` symlink before running `php-fpm -t`, installs missing PHP extensions (`sqlite3`, `mbstring`, `curl`, `xml`, `zip`) even when PHP-FPM is already present, and sets `chown` on `shared/storage`.

## 3. Remote VPS Directory Layout
```text
/opt/<app>/
├── releases/<timestamp>/    # immutable code releases
├── shared/
│   ├── .env                 # NEVER overwritten if it already exists
│   └── storage/             # SQLite DB, sessions, logs, uploads, backups
└── current -> releases/...  # atomic symlink switched after migrate + optimize
```

## 4. Production Readiness & Pitfalls
1. **PHP2Shell (CVE-2026-109618 / CVE-2026-109619)**: require PHP **8.3.36+**, **8.4.27+**, **8.5.12+**, or a distro-backported package (verified automatically by `php cli.php doctor` and `deploy:setup`). Check FrankenPHP's embedded PHP version too (`frankenphp version`).
2. **Line endings on Windows**: `DeployRemote` writes shell scripts with `LF` (`\n`). Never edit generated `deploy/*.sh` with CRLF before uploading.
3. **Database write permissions**: if SQLite throws `attempt to write a readonly database` after deploy, verify `/opt/<app>/shared/storage` and its SQLite files are owned by the service user (`www-data` or configured deploy user).
4. **Assets before deploy**:
   - Tailwind: `php cli.php css:build --yes` produces minified `public/css/app.css` (used automatically when `APP_DEBUG=false`).
   - React + Vite (if used): run `npm run build` so `public/build/.vite/manifest.json` is included in the release tarball (never ship `public/hot`).
5. **Pre-deploy check**: always run `php cli.php doctor`, `php cli.php migrate --plan`, and `php cli.php test` locally before `deploy:push`.

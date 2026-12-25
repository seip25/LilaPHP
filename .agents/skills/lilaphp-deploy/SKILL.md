---
name: lilaphp-deploy
description: >-
  Deploy and manage LilaPHP v2.6+ apps on Linux VPS servers via remote SSH
  (deploy, deploy:push, deploy:rollback) or local VPS setup (deploy:setup,
  deploy:update) using PHP-FPM (default) or FrankenPHP behind Nginx + Certbot.
  Use for any deployment, server troubleshooting, or production readiness task.
---

# LilaPHP VPS Deployment (No Docker)

Use this guide when configuring, deploying, rolling back, or troubleshooting LilaPHP in production.

## 1. Two Supported Workflows

### A) Remote SSH Deploy (from Windows, macOS, or Linux)
```bash
php cli.php deploy                   # first time asks domain + SSH, provisions the VPS and publishes; then just pushes
php cli.php deploy --yes --domain=example.com --ssh=root@host --ssh-key=~/.ssh/id_ed25519   # non-interactive
php cli.php deploy:init              # only generate deploy/ (--force regenerates, keeps .bak; --advanced asks everything)
php cli.php deploy:push --setup      # push and provision again (after editing nginx.conf, the pool, config.json...)
php cli.php deploy:rollback          # previous healthy release + /_lila/ping check
```
Flags for the first run (or `deploy:init --force`): `--runtime=frankenphp`, `--no-www`, `--no-certbot`, `--no-nginx`, `--upload-mb=25`, `--worker` (task worker), `--no-backup`, `--ppa` (allow the Ondřej Surý repository), `--no-probe`.

The SSH user must be root or have passwordless sudo. Each push: PHP2Shell check (`--allow-vulnerable-php` to skip) → database backup → migrate → optimize → switch `current` → graceful reload → health check. If the new release does not answer `/_lila/ping`, or `/` returns 5xx, the previous release is restored automatically and the command exits 1. **Migrations are not reverted**; the pre-deploy backup is in `shared/storage/backups/pre-deploy`.

After a remote deploy, `deploy:status|restart|stop|start|logs|remove` run on the VPS over SSH (they read `deploy/config.json` when the service is not installed locally). `setup.sh` is always regenerated from `config.json`; `nginx.conf`, the pool, `Caddyfile`, units and `.env.production` are kept as you edited them. Releases skip `tests/`, `.agents/`, `AGENTS.md`, `desktop/`, `deploy/`, `build/`, `dist/` only at the project root.
If port 80 is held by the stock `frankenphp.service` of the apt package (unmodified, no `Caddyfile.d` sites), `setup.sh` disables it; any other custom service on :80 stops the setup with a clear message.

### B) Local Linux VPS Deploy (run directly on the server as root)
```bash
sudo php cli.php deploy:setup     # PHP-FPM by default; --runtime=frankenphp|php
sudo php cli.php deploy:update    # git pull -> backup -> migrate -> optimize -> reload -> ping
php cli.php deploy:status
sudo php cli.php deploy:restart   # or stop / start / remove
php cli.php deploy:logs
```

## 2. PHP-FPM (default) vs FrankenPHP
- **PHP-FPM** (default, Debian/Ubuntu): one `pm = ondemand` pool and one Linux user (`lila-<service>`) per app, ~0 MB while idle, children sized from RAM, uploads equal in Nginx and PHP, requests over 5 s logged to `/var/log/<service>-slow.log`.
- **FrankenPHP** (`--runtime=frankenphp`): dedicated systemd service on `127.0.0.1:<port>` with its own `Caddyfile` (`admin off`). For one high-traffic app (optional worker mode: `"worker_mode": true` in `config.json`). It ships its own PHP: check extensions with `frankenphp php-cli -m`.
- Projects with an existing `deploy/config.json` or service keep their runtime. To switch: `deploy:init --force --runtime=php-fpm` and `deploy:push --setup` (or `deploy:setup --runtime=php-fpm` on the server); the old service or pool is removed.

## 3. Remote VPS Directory Layout
```text
/opt/<app>/
├── releases/<timestamp>/    # immutable code releases
├── shared/
│   ├── .env                 # from deploy/.env.production on the first deploy, then NEVER overwritten: edit it on the VPS
│   └── storage/             # SQLite DB, sessions, logs, uploads, backups
└── current -> releases/...  # atomic symlink switched after migrate + optimize
```

## 4. Production Readiness & Pitfalls
1. **PHP2Shell (CVE-2026-109618 / CVE-2026-109619)**: require PHP **8.3.36+**, **8.4.27+**, **8.5.12+**, or a distro-backported package (verified by `php cli.php doctor [--security]`, `deploy:setup` and every `deploy`). Check FrankenPHP's embedded PHP version too (`frankenphp version`).
2. **Line endings on Windows**: `DeployRemote` writes shell scripts with `LF` (`\n`). Never edit generated `deploy/*.sh` with CRLF before uploading.
3. **Database write permissions**: if SQLite throws `attempt to write a readonly database` after deploy, verify `/opt/<app>/shared/storage` and its SQLite files are owned by the app user (`lila-<service>`; `user` in `config.json`).
4. **Assets before deploy**:
   - Tailwind: `php cli.php css:build --yes` produces minified `public/css/app.css` (used automatically when `APP_DEBUG=false`).
   - React + Vite (if used): run `npm run build` so `public/build/.vite/manifest.json` is included in the release tarball (never ship `public/hot`).
5. **Pre-deploy check**: always run `php cli.php doctor`, `php cli.php migrate --plan`, and `php cli.php test` locally before `deploy:push`.
6. **MySQL/PostgreSQL**: the database must already exist on the VPS. The first `deploy` generates `deploy/.env.production` and stops until `DB_PASSWORD` is filled in. PostgreSQL has no automatic pre-deploy backup.
7. **HTTPS pending**: if Certbot failed (DNS not pointing yet) the site stays on HTTP; repeat with `deploy:push --setup`.

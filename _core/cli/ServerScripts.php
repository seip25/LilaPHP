<?php

declare(strict_types=1);

namespace Cli;

/**
 * Config files and bash blocks shared by the remote (deploy:push) and local (deploy:setup) workflows.
 *
 * Every script is `vars()` (quoted values) + static blocks, and runs as root under `set -euo pipefail`.
 * Expected variables: SERVICE, APP_USER, RUNTIME, PHP_VER, DB_TYPE, STAGING (generated files),
 * STATE_DIR (what was applied last time) and, for Nginx, DOMAIN, CERTBOT, CERTBOT_ARGS.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
 */
final class ServerScripts
{
    /** Memory reserved per PHP-FPM child when sizing the pool. */
    private const CHILD_MB = 40;

    /**
     * POSIX single quotes. escapeshellarg() is wrong here: on Windows it emits cmd.exe quoting.
     *
     * @param string $value Any text.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * @param array<string, string|int|bool> $vars Name => value.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function vars(array $vars): string
    {
        $out = '';
        foreach ($vars as $name => $value) {
            $out .= $name . '=' . self::quote(is_bool($value) ? ($value ? '1' : '0') : (string) $value) . "\n";
        }
        return $out;
    }

    /**
     * Own Linux user per app, so one site cannot read another site's .env or database.
     *
     * @param string $service SERVICE_NAME of the app.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function appUser(string $service): string
    {
        return rtrim(substr('lila-' . $service, 0, 32), '-');
    }

    /**
     * Half of the RAM that the pools of the other apps have not reserved (ondemand: children only exist while there
     * is traffic). That way several apps on one server never add up to more than its memory.
     *
     * @param int $ramMb Memory of the server.
     * @param int $others Children already reserved by other pools (`otherChildren()`).
     * @return int
     *
     * @example
     * ```php
     * ServerScripts::maxChildren(6000);     // 50
     * ServerScripts::maxChildren(6000, 98); // 26
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function maxChildren(int $ramMb, int $others = 0): int
    {
        return $ramMb <= 0 ? 10 : max(4, min(50, intdiv($ramMb - $others * self::CHILD_MB, 2 * self::CHILD_MB)));
    }

    /**
     * Children reserved by the pools of the other apps.
     *
     * @param string $pools Text of the pool files, one after another.
     * @param string $service Pool of this app, which does not count.
     * @return int
     *
     * @example
     * ```php
     * ServerScripts::otherChildren("[tienda]\npm.max_children = 12\n[blog]\npm.max_children = 8", 'blog'); // 12
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function otherChildren(string $pools, string $service): int
    {
        $children = [];
        $pool = '';
        preg_match_all('/^\s*(?:\[([^\]\r\n]+)\]|pm\.max_children\s*=\s*(\d+))/m', $pools, $lines, PREG_SET_ORDER);
        foreach ($lines as $line) {
            if (isset($line[2])) {
                $children[$pool] = (int) $line[2];
            } else {
                $pool = trim($line[1]);
            }
        }
        unset($children[$service]);
        return array_sum($children);
    }

    /**
     * Explains a mismatch between the upload limit of Nginx and the one of the PHP pool, when somebody edited one of
     * the two files.
     *
     * @param string $nginx Text of the Nginx site.
     * @param string $pool Text of the PHP-FPM pool.
     * @return array{nginx: string, php: string, blocks: string}|null `blocks`: who rejects first (`nginx` or `php`). null = they agree.
     *
     * @example
     * ```php
     * ServerScripts::uploadMismatch('client_max_body_size 2m;', 'php_admin_value[upload_max_filesize] = 25M');
     * // ['nginx' => '2m', 'php' => '25M', 'blocks' => 'nginx']
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function uploadMismatch(string $nginx, string $pool): ?array
    {
        $bytes = static fn (string $size): int => (int) $size * (1024 ** (int) strpos(' kmg', strtolower(substr($size, -1))));
        $limit = static fn (string $key): string => preg_match('/^\s*php(?:_admin)?_value\[' . $key . '\]\s*=\s*(\d+[kmg]?)/mi', $pool, $m) === 1 ? $m[1] : '';
        $file = $limit('upload_max_filesize');
        if ($file === '') {
            return null;
        }
        $post = $limit('post_max_size') ?: $file;
        // Nginx allows 1m when the site says nothing, and 0 means no limit.
        preg_match_all('/^[^#\n]*\bclient_max_body_size\s+(\d+[kmg]?)\s*;/mi', $nginx, $m);
        $sizes = $m[1] ?: ['1m'];
        usort($sizes, static fn (string $a, string $b): int => $bytes($b) <=> $bytes($a));
        $body = in_array(0, array_map($bytes, $sizes), true) ? '0' : $sizes[0];
        if ($body !== '0' && $bytes($body) < $bytes($file)) {
            return ['nginx' => $body, 'php' => $file, 'blocks' => 'nginx'];
        }
        return $body === '0' || $bytes($body) > $bytes($post) ? ['nginx' => $body, 'php' => $post, 'blocks' => 'php'] : null;
    }

    /**
     * PHP extensions the app needs on the server: the base ones, the database driver, the `ext-*` of composer.json and
     * Redis when it is used.
     *
     * @param string $dbType sqlite, mysql or pgsql.
     * @param bool $redis The cache or the queue uses Redis.
     * @param string $project Folder of the project (to read composer.json).
     * @return array<int, string> Names as PHP prints them in `php -m`.
     *
     * @example
     * ```php
     * ServerScripts::extensions('mysql', false, Config::$DIR_PROJECT);
     * // ['mbstring', 'xml', 'curl', 'zip', 'opcache', 'pdo_mysql', ...]
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#extensiones
     */
    public static function extensions(string $dbType, bool $redis = false, string $project = ''): array
    {
        $list = ['mbstring', 'xml', 'curl', 'zip', 'opcache', ['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'][$dbType] ?? 'pdo_sqlite'];
        if ($redis) {
            $list[] = 'redis';
        }
        $composer = $project !== '' ? json_decode((string) @file_get_contents($project . '/composer.json'), true) : null;
        foreach (array_keys(is_array($composer) ? (array) ($composer['require'] ?? []) : []) as $package) {
            if (preg_match('/^ext-([a-z0-9_-]+)$/i', (string) $package, $m) === 1) {
                $list[] = strtolower(str_replace('-', '_', $m[1]));
            }
        }
        return array_values(array_unique($list));
    }

    /**
     * Shell variables that the PHP block needs: first patched releases and required extensions.
     *
     * @param array<int, string> $extensions From extensions().
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#extensiones
     */
    public static function phpVars(array $extensions): string
    {
        $secure = [];
        foreach (Doctor::SECURE_PHP as $minor => $release) {
            $secure[] = "{$minor}={$release}";
        }
        return self::vars(['SECURE_PHP' => implode(' ', $secure), 'EXTENSIONS' => implode(' ', $extensions)]);
    }

    /**
     * PHP-FPM pool of one app: its own user, socket, limits and process manager.
     *
     * `pm`: `ondemand` (default, no processes while idle), `dynamic` (some always ready) or `static` (fixed number).
     *
     * @param array{service: string, user: string, data_dir: string, max_children?: int, upload_mb?: int, pm?: string, idle_timeout?: int, max_requests?: int, memory_mb?: int, ws_port?: int} $c
     * @return string
     *
     * @example
     * ```php
     * ServerScripts::fpmPool(['service' => 'tienda', 'user' => 'lila-tienda', 'data_dir' => '/var/www/tienda/shared/storage', 'pm' => 'dynamic', 'max_children' => 12]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function fpmPool(array $c): string
    {
        $children = (int) ($c['max_children'] ?? 10);
        $upload = max(1, (int) ($c['upload_mb'] ?? 25));
        $post = $upload + 2;
        $pm = in_array($c['pm'] ?? '', ['dynamic', 'static'], true) ? $c['pm'] : 'ondemand';
        $idle = max(1, (int) ($c['idle_timeout'] ?? 10));
        $requests = max(0, (int) ($c['max_requests'] ?? 500));
        $memory = max(32, (int) ($c['memory_mb'] ?? 128));
        $ready = max(1, intdiv($children, 4));
        $manager = match ($pm) {
            'dynamic' => "; dynamic: some processes always ready (faster first request, more RAM while idle).\npm = dynamic\npm.max_children = {$children}\n"
                . "pm.start_servers = {$ready}\npm.min_spare_servers = {$ready}\npm.max_spare_servers = " . max($ready, intdiv($children, 2)),
            'static' => "; static: always the same number of processes, for a server dedicated to this app.\npm = static\npm.max_children = {$children}",
            default => "; ondemand: ~0 MB while idle. Raise max_children if the FPM log says it was reached.\npm = ondemand\npm.max_children = {$children}\n"
                . "pm.process_idle_timeout = {$idle}s",
        };
        $ws = (int) ($c['ws_port'] ?? 0) > 0 ? "\nenv[WS_PORT] = " . (int) $c['ws_port'] : '';
        return <<<INI
; LilaPHP app "{$c['service']}": its own pool, user and socket.
[{$c['service']}]
user = {$c['user']}
group = {$c['user']}

listen = /run/php/{$c['service']}.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

{$manager}
pm.max_requests = {$requests}

; Kill stuck requests, log the slow ones with their stack trace.
request_terminate_timeout = 300s
request_slowlog_timeout = 5s
slowlog = /var/log/{$c['service']}-slow.log
catch_workers_output = yes

env[DATA_DIR] = {$c['data_dir']}{$ws}
clear_env = no

; Keep in sync with client_max_body_size in the Nginx site.
php_admin_value[upload_max_filesize] = {$upload}M
php_admin_value[post_max_size] = {$post}M
php_admin_value[memory_limit] = {$memory}M
php_admin_flag[expose_php] = off
php_admin_flag[opcache.enable] = on
; OPcache memory is shared by every pool: check file permissions before serving a cached script.
php_admin_flag[opcache.validate_permission] = on

INI;
    }

    /**
     * HTTP site. Certbot adds the HTTPS server block and the redirect to the installed copy.
     *
     * With `ws_port` it also publishes the WebSocket server at `/ws`.
     *
     * @param array{domain: string, with_www: bool, public: string, runtime: string, service: string, port: int, upload_mb?: int, ws_port?: int} $c
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function nginxSite(array $c): string
    {
        $names = $c['domain'] . ($c['with_www'] ? " www.{$c['domain']}" : '');
        $body = max(1, (int) ($c['upload_mb'] ?? 25)) + 2;
        $fpm = $c['runtime'] === 'php-fpm';
        $target = $fpm ? "PHP-FPM pool {$c['service']}" : "127.0.0.1:{$c['port']}";
        $app = $fpm ? self::nginxFpm("/run/php/{$c['service']}.sock") : self::nginxProxy((int) $c['port']);
        $fallback = $fpm ? '/index.php?$query_string' : '@app';
        if ((int) ($c['ws_port'] ?? 0) > 0) {
            $app = self::nginxWs((int) $c['ws_port']) . "\n\n" . $app;
        }

        return <<<NGINX
# {$c['domain']} → LilaPHP ({$target})
server {
    listen 80;
    listen [::]:80;
    server_name {$names};

    root {$c['public']};
    client_max_body_size {$body}m;
    server_tokens off;

    gzip on;
    gzip_comp_level 5;
    gzip_min_length 512;
    gzip_vary on;
    gzip_types text/plain text/css application/javascript application/json image/svg+xml application/xml;

    location ^~ /.well-known/ {
        try_files \$uri =404;
    }

    # Static files straight from disk (versioned with ?v=, safe to cache long)
    location ~* \.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|txt|xml|webmanifest|pdf)$ {
        try_files \$uri {$fallback};
        expires 30d;
        add_header Cache-Control "public";
        access_log off;
    }

{$app}
}

NGINX;
    }

    /**
     * Nginx block for PHP-FPM.
     *
     * @param string $sock
     * @return string
     */
    private static function nginxFpm(string $sock): string
    {
        return <<<NGINX
    location / {
        try_files \$uri /index.php?\$query_string;
    }

    # \$realpath_root: a new release is a new path, so OPcache never mixes two releases.
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_read_timeout 60s;
        fastcgi_pass unix:{$sock};
    }

    # Never serve dotfiles or other PHP sources
    location ~ (\.php$|/\.) {
        return 404;
    }
NGINX;
    }

    /**
     * Nginx block for a local port.
     *
     * @param int $port
     * @return string
     */
    private static function nginxProxy(int $port): string
    {
        return <<<NGINX
    # Never serve PHP sources or dotfiles
    location ~ (\.php$|/\.) {
        try_files /nonexistent @app;
    }

    location / {
        try_files \$uri @app;
    }

    location @app {
        proxy_pass http://127.0.0.1:{$port};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 60s;
        proxy_send_timeout 60s;
    }
NGINX;
    }

    /**
     * Location of the WebSocket server: it only listens on 127.0.0.1.
     *
     * @param int $port
     * @return string
     */
    private static function nginxWs(int $port): string
    {
        return <<<NGINX
    location = /ws {
        proxy_pass http://127.0.0.1:{$port};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 1h;
        proxy_send_timeout 1h;
    }
NGINX;
    }

    /**
     * systemd unit of the WebSocket server (`ws:serve`).
     *
     * @param string $service SERVICE_NAME of the app.
     * @param string $user Linux user.
     * @param string $group Linux group.
     * @param string $dir Folder of the app.
     * @param string $php PHP command.
     * @param int $port WS_PORT.
     * @param string $dataDir DATA_DIR, when it is not storage/.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#websockets
     */
    public static function wsUnit(string $service, string $user, string $group, string $dir, string $php, int $port, string $dataDir = ''): string
    {
        $unit = self::workerUnit($service, $user, $group, $dir, $php, $dataDir);
        return str_replace(
            ['background jobs', "\nExecStart={$php} cli.php task:work"],
            ['WebSocket', "\nEnvironment=WS_PORT={$port}\nExecStart={$php} cli.php ws:serve"],
            $unit
        );
    }

    /**
     * systemd unit of the queue worker (`task:work`).
     *
     * @param string $service SERVICE_NAME of the app.
     * @param string $user Linux user.
     * @param string $group Linux group.
     * @param string $dir Folder of the app.
     * @param string $php PHP command.
     * @param string $dataDir DATA_DIR, when it is not storage/.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function workerUnit(string $service, string $user, string $group, string $dir, string $php, string $dataDir = ''): string
    {
        $env = $dataDir !== '' ? "\nEnvironment=DATA_DIR={$dataDir}" : '';
        return <<<UNIT
[Unit]
Description={$service} background jobs (LilaPHP)
After=network.target

[Service]
Type=simple
User={$user}
Group={$group}
WorkingDirectory={$dir}{$env}
ExecStart={$php} cli.php task:work
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target

UNIT;
    }

    /**
     * systemd unit that runs `db:backup`.
     *
     * @param string $service SERVICE_NAME of the app.
     * @param string $user Linux user.
     * @param string $dir Folder of the app.
     * @param string $php PHP command.
     * @param string $dataDir DATA_DIR, when it is not storage/.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function backupService(string $service, string $user, string $dir, string $php, string $dataDir = ''): string
    {
        $env = $dataDir !== '' ? "\nEnvironment=DATA_DIR={$dataDir}" : '';
        return <<<UNIT
[Unit]
Description={$service} database backup (LilaPHP)

[Service]
Type=oneshot
User={$user}
WorkingDirectory={$dir}{$env}
ExecStart={$php} cli.php db:backup --keep=14

UNIT;
    }

    /**
     * systemd timer of the daily backup.
     *
     * @param string $service SERVICE_NAME of the app.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function backupTimer(string $service): string
    {
        return <<<UNIT
[Unit]
Description=Daily backup for {$service}

[Timer]
OnCalendar=*-*-* 03:30:00
RandomizedDelaySec=900
Persistent=true

[Install]
WantedBy=timers.target

UNIT;
    }

    /** apt helper: installs only what is asked, without prompts. */
    public const APT = <<<'BASH'
APT_UPDATED=0
apt_install() {
  if ! command -v apt-get >/dev/null 2>&1; then
    echo "✖ Falta instalar: $* (este servidor no usa apt; instalalo a mano)."
    return 1
  fi
  if [ "$APT_UPDATED" = 0 ]; then
    apt-get update -qq || true
    APT_UPDATED=1
  fi
  local log
  log="$(mktemp)"
  # Hundreds of lines of dpkg hide the steps of the deploy: they are only shown when it fails.
  if ! DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get install -y -qq "$@" >"$log" 2>&1; then
    tail -n 25 "$log"
    rm -f "$log"
    echo "✖ apt-get install $* falló."
    return 1
  fi
  rm -f "$log"
}

BASH;

    public const USER = <<<'BASH'
if ! id "$APP_USER" >/dev/null 2>&1; then
  useradd --system --user-group --no-create-home --home-dir "$DATA_DIR" --shell /usr/sbin/nologin "$APP_USER"
  echo "✔ Usuario Linux $APP_USER (solo para esta app)"
fi

BASH;

    /** `php_is_safe <binary>`: false when that PHP is vulnerable to PHP2Shell. Needs SECURE_PHP. Sets PHP_FULL and PHP_MIN. */
    public const PHP_SAFE = <<<'BASH'
php_is_safe() {
  local minor log
  PHP_FULL="$("$1" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION.".".PHP_RELEASE_VERSION;' 2>/dev/null || true)"
  minor="${PHP_FULL%.*}"
  PHP_MIN="$(echo "$SECURE_PHP" | tr ' ' '\n' | sed -n "s/^$minor=//p")"
  if [ -z "$PHP_MIN" ] || [ "$(printf '%s\n%s\n' "$PHP_MIN" "$PHP_FULL" | sort -V | head -n 1)" = "$PHP_MIN" ]; then return 0; fi
  # Debian and Ubuntu fix it without changing the version number: it is in the package changelog.
  for log in "/usr/share/doc/php$minor-common/changelog.Debian.gz" "/usr/share/doc/php$minor-cli/changelog.Debian.gz"; do
    if zgrep -Eq 'CVE-2026-10961[89]' "$log" 2>/dev/null; then return 0; fi
  done
  return 1
}

BASH;

    /**
     * First step of every deploy: PHP-FPM installed, patched against PHP2Shell and with the extensions of the app.
     * Sets PHP_VER (when `auto`), PHP_CLI and FPM_UNIT.
     */
    public const PHP = self::PHP_SAFE . <<<'BASH'
php_candidate() {
  LC_ALL=C apt-cache policy "php$1-fpm" 2>/dev/null | grep -E 'Candidate: [0-9]' >/dev/null
}
if [ "$PHP_VER" = "auto" ]; then
  PHP_VER=""
  for v in 8.5 8.4 8.3; do
    if command -v "php-fpm$v" >/dev/null 2>&1; then PHP_VER="$v"; break; fi
  done
  if [ -z "$PHP_VER" ]; then
    apt-get update -qq || true
    APT_UPDATED=1
    for v in 8.5 8.4 8.3; do
      if php_candidate "$v"; then PHP_VER="$v"; break; fi
    done
  fi
  PHP_VER="${PHP_VER:-8.4}"
fi

if ! command -v "php-fpm$PHP_VER" >/dev/null 2>&1; then
  if [ "$APT_UPDATED" = 0 ]; then apt-get update -qq || true; APT_UPDATED=1; fi
  if ! php_candidate "$PHP_VER"; then
    . /etc/os-release
    if [ "${ALLOW_PPA:-0}" != 1 ]; then
      echo "✖ ${PRETTY_NAME:-Este sistema} no trae php$PHP_VER-fpm en sus repositorios."
      echo "   Usá la versión que ofrece tu distro (php_version en deploy/config.json) o aceptá el repositorio"
      echo "   de Ondřej Surý: php cli.php deploy:init --force --ppa"
      exit 1
    fi
    echo "› Agregando el repositorio de Ondřej Surý (php$PHP_VER)..."
    if [ "${ID:-}" = "ubuntu" ]; then
      apt_install software-properties-common
      add-apt-repository -y ppa:ondrej/php
    else
      apt_install ca-certificates curl
      curl -fsSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg
      echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/php-sury.list
    fi
    apt-get update -qq
  fi
  echo "› Instalando PHP $PHP_VER-FPM..."
  apt_install "php$PHP_VER-fpm" "php$PHP_VER-cli"
fi
command -v "php$PHP_VER" >/dev/null 2>&1 || apt_install "php$PHP_VER-cli"

PHP_CLI="/usr/bin/php$PHP_VER"
FPM_UNIT="php$PHP_VER-fpm"

if ! php_is_safe "php$PHP_VER" && [ "${UPGRADE_PHP:-0}" = 1 ]; then
  echo "› PHP $PHP_FULL es vulnerable a PHP2Shell: se actualizan los paquetes de PHP $PHP_VER..."
  apt-get update -qq || true
  APT_UPDATED=1
  # shellcheck disable=SC2046
  apt_install --only-upgrade $(dpkg-query -W -f='${db:Status-Abbrev} ${Package}\n' "php$PHP_VER*" 2>/dev/null | awk '$1 == "ii" {print $2}')
fi
if php_is_safe "php$PHP_VER"; then
  echo "✔ PHP $PHP_FULL sin PHP2Shell (CVE-2026-109618/109619)"
elif [ "${ALLOW_VULNERABLE:-0}" = 1 ] || grep -Eqs '^PHP_SECURITY_PATCHED="?(true|1)' "${ENV_FILE:-/nonexistent}"; then
  echo "⚠  PHP $PHP_FULL figura como vulnerable a PHP2Shell y se sigue porque lo indicaste."
else
  echo "✖ PHP $PHP_FULL es vulnerable a PHP2Shell (CVE-2026-109618/109619): hace falta $PHP_MIN o el paquete parcheado de tu distro."
  echo "   No se tocó nada. Actualizalo y repetí el deploy, o usá --upgrade-php para que lo haga el deploy."
  echo "   Si ya verificaste que tu PHP tiene el parche: --allow-vulnerable-php."
  exit 1
fi

has_ext() {
  "php$PHP_VER" -m 2>/dev/null | tr 'A-Z' 'a-z' | grep -E "^(zend )?$1\$" >/dev/null
}
ext_package() {
  case "$1" in
    pdo_sqlite|sqlite3) echo sqlite3 ;;
    pdo_mysql|mysqli|mysqlnd) echo mysql ;;
    pdo_pgsql|pgsql) echo pgsql ;;
    xml|dom|simplexml|xmlreader|xmlwriter|xsl) echo xml ;;
    *) echo "$1" | tr '_' '-' ;;
  esac
}
MISSING=""
for ext in $EXTENSIONS; do
  if ! has_ext "$ext"; then MISSING="$MISSING php$PHP_VER-$(ext_package "$ext")"; fi
done
if [ -n "$MISSING" ]; then
  echo "› Instalando extensiones PHP:$MISSING"
  # shellcheck disable=SC2086
  apt_install $MISSING || true
fi
MISSING=""
for ext in $EXTENSIONS; do
  # Installed but turned off for this version.
  if ! has_ext "$ext"; then phpenmod -v "$PHP_VER" "$ext" >/dev/null 2>&1 || true; fi
  if ! has_ext "$ext"; then MISSING="$MISSING $ext"; fi
done
if [ -n "$MISSING" ]; then
  echo "✖ Faltan extensiones de PHP $PHP_VER que tu distro no ofrece:$MISSING"
  exit 1
fi
# The cache works without APCu (it uses files), so it does not stop the deploy.
if ! has_ext apcu; then apt_install "php$PHP_VER-apcu" >/dev/null 2>&1 || true; fi
if has_ext apcu; then
  echo "✔ Extensiones PHP: $EXTENSIONS apcu"
  # APCu memory is shared by all the apps of this PHP-FPM; 32 MB by default.
  if ! grep -Eqrs '^[[:space:]]*apc\.shm_size' "/etc/php/$PHP_VER/fpm/"; then
    printf '; LilaPHP: cache memory shared by the apps of this PHP-FPM.\napc.shm_size = 64M\n' > "/etc/php/$PHP_VER/fpm/conf.d/90-lilaphp-apcu.ini"
  fi
else
  echo "✔ Extensiones PHP: $EXTENSIONS"
  echo "⚠  APCu no está disponible: la caché usa archivos."
fi

BASH;

    /**
     * This app's pool. Goes after PHP and USER.
     */
    public const FPM = <<<'BASH'
POOL_DIR="/etc/php/$PHP_VER/fpm/pool.d"

# With the stock timeout (0) every reload cuts the requests in progress of ALL the apps of this PHP-FPM.
GRACEFUL="$POOL_DIR/00-lilaphp-graceful.conf"
if [ ! -f "$GRACEFUL" ] && "php-fpm$PHP_VER" -tt 2>&1 | grep 'process_control_timeout = 0s' >/dev/null; then
  printf '; LilaPHP: let running requests finish on reload.\n[global]\nprocess_control_timeout = 10s\n' > "$GRACEFUL"
fi

POOL="$POOL_DIR/$SERVICE.conf"
OLD_POOL=""
if [ -f "$POOL" ]; then
  OLD_POOL="$(mktemp)"
  cp -p "$POOL" "$OLD_POOL"
fi
install -m 0644 "$STAGING/$SERVICE-fpm.conf" "$POOL"
if ! "php-fpm$PHP_VER" -t; then
  if [ -n "$OLD_POOL" ]; then cp -p "$OLD_POOL" "$POOL"; else rm -f "$POOL"; fi
  echo "✖ php-fpm -t falló: se restauró la configuración anterior (las demás apps no se tocaron)."
  exit 1
fi
if [ -n "$OLD_POOL" ]; then rm -f "$OLD_POOL"; fi
# The same app under another PHP version would fight for the socket.
for other in /etc/php/*/fpm/pool.d/"$SERVICE.conf"; do
  if [ -f "$other" ] && [ "$other" != "$POOL" ]; then
    rm -f "$other"
    systemctl reload-or-restart "php$(echo "$other" | cut -d/ -f4)-fpm" || true
  fi
done
systemctl enable "$FPM_UNIT" >/dev/null 2>&1 || true
if systemctl is-active --quiet "$FPM_UNIT"; then systemctl reload "$FPM_UNIT"; else systemctl restart "$FPM_UNIT"; fi
echo "✔ PHP-FPM $PHP_VER: pool $SERVICE (usuario $APP_USER)"

BASH;

    /** The app moved from FrankenPHP / php -S to PHP-FPM: its old service is no longer needed. */
    public const DROP_SERVICE = <<<'BASH'
if [ -f "/etc/systemd/system/$SERVICE.service" ]; then
  systemctl disable --now "$SERVICE.service" || true
  rm -f "/etc/systemd/system/$SERVICE.service"
  systemctl daemon-reload
  echo "› Se quitó $SERVICE.service: ahora la app corre en PHP-FPM."
fi

BASH;

    /**
     * Installs the site and the certificate. Never leaves a broken site enabled and never downgrades
     * a site that already has HTTPS.
     */
    public const NGINX = <<<'BASH'
has_https() { grep -Eq '^[^#]*listen[^;]*443' "$1" 2>/dev/null; }

# Certbot writes the HTTPS block without HTTP/2. Sites with their own certificate are not touched.
enable_http2() {
  grep -Eq '^[^#]*listen[^;]*443 ssl.*managed by Certbot' "$1" 2>/dev/null || return 0
  if grep -Eq '^[^#]*http2' "$1" || ! nginx -V 2>&1 | grep -- --with-http_v2_module >/dev/null; then return 0; fi
  local copy version
  copy="$(mktemp)"
  cp "$1" "$copy"
  version="$(nginx -v 2>&1 | sed 's|.*nginx/\([0-9.]*\).*|\1|')"
  if [ "$(printf '%s\n' 1.25.1 "$version" | sort -V | head -n 1)" = 1.25.1 ]; then
    sed -i -E 's/^([[:space:]]*)(listen 443 ssl.*)$/\1\2\n\1http2 on;/' "$1"
  else
    sed -i -E 's/^([[:space:]]*listen (\[::\]:)?443 ssl)/\1 http2/' "$1"
  fi
  if nginx -t >/dev/null 2>&1; then
    echo "✔ Nginx: HTTP/2 activado."
  else
    cp "$copy" "$1"
    echo "⚠  Nginx no aceptó HTTP/2: el sitio sigue en HTTPS como estaba."
  fi
  rm -f "$copy"
}

command -v nginx >/dev/null 2>&1 || apt_install nginx || true
if ! command -v nginx >/dev/null 2>&1; then
  echo "✖ Nginx no está instalado."
  exit 1
fi
if [ -d /etc/nginx/sites-available ]; then
  TARGET="/etc/nginx/sites-available/$DOMAIN.conf"
  ENABLED="/etc/nginx/sites-enabled/$DOMAIN.conf"
else
  TARGET="/etc/nginx/conf.d/$DOMAIN.conf"
  ENABLED=""
fi
SITE="$(mktemp)"
cp "$STAGING/$NGINX_FILE" "$SITE"
if [ ! -f /proc/net/if_inet6 ]; then
  # Without IPv6 in the kernel `listen [::]:80` makes nginx refuse to start.
  sed -i '/^[[:space:]]*listen \[::\]/d' "$SITE"
  if [ -L /etc/nginx/sites-enabled/default ] && ! dpkg -V nginx-common 2>/dev/null | grep sites-available/default >/dev/null \
    && grep -q '^[[:space:]]*listen \[::\]' /etc/nginx/sites-available/default 2>/dev/null; then
    echo "› Sin IPv6: se deshabilita el sitio de ejemplo de Nginx (default), que impide arrancarlo."
    rm -f /etc/nginx/sites-enabled/default
  fi
fi

APPLIED="$STATE_DIR/nginx.conf.applied"
BACKUP=""
restore_site() {
  if [ -n "$BACKUP" ]; then cp "$BACKUP" "$TARGET"; else rm -f "$TARGET" ${ENABLED:+"$ENABLED"}; fi
}
if [ -f "$TARGET" ] && cmp -s "$SITE" "$APPLIED"; then
  echo "› Nginx: el sitio no cambió (se conserva $TARGET)."
else
  if [ -f "$TARGET" ]; then
    BACKUP="$TARGET.bak.$(date +%Y%m%d%H%M%S)"
    cp "$TARGET" "$BACKUP"
    echo "› Nginx: sitio anterior respaldado en $BACKUP"
  fi
  install -m 0644 "$SITE" "$TARGET"
  if [ -n "$ENABLED" ]; then ln -sf "$TARGET" "$ENABLED"; fi
  if ! nginx -t; then
    restore_site
    if nginx -t >/dev/null 2>&1; then
      echo "✖ nginx -t falló con el sitio nuevo: se restauró la configuración anterior."
    else
      echo "✖ nginx -t falla por una configuración ajena a esta app: corregila y volvé a intentar."
    fi
    exit 1
  fi
fi

# Free port 80 only from known stock services; anything customized is left alone and reported.
P80="$(ss -tlnp 2>/dev/null | grep -E ':80 ' | grep -v nginx | head -n 1 || true)"
if [ -n "$P80" ]; then
  if echo "$P80" | grep apache2 >/dev/null; then
    echo "⚠  apache2 ocupa el puerto 80: se detiene y deshabilita para Nginx."
    systemctl disable --now apache2 2>/dev/null || true
  elif echo "$P80" | grep frankenphp >/dev/null && systemctl is-active --quiet frankenphp \
    && ! dpkg -V frankenphp 2>/dev/null | grep "/etc/frankenphp/Caddyfile" >/dev/null \
    && [ -z "$(ls -A /etc/frankenphp/Caddyfile.d 2>/dev/null | grep -i '\.caddyfile$' || true)" ]; then
    echo "⚠  frankenphp.service (servicio de ejemplo del paquete, sin sitios propios) ocupa el puerto 80: se deshabilita."
    systemctl disable --now frankenphp 2>/dev/null || true
  else
    restore_site
    echo "✖ El puerto 80 está en uso y no es un servicio de fábrica conocido:"
    echo "   $P80"
    echo "   Liberalo (o mové ese sitio detrás de Nginx) y volvé a ejecutar el deploy."
    exit 1
  fi
  sleep 1
fi
nginx_up() {
  if systemctl is-active --quiet nginx; then systemctl reload nginx; else systemctl enable --now nginx; fi
}

HTTPS_PENDING=0
if [ "$CERTBOT" = 1 ] && ! has_https "$TARGET"; then
  command -v certbot >/dev/null 2>&1 || apt_install certbot python3-certbot-nginx || true
  # A new certificate needs the HTTP site online. With an existing one, Certbot edits the file and
  # reloads by itself: reloading before would leave the site without HTTPS for a moment.
  if [ ! -e "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ] && { [ -z "$BACKUP" ] || ! has_https "$BACKUP"; }; then
    nginx_up
  fi
  # shellcheck disable=SC2086
  if ! certbot --nginx --non-interactive --agree-tos --redirect --keep-until-expiring --expand $CERTBOT_ARGS; then
    HTTPS_PENDING=1
  fi
fi
if [ -n "$BACKUP" ] && has_https "$BACKUP" && ! has_https "$TARGET"; then
  cp "$BACKUP" "$TARGET"
  nginx -t
  echo "⚠  El sitio ya tenía HTTPS y el nuevo no: se conserva la configuración anterior de Nginx."
elif [ "$HTTPS_PENDING" = 1 ]; then
  echo "⚠  Certbot no pudo emitir el certificado de $DOMAIN: el sitio queda en HTTP por ahora."
  echo "   Revisá que el DNS apunte a este servidor y repetí el setup (deploy:push --setup desde tu PC, o deploy:setup en el servidor)."
else
  install -m 0644 "$SITE" "$APPLIED"
fi
enable_http2 "$TARGET"
rm -f "$SITE"
nginx_up
echo "✔ Nginx configurado para $DOMAIN"

BASH;

    /**
     * Worker, WebSocket and backup units, when they were generated. `@PHP@` is only known on the server.
     */
    public const UNITS = <<<'BASH'
for unit in "$SERVICE-worker.service" "$SERVICE-ws.service" "$SERVICE-backup.service" "$SERVICE-backup.timer"; do
  if [ -f "$STAGING/$unit" ]; then
    sed "s|@PHP@|$PHP_CLI|" "$STAGING/$unit" > "/etc/systemd/system/$unit"
    chmod 0644 "/etc/systemd/system/$unit"
  fi
done
systemctl daemon-reload
if [ -f "$STAGING/$SERVICE-worker.service" ]; then
  systemctl enable "$SERVICE-worker.service"
  echo "✔ Worker: $SERVICE-worker.service"
fi
if [ -f "$STAGING/$SERVICE-ws.service" ]; then
  systemctl enable "$SERVICE-ws.service"
  echo "✔ WebSocket: $SERVICE-ws.service"
fi
if [ -f "$STAGING/$SERVICE-backup.timer" ]; then
  systemctl enable --now "$SERVICE-backup.timer"
  echo "✔ Backup diario: $SERVICE-backup.timer"
fi

BASH;

    /** `env_get <KEY>`: value of a key of ENV_FILE, without quotes. */
    public const ENV_GET = <<<'BASH'
env_get() {
  sed -n "s/^$1=//p" "$ENV_FILE" 2>/dev/null | tail -n 1 | sed -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}

BASH;

    /**
     * Installs MySQL/MariaDB or PostgreSQL when missing and creates the database and its user. Safe to repeat: it never
     * changes the password of a user that already exists. Needs DB_TYPE, DB_NAME, DB_USER and DB_PASSWORD.
     */
    public const DATABASE = <<<'BASH'
if [ "$DB_TYPE" = mysql ] || [ "$DB_TYPE" = pgsql ]; then
  if ! echo "$DB_NAME" | grep -E '^[A-Za-z0-9_-]{1,63}$' >/dev/null || ! echo "$DB_USER" | grep -E '^[A-Za-z0-9_-]{1,32}$' >/dev/null || [ -z "$DB_PASSWORD" ]; then
    echo "✖ DB_NAME, DB_USER o DB_PASSWORD faltan o tienen caracteres no admitidos: no se creó la base."
    exit 1
  fi
  RAM_MB="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
  DB_PASS_SQL="$(printf '%s' "$DB_PASSWORD" | sed "s/'/''/g")"
fi
if [ "$DB_TYPE" = mysql ]; then
  if ! command -v mysqld >/dev/null 2>&1 && ! command -v mariadbd >/dev/null 2>&1 && [ ! -x /usr/sbin/mysqld ] && [ ! -x /usr/sbin/mariadbd ]; then
    echo "› Instalando MySQL/MariaDB..."
    if [ "$RAM_MB" -lt 2000 ]; then
      # The stock configuration takes ~400 MB: too much for a small VPS.
      mkdir -p /etc/mysql/conf.d
      printf '# LilaPHP: small server.\n[mysqld]\nperformance_schema = OFF\ninnodb_buffer_pool_size = 64M\nmax_connections = 60\n' > /etc/mysql/conf.d/lilaphp-small.cnf
    fi
    apt_install default-mysql-server
  fi
  systemctl enable --now mysql >/dev/null 2>&1 || systemctl enable --now mariadb >/dev/null 2>&1 || true
  mysql_root() { mysql --protocol=socket -uroot -N "$@"; }
  if ! mysql_root -e 'SELECT 1' >/dev/null; then
    echo "✖ No se puede entrar a MySQL como root por el socket: creá la base $DB_NAME y el usuario $DB_USER a mano."
    exit 1
  fi
  mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4"
  if [ "$(mysql_root -e "SELECT COUNT(*) FROM mysql.user WHERE user = '$DB_USER'")" = 0 ]; then
    DB_PASS_SQL="$(printf '%s' "$DB_PASS_SQL" | sed 's/\\/\\\\/g')"
    # In GRANT, `_` is a wildcard: tienda_1 would also open tiendaX1.
    DB_PATTERN="$(printf '%s' "$DB_NAME" | sed 's/_/\\_/g')"
    for host in localhost 127.0.0.1; do
      printf "CREATE USER '%s'@'%s' IDENTIFIED BY '%s';\nGRANT ALL PRIVILEGES ON \`%s\`.* TO '%s'@'%s';\n" \
        "$DB_USER" "$host" "$DB_PASS_SQL" "$DB_PATTERN" "$DB_USER" "$host" | mysql_root
    done
  fi
  db_login() { MYSQL_PWD="$DB_PASSWORD" mysql -h 127.0.0.1 -u "$DB_USER" -e 'SELECT 1' "$DB_NAME" >/dev/null 2>&1; }
elif [ "$DB_TYPE" = pgsql ]; then
  if [ -z "$(ls -d /usr/lib/postgresql/*/bin/postgres 2>/dev/null)" ]; then
    echo "› Instalando PostgreSQL..."
    apt_install postgresql
  fi
  systemctl enable --now postgresql >/dev/null 2>&1 || true
  pg_root() { (cd /tmp && runuser -u postgres -- psql -v ON_ERROR_STOP=1 -qtA "$@"); }
  for i in 1 2 3 4 5 6 7 8 9 10; do
    if pg_root -c 'SELECT 1' >/dev/null 2>&1; then break; fi
    sleep 1
  done
  if [ -z "$(pg_root -c "SELECT 1 FROM pg_roles WHERE rolname = '$DB_USER'")" ]; then
    printf "CREATE ROLE \"%s\" LOGIN PASSWORD '%s';\n" "$DB_USER" "$DB_PASS_SQL" | pg_root
  fi
  if [ -z "$(pg_root -c "SELECT 1 FROM pg_database WHERE datname = '$DB_NAME'")" ]; then
    printf 'CREATE DATABASE "%s" OWNER "%s";\n' "$DB_NAME" "$DB_USER" | pg_root
  fi
  db_login() { PGPASSWORD="$DB_PASSWORD" psql -h 127.0.0.1 -U "$DB_USER" -d "$DB_NAME" -c 'SELECT 1' >/dev/null 2>&1; }
fi
if [ "$DB_TYPE" = mysql ] || [ "$DB_TYPE" = pgsql ]; then
  if ! db_login; then
    echo "✖ El usuario $DB_USER ya existía con otra contraseña o sin permiso sobre $DB_NAME: no se cambió."
    echo "   Poné en DB_PASSWORD la que ya tenía, o elegí otro DB_USER."
    exit 1
  fi
  echo "✔ Base $DB_NAME ($DB_TYPE) lista para el usuario $DB_USER"
fi

BASH;

    /** Redis on this server, only reachable from it (the Debian/Ubuntu package listens on 127.0.0.1). */
    public const REDIS = <<<'BASH'
if ! ss -tln 2>/dev/null | grep -E ':6379 ' >/dev/null; then
  echo "› Instalando Redis..."
  apt_install redis-server
  systemctl enable --now redis-server
fi
echo "✔ Redis en 127.0.0.1:6379"

BASH;

    /** Sample of the server for `deploy:stats`: one line per run. CPU is the average since the previous run, so it needs no waiting. */
    public const STATS = <<<'BASH'
#!/bin/sh
# LilaPHP deploy:stats. Appends one line with CPU, RAM and disk; keeps 30 days.
export LC_ALL=C
DIR=/var/log/lilaphp-stats
LOG="$DIR/$(date +%Y-%m-%d).log"
[ -e "$LOG" ] || find "$DIR" -name '*.log' -mtime +30 -delete
DISK=$(df -Pm /var | awk 'NR == 2 { print $3 "\t" $2 }')
ps -eo pid=,ppid=,cputimes=,comm= | awk -v now="$(date +%s)" -v disk="$DISK" -v prev="$DIR/prev" '
  BEGIN {
    while ((getline line < prev) > 0) { split(line, p, "\t"); old[p[1]] = p[2]; known = 1 }
    close(prev)
    getline line < "/proc/stat"; split(line, c, " ")
    for (i = 2; i <= 9; i++) total += c[i]
    idle = c[5] + c[6]
    while ((getline line < "/proc/meminfo") > 0) { split(line, m, " "); mem[m[1]] = m[2] }
    while ((getline line < "/proc/vmstat") > 0) { split(line, m, " "); if (m[1] == "oom_kill") oom = m[2] }
    if (total < old["total"]) { split("", old); known = 1 } # the server restarted
  }
  {
    name = $4; gsub(/[^A-Za-z0-9._-]/, "", name)
    if (name ~ /^php-fpm/ && $2 != 1) php++
    key = $1 ":" name; time[key] = $3
    if ($3 > old[key]) cpu[name] += $3 - old[key]
    # Private memory: PHP workers share OPcache, and adding it up once per worker would always blame them.
    file = "/proc/" $1 "/statm"
    if ((getline line < file) > 0) { split(line, s, " "); ram[name] += s[2] - s[3] }
    close(file)
  }
  END {
    for (n in cpu) if (cpu[n] > maxcpu) { maxcpu = cpu[n]; topcpu = n }
    for (n in ram) if (ram[n] > maxram) { maxram = ram[n]; topram = n }
    span = total - old["total"]
    used = span > 0 ? 100 * (span - idle + old["idle"]) / span : 0
    if (used < 0) used = 0
    printf "%s\t%.1f\t%d\t%d\t%d\t%s\t%d\t%d\t%s\t%s\n", now, used, (mem["MemTotal:"] - mem["MemAvailable:"]) / 1024, mem["MemTotal:"] / 1024, \
      (mem["SwapTotal:"] - mem["SwapFree:"]) / 1024, disk, php, known ? oom - old["oom"] : 0, topcpu ? topcpu : "-", topram ? topram : "-"
    printf "total\t%.0f\nidle\t%.0f\noom\t%.0f\n", total, idle, oom > prev
    for (k in time) if (time[k] > 0) printf "%s\t%d\n", k, time[k] > prev
  }' >> "$LOG"

BASH;

    /** systemd service of STATS. Not one of UNITS: it belongs to the server, not to an app. */
    public const STATS_SERVICE = <<<'UNIT'
[Unit]
Description=Server usage log (LilaPHP deploy:stats)

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/lilaphp-stats
LogsDirectory=lilaphp-stats
Nice=19
IOSchedulingClass=idle
TimeoutStartSec=30
ProtectSystem=strict
NoNewPrivileges=true
LogLevelMax=notice

UNIT;

    /** systemd timer of STATS_SERVICE. */
    public const STATS_TIMER = <<<'UNIT'
[Unit]
Description=Server usage log every minute (LilaPHP deploy:stats)

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=5s

[Install]
WantedBy=timers.target

UNIT;

    /**
     * `healthy`: /_lila/ping answers and HEALTH_PATH is not a 5xx. Needs DOMAIN, PORT, NGINX, HEALTH_PATH.
     */
    public const HEALTH = <<<'BASH'
app_curl() {
  local path="$1"
  shift
  if [ "$RUNTIME" = "frankenphp" ]; then
    curl -sS --noproxy '*' -m 15 "$@" -H "Host: $DOMAIN" "http://127.0.0.1:$PORT$path" 2>/dev/null
  # Only over HTTPS if THIS site has it: otherwise another app of the server answers on :443 and a broken
  # release would look healthy.
  elif grep -Eqs '^[^#]*listen[^;]*443' "/etc/nginx/sites-enabled/$DOMAIN.conf" "/etc/nginx/conf.d/$DOMAIN.conf"; then
    curl -sSk --noproxy '*' -m 15 "$@" --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN$path" 2>/dev/null
  else
    curl -sS --noproxy '*' -m 15 "$@" -H "Host: $DOMAIN" "http://127.0.0.1$path" 2>/dev/null
  fi
}
healthy() {
  local i code
  if [ "$RUNTIME" = "php-fpm" ] && [ "$NGINX" != 1 ]; then
    echo "⚠  Sin Nginx no se puede probar la app por HTTP: solo se verifica el socket de PHP-FPM."
    [ -S "/run/php/$SERVICE.sock" ]
    return
  fi
  for i in 1 2 3 4 5 6 7 8 9 10; do
    if app_curl /_lila/ping | grep '"ok"' >/dev/null; then
      if [ -z "$HEALTH_PATH" ]; then return 0; fi
      code="$(app_curl "$HEALTH_PATH" -o /dev/null -w '%{http_code}' | tail -c 3)"
      case "$code" in
        5*|000|"") echo "✖ $HEALTH_PATH respondió ${code:-sin respuesta}"; return 1 ;;
        *) return 0 ;;
      esac
    fi
    sleep 0.5
  done
  echo "✖ /_lila/ping no responde"
  return 1
}

BASH;
}

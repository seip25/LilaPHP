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
     * Half of the RAM for this app's pool (ondemand: children only exist while there is traffic).
     *
     * @param int $ramMb Memory of the server.
     * @return int
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function maxChildren(int $ramMb): int
    {
        return $ramMb <= 0 ? 10 : max(4, min(50, intdiv($ramMb, 2 * self::CHILD_MB)));
    }

    /**
     * @param array{service: string, user: string, data_dir: string, max_children?: int, upload_mb?: int} $c
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#archivos-generados
     */
    public static function fpmPool(array $c): string
    {
        $children = (int) ($c['max_children'] ?? 10);
        $upload = max(1, (int) ($c['upload_mb'] ?? 25));
        $post = $upload + 2;
        return <<<INI
; LilaPHP app "{$c['service']}": its own pool, user and socket.
[{$c['service']}]
user = {$c['user']}
group = {$c['user']}

listen = /run/php/{$c['service']}.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

; ondemand: ~0 MB while idle. Raise max_children if the FPM log says it was reached.
pm = ondemand
pm.max_children = {$children}
pm.process_idle_timeout = 10s
pm.max_requests = 500

; Kill stuck requests, log the slow ones with their stack trace.
request_terminate_timeout = 300s
request_slowlog_timeout = 5s
slowlog = /var/log/{$c['service']}-slow.log
catch_workers_output = yes

env[DATA_DIR] = {$c['data_dir']}
clear_env = no

; Keep in sync with client_max_body_size in the Nginx site.
php_admin_value[upload_max_filesize] = {$upload}M
php_admin_value[post_max_size] = {$post}M
php_admin_flag[expose_php] = off
php_admin_flag[opcache.enable] = on
; OPcache memory is shared by every pool: check file permissions before serving a cached script.
php_admin_flag[opcache.validate_permission] = on

INI;
    }

    /**
     * HTTP site. Certbot adds the HTTPS server block and the redirect to the installed copy.
     *
     * @param array{domain: string, with_www: bool, public: string, runtime: string, service: string, port: int, upload_mb?: int} $c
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
        fastcgi_buffering off;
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
        proxy_buffering off;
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
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$@"
}

BASH;

    public const USER = <<<'BASH'
if ! id "$APP_USER" >/dev/null 2>&1; then
  useradd --system --user-group --no-create-home --home-dir "$DATA_DIR" --shell /usr/sbin/nologin "$APP_USER"
  echo "✔ Usuario Linux $APP_USER (solo para esta app)"
fi

BASH;

    /**
     * Installs PHP-FPM + extensions and this app's pool. Sets PHP_VER (when `auto`) and PHP_CLI.
     */
    public const FPM = <<<'BASH'
php_candidate() {
  apt-cache policy "php$1-fpm" 2>/dev/null | grep -Eq 'Candidate: [0-9]'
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

MODS="$("php$PHP_VER" -m 2>/dev/null || true)"
MISSING=""
need_ext() {
  if ! echo "$MODS" | grep -qi "^$1\$"; then MISSING="$MISSING php$PHP_VER-$2"; fi
}
need_ext mbstring mbstring
need_ext xml xml
need_ext curl curl
need_ext zip zip
case "$DB_TYPE" in
  mysql) need_ext pdo_mysql mysql ;;
  pgsql) need_ext pdo_pgsql pgsql ;;
  *) need_ext pdo_sqlite sqlite3 ;;
esac
if [ -n "$MISSING" ]; then
  echo "› Instalando extensiones PHP:$MISSING"
  # shellcheck disable=SC2086
  apt_install $MISSING
fi
if ! echo "$MODS" | grep -qi '^apcu$'; then
  apt_install "php$PHP_VER-apcu" >/dev/null 2>&1 || true
fi
PHP_CLI="/usr/bin/php$PHP_VER"
FPM_UNIT="php$PHP_VER-fpm"
POOL_DIR="/etc/php/$PHP_VER/fpm/pool.d"

# With the stock timeout (0) every reload cuts the requests in progress of ALL the apps of this PHP-FPM.
GRACEFUL="$POOL_DIR/00-lilaphp-graceful.conf"
if [ ! -f "$GRACEFUL" ] && "php-fpm$PHP_VER" -tt 2>&1 | grep -q 'process_control_timeout = 0s'; then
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
  if [ -L /etc/nginx/sites-enabled/default ] && ! dpkg -V nginx-common 2>/dev/null | grep -q sites-available/default \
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
  if echo "$P80" | grep -q apache2; then
    echo "⚠  apache2 ocupa el puerto 80: se detiene y deshabilita para Nginx."
    systemctl disable --now apache2 2>/dev/null || true
  elif echo "$P80" | grep -q frankenphp && systemctl is-active --quiet frankenphp \
    && ! dpkg -V frankenphp 2>/dev/null | grep -q "/etc/frankenphp/Caddyfile" \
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
rm -f "$SITE"
nginx_up
echo "✔ Nginx configurado para $DOMAIN"

BASH;

    /**
     * Worker and backup units, when they were generated. `@PHP@` is only known on the server.
     */
    public const UNITS = <<<'BASH'
for unit in "$SERVICE-worker.service" "$SERVICE-backup.service" "$SERVICE-backup.timer"; do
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
if [ -f "$STAGING/$SERVICE-backup.timer" ]; then
  systemctl enable --now "$SERVICE-backup.timer"
  echo "✔ Backup diario: $SERVICE-backup.timer"
fi

BASH;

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
    if app_curl /_lila/ping | grep -q '"ok"'; then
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

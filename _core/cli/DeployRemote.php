<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Remote VPS deployment over SSH from Windows, macOS or Linux.
 *
 *   lila deploy:init       generates deploy/config.json, nginx.conf, Caddyfile/FPM pool, setup.sh
 *   lila deploy:push       builds release tarball, uploads via scp, runs migrate/optimize, switches current symlink
 *   lila deploy:rollback   reverts current symlink to previous release and restarts service
 */
class DeployRemote extends Command
{
    private const EXCLUDE_DIRS = [
        '.git',
        '.github',
        'node_modules',
        'deploy',
        'build',
        'dist',
        'desktop',
        '.idea',
        '.vscode',
    ];

    private const EXCLUDE_FILES = [
        '.env',
        '.env.bak',
        '.DS_Store',
        'Thumbs.db',
    ];

    public function run(array $args): int
    {
        $raw = strtolower((string) ($_SERVER['argv'][1] ?? 'deploy:init'));
        return match ($raw) {
            'deploy:push', 'deploy' => $this->push($args),
            'deploy:rollback' => $this->rollback($args),
            default => $this->init($args),
        };
    }

    // ------------------------------------------------------------------
    // deploy:init
    // ------------------------------------------------------------------

    private function init(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $project = Config::$DIR_PROJECT;
        $deployDir = $project . '/deploy';

        $this->banner($this->t('Asistente de deploy remoto (VPS)', 'Remote VPS deploy wizard'));

        if (is_file($deployDir . '/config.json') && !$force && !$this->confirm(
            $this->t('deploy/config.json ya existe. ¿Sobrescribir configuración?', 'deploy/config.json already exists. Overwrite config?'),
            false
        )) {
            $this->info($this->t('Sin cambios.', 'No changes.'));
            return 0;
        }

        $slug = $this->slug(Config::$APP_NAME !== 'LilaPHP' ? Config::$APP_NAME : basename($project));

        $domain = $this->askDomain($args);
        if ($domain === null) {
            return 1;
        }
        $isApex = substr_count($domain, '.') === 1;
        $withWww = $isApex && $this->confirm($this->t("¿Servir también www.{$domain}?", "Also serve www.{$domain}?"), true);

        $sshDefault = (string) ($this->option($args, 'ssh') ?: 'root@your-vps-ip');
        $ssh = trim($this->ask($this->t('Destino SSH (usuario@host)', 'SSH target (user@host)'), $sshDefault));
        $sshPort = max(1, (int) $this->ask($this->t('Puerto SSH', 'SSH port'), (string) ($this->option($args, 'ssh-port') ?: '22')));

        $remoteDir = rtrim($this->ask($this->t('Carpeta en el VPS', 'Remote directory on VPS'), (string) ($this->option($args, 'path') ?: "/opt/{$slug}")), '/');
        $linuxUser = $this->ask($this->t('Usuario Linux de la app', 'Linux user for the app'), (string) ($this->option($args, 'user') ?: 'www-data'));
        $service = $this->slug($this->ask($this->t('Nombre del servicio', 'Service name'), $slug));

        $runtimeOpt = $this->option($args, 'runtime');
        $runtime = is_string($runtimeOpt) && in_array($runtimeOpt, ['frankenphp', 'php-fpm'], true)
            ? $runtimeOpt
            : $this->choice($this->t('Runtime PHP en el VPS', 'PHP runtime on the VPS'), [
                'frankenphp' => $this->t('FrankenPHP (servicio systemd dedicado en 127.0.0.1:puerto)', 'FrankenPHP (dedicated systemd service on 127.0.0.1:port)'),
                'php-fpm' => $this->t('PHP-FPM (pool pm=ondemand, ~0 MB en reposo)', 'PHP-FPM (pm=ondemand pool, ~0 MB idle RAM)'),
            ], 'frankenphp');

        $port = 8000;
        $threads = 2;
        $workerMode = false;
        $phpVersion = '8.4';

        if ($runtime === 'frankenphp') {
            $port = max(1024, (int) $this->ask($this->t('Puerto interno (127.0.0.1)', 'Internal port (127.0.0.1)'), (string) ($this->option($args, 'port') ?: (Config::$PORT ?: 8000))));
            $threads = max(1, (int) $this->ask($this->t('Hilos FrankenPHP', 'FrankenPHP threads'), '2'));
            $workerMode = $this->confirm($this->t('¿Activar worker mode de FrankenPHP?', 'Enable FrankenPHP worker mode?'), false);
        } else {
            $phpVersion = trim($this->ask($this->t('Versión de PHP-FPM en el VPS', 'PHP-FPM version on VPS'), (string) ($this->option($args, 'php-version') ?: '8.4')));
        }

        $nginx = $this->confirm($this->t('¿Configurar sitio Nginx?', 'Configure Nginx site?'), true);
        $certbot = $nginx && $this->confirm($this->t('¿Pedir/verificar HTTPS con Certbot?', 'Request/check HTTPS with Certbot?'), true);
        $email = $certbot
            ? $this->ask($this->t('Email para Let\'s Encrypt', 'Email for Let\'s Encrypt'), (string) ($this->option($args, 'email') ?: "admin@{$domain}"))
            : '';
        $keepReleases = max(2, (int) $this->ask($this->t('Releases a conservar en el VPS', 'Releases to keep on VPS'), '5'));

        $config = [
            'app_name' => Config::$APP_NAME,
            'service' => $service,
            'domain' => $domain,
            'with_www' => $withWww,
            'ssh' => $ssh,
            'ssh_port' => $sshPort,
            'remote_dir' => $remoteDir,
            'user' => $linuxUser,
            'runtime' => $runtime,
            'port' => $port,
            'threads' => $threads,
            'worker_mode' => $workerMode,
            'php_version' => $phpVersion,
            'nginx' => $nginx,
            'certbot' => $certbot,
            'email' => $email,
            'keep_releases' => $keepReleases,
        ];

        @mkdir($deployDir, 0775, true);

        file_put_contents($deployDir . '/config.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->success('deploy/config.json');

        if (!is_file($deployDir . '/.env.production') || $force) {
            file_put_contents($deployDir . '/.env.production', $this->envProduction($config));
            $this->success('deploy/.env.production');
        } else {
            $this->warning('deploy/.env.production ' . $this->t('ya existe (se mantiene).', 'already exists (kept).'));
        }

        file_put_contents($deployDir . '/nginx.conf', $this->nginxConf($config));
        $this->success('deploy/nginx.conf');

        if ($runtime === 'frankenphp') {
            file_put_contents($deployDir . '/Caddyfile', $this->caddyfile($config));
            $this->success('deploy/Caddyfile');
            file_put_contents($deployDir . "/{$service}.service", $this->serviceUnit($config));
            $this->success("deploy/{$service}.service");
        } else {
            file_put_contents($deployDir . "/{$service}-fpm.conf", $this->fpmPool($config));
            $this->success("deploy/{$service}-fpm.conf");
        }

        file_put_contents($deployDir . '/setup.sh', $this->setupScript($config));
        @chmod($deployDir . '/setup.sh', 0755);
        $this->success('deploy/setup.sh');

        $this->line();
        $this->info($this->t('Primer deploy (configura VPS + sube la app):', 'First deploy (provisions VPS + pushes app):'));
        $this->line('  php cli.php deploy:push --setup');
        $this->info($this->t('Deploys siguientes:', 'Subsequent deploys:'));
        $this->line('  php cli.php deploy:push');

        return 0;
    }

    // ------------------------------------------------------------------
    // deploy:push
    // ------------------------------------------------------------------

    private function push(array $args): int
    {
        $dryRun = $this->hasFlag($args, 'dry-run');
        $withSetup = $this->hasFlag($args, 'setup');
        $noBuild = $this->hasFlag($args, 'no-build');
        $project = Config::$DIR_PROJECT;

        $config = $this->loadConfig();
        if ($config === null) {
            return 1;
        }

        $this->banner($this->t('Deploy remoto → ', 'Remote deploy → ') . $config['domain']);

        if (!$noBuild && is_file($project . '/package.json')) {
            if ($dryRun) {
                $this->info('[dry-run] npm run build');
            } elseif ($this->which('npm') !== null) {
                $this->info($this->t('Compilando frontend (npm run build)...', 'Building frontend (npm run build)...'));
                if ($this->execShell('cd ' . escapeshellarg($project) . ' && npm run build') !== 0) {
                    $this->error('npm run build falló.');
                    return 1;
                }
            }
        }

        $ts = date('YmdHis');
        $tarPath = $project . "/deploy/release-{$ts}.tar.gz";
        $this->info($this->t('Empaquetando release...', 'Packaging release...'));
        $fileCount = $this->createReleaseTarball($project, $tarPath);
        if ($fileCount < 0) {
            $this->error($this->t('No se pudo crear el paquete de release.', 'Could not build release tarball.'));
            return 1;
        }
        $sizeKb = round((@filesize($tarPath) ?: 0) / 1024, 1);
        $this->success("release-{$ts}.tar.gz ({$fileCount} " . $this->t('archivos', 'files') . ", {$sizeKb} KB)");

        $remoteDir = $config['remote_dir'];
        $ssh = $config['ssh'];
        $sshPort = (int) $config['ssh_port'];

        if ($dryRun) {
            $this->line();
            if ($withSetup) {
                $this->info("[dry-run] scp deploy/* → {$ssh}:{$remoteDir}/shared/deploy-staging/ && ssh bash setup.sh");
            }
            $this->info("[dry-run] scp release-{$ts}.tar.gz → {$ssh}:{$remoteDir}/releases/{$ts}.tar.gz");
            $this->info("[dry-run] ssh {$ssh} (port {$sshPort}): extract → link .env & storage → migrate → optimize → switch current → restart {$config['service']} → ping");
            @unlink($tarPath);
            return 0;
        }

        try {
            if ($withSetup) {
                $staging = "{$remoteDir}/shared/deploy-staging";
                $this->info($this->t('Preparando VPS (--setup)...', 'Provisioning VPS (--setup)...'));
                if ($this->runSshScript($ssh, $sshPort, "mkdir -p " . escapeshellarg($staging)) !== 0) {
                    $this->error($this->t('Falló la conexión SSH al VPS.', 'SSH connection to VPS failed.'));
                    return 1;
                }

                $uploadFiles = ['setup.sh', 'nginx.conf'];
                if (is_file($project . '/deploy/.env.production')) {
                    $uploadFiles[] = '.env.production';
                }
                if ($config['runtime'] === 'frankenphp') {
                    $uploadFiles[] = 'Caddyfile';
                    $uploadFiles[] = $config['service'] . '.service';
                } else {
                    $uploadFiles[] = $config['service'] . '-fpm.conf';
                }

                foreach ($uploadFiles as $f) {
                    if ($this->scpUpload($project . '/deploy/' . $f, "{$staging}/{$f}", $ssh, $sshPort) !== 0) {
                        $this->error("scp {$f} falló.");
                        return 1;
                    }
                }

                if ($this->runSshScript($ssh, $sshPort, "bash " . escapeshellarg("{$staging}/setup.sh")) !== 0) {
                    $this->error($this->t('setup.sh falló en el VPS.', 'setup.sh failed on VPS.'));
                    return 1;
                }
            }

            $this->info($this->t('Subiendo release por SCP...', 'Uploading release via SCP...'));
            $remoteTar = "{$remoteDir}/releases/{$ts}.tar.gz";
            if ($this->runSshScript($ssh, $sshPort, 'mkdir -p ' . escapeshellarg("{$remoteDir}/releases")) !== 0) {
                $this->error($this->t('No se pudo crear releases/ en el VPS.', 'Could not create releases/ on VPS.'));
                return 1;
            }
            if ($this->scpUpload($tarPath, $remoteTar, $ssh, $sshPort) !== 0) {
                $this->error($this->t('Falló la subida SCP.', 'SCP upload failed.'));
                return 1;
            }

            $this->info($this->t('Activando release en el VPS...', 'Activating release on VPS...'));
            $activateScript = $this->activationScript($config, $ts);
            if ($this->runSshScript($ssh, $sshPort, $activateScript) !== 0) {
                $this->error($this->t('Falló la activación en el VPS.', 'Remote activation failed.'));
                return 1;
            }

            $this->success('🚀 ' . $this->t('Deploy completado: ', 'Deploy complete: ') . ($config['certbot'] ? 'https://' : 'http://') . $config['domain']);
            return 0;
        } finally {
            @unlink($tarPath);
        }
    }

    // ------------------------------------------------------------------
    // deploy:rollback
    // ------------------------------------------------------------------

    private function rollback(array $args): int
    {
        $dryRun = $this->hasFlag($args, 'dry-run');
        $config = $this->loadConfig();
        if ($config === null) {
            return 1;
        }

        $this->banner($this->t('Rollback remoto → ', 'Remote rollback → ') . $config['domain']);
        $script = $this->rollbackScript($config);

        if ($dryRun) {
            $this->info("[dry-run] ssh {$config['ssh']} (port {$config['ssh_port']}):");
            $this->line($script);
            return 0;
        }

        if ($this->runSshScript($config['ssh'], (int) $config['ssh_port'], $script) !== 0) {
            $this->error($this->t('Rollback falló en el VPS.', 'Rollback failed on VPS.'));
            return 1;
        }
        $this->success($this->t('Rollback completado.', 'Rollback complete.'));
        return 0;
    }

    // ------------------------------------------------------------------
    // Generators
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     */
    private function envProduction(array $c): string
    {
        $scheme = $c['certbot'] ? 'https://' : 'http://';
        $key = KeyGen::newKey();
        $appName = (string) $c['app_name'];
        $quotedName = preg_match('/[\s#"\']/', $appName) ? '"' . str_replace('"', '\"', $appName) . '"' : $appName;

        return <<<ENV
APP_NAME={$quotedName}
APP_ENV=production
APP_DEBUG=false
APP_URL={$scheme}{$c['domain']}
APP_LANG=es
APP_TIMEZONE=America/Montevideo
HOST=127.0.0.1
PORT={$c['port']}
SERVICE_NAME={$c['service']}
APP_KEY={$key}
DB_TYPE=sqlite
DB_FILE=storage/database/app.sqlite
CACHE_DRIVER=file
QUEUE_DRIVER=database
LOG_ENABLED=true
ENV . "\n";
    }

    /**
     * @param array<string, mixed> $c
     */
    private function nginxConf(array $c): string
    {
        $names = $c['domain'] . ($c['with_www'] ? " www.{$c['domain']}" : '');
        $root = "{$c['remote_dir']}/current/public";

        if ($c['runtime'] === 'php-fpm') {
            $sock = "/run/php/{$c['service']}.sock";
            return <<<NGINX
# {$c['domain']} → LilaPHP (PHP-FPM pm=ondemand)
server {
    listen 80;
    listen [::]:80;
    server_name {$names};

    root {$root};
    index index.php;
    client_max_body_size 25m;
    server_tokens off;

    gzip on;
    gzip_comp_level 5;
    gzip_min_length 512;
    gzip_vary on;
    gzip_types text/plain text/css application/javascript application/json image/svg+xml application/xml;

    location ^~ /.well-known/ {
        try_files \$uri =404;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location ~* \.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|txt|xml|webmanifest|pdf)$ {
        try_files \$uri /index.php?\$query_string;
        expires 30d;
        add_header Cache-Control "public";
        access_log off;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_buffering off;
        fastcgi_read_timeout 60s;
        fastcgi_pass unix:{$sock};
    }

    location ~ \.php$ {
        return 404;
    }
}

NGINX;
        }

        return <<<NGINX
# {$c['domain']} → LilaPHP (FrankenPHP on 127.0.0.1:{$c['port']})
server {
    listen 80;
    listen [::]:80;
    server_name {$names};

    root {$root};
    client_max_body_size 25m;
    server_tokens off;

    gzip on;
    gzip_comp_level 5;
    gzip_min_length 512;
    gzip_vary on;
    gzip_types text/plain text/css application/javascript application/json image/svg+xml application/xml;

    location ^~ /.well-known/ {
        try_files \$uri =404;
    }

    location ~* \.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|txt|xml|webmanifest|pdf)$ {
        try_files \$uri @app;
        expires 30d;
        add_header Cache-Control "public";
        access_log off;
    }

    location ~ (\.php$|/\.) {
        try_files /nonexistent @app;
    }

    location / {
        try_files \$uri @app;
    }

    location @app {
        proxy_pass http://127.0.0.1:{$c['port']};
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
}

NGINX;
    }

    /**
     * @param array<string, mixed> $c
     */
    private function caddyfile(array $c): string
    {
        $worker = $c['worker_mode']
            ? "\n\t\tworker {\n\t\t\tfile {$c['remote_dir']}/current/worker.php\n\t\t\tnum {$c['threads']}\n\t\t}"
            : '';
        return <<<CADDY
{
	admin off
	auto_https off
	persist_config off
	frankenphp {
		num_threads {$c['threads']}{$worker}
	}
}

:{$c['port']} {
	bind 127.0.0.1
	root * {$c['remote_dir']}/current/public
	php_server
}

CADDY;
    }

    /**
     * @param array<string, mixed> $c
     */
    private function serviceUnit(array $c): string
    {
        return <<<UNIT
[Unit]
Description={$c['service']} (LilaPHP)
After=network.target

[Service]
Type=simple
User={$c['user']}
Group={$c['user']}
WorkingDirectory={$c['remote_dir']}/current
Environment=DATA_DIR={$c['remote_dir']}/shared/storage
Environment=XDG_DATA_HOME={$c['remote_dir']}/shared/storage/caddy
Environment=XDG_CONFIG_HOME={$c['remote_dir']}/shared/storage/caddy
ExecStart=/usr/local/bin/frankenphp run --config {$c['remote_dir']}/shared/Caddyfile --adapter caddyfile
Restart=always
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target

UNIT;
    }

    /**
     * @param array<string, mixed> $c
     */
    private function fpmPool(array $c): string
    {
        return <<<INI
[{$c['service']}]
user = {$c['user']}
group = {$c['user']}

listen = /run/php/{$c['service']}.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 10s
pm.max_requests = 500

chdir = {$c['remote_dir']}/current
env[DATA_DIR] = {$c['remote_dir']}/shared/storage
clear_env = no

INI;
    }

    /**
     * @param array<string, mixed> $c
     */
    private function setupScript(array $c): string
    {
        $remoteDir = $c['remote_dir'];
        $staging = "{$remoteDir}/shared/deploy-staging";
        $domain = $c['domain'];
        $service = $c['service'];
        $user = $c['user'];
        $runtime = $c['runtime'];
        $port = (int) $c['port'];
        $phpVer = $c['php_version'];
        $installNginx = $c['nginx'] ? '1' : '0';
        $runCertbot = $c['certbot'] ? '1' : '0';
        $certbotDomains = '-d ' . escapeshellarg($domain) . ($c['with_www'] ? ' -d ' . escapeshellarg("www.{$domain}") : '');
        $email = escapeshellarg((string) $c['email']);

        $runtimeSetup = $runtime === 'frankenphp'
            ? <<<BASH
if ! command -v frankenphp >/dev/null 2>&1 && [ ! -x /usr/local/bin/frankenphp ]; then
  echo "› Instalando FrankenPHP..."
  curl -fsSL https://frankenphp.dev/install.sh | sh
  \$SUDO install -m 0755 ./frankenphp /usr/local/bin/frankenphp || true
fi
if ss -tlnp 2>/dev/null | grep -q ":{$port} "; then
  echo "⚠  El puerto {$port} ya está en uso en el servidor (verificá que corresponda a {$service})."
fi
\$SUDO cp "{$staging}/Caddyfile" "{$remoteDir}/shared/Caddyfile"
\$SUDO install -m 0644 "{$staging}/{$service}.service" "/etc/systemd/system/{$service}.service"
\$SUDO systemctl daemon-reload
\$SUDO systemctl enable "{$service}.service"
BASH
            : <<<BASH
if ! command -v "php-fpm{$phpVer}" >/dev/null 2>&1; then
  echo "› Instalando PHP {$phpVer}-FPM y extensiones..."
  \$SUDO apt-get update -qq
  \$SUDO DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "php{$phpVer}-fpm" "php{$phpVer}-cli" "php{$phpVer}-sqlite3" "php{$phpVer}-mbstring" "php{$phpVer}-xml" "php{$phpVer}-curl" "php{$phpVer}-zip"
fi
\$SUDO install -m 0644 "{$staging}/{$service}-fpm.conf" "/etc/php/{$phpVer}/fpm/pool.d/{$service}.conf"
\$SUDO "php-fpm{$phpVer}" -t
\$SUDO systemctl enable "php{$phpVer}-fpm"
\$SUDO systemctl restart "php{$phpVer}-fpm"
BASH;

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

SUDO=""
if [ "\$(id -u)" -ne 0 ]; then
  SUDO="sudo"
fi

echo "› Creando estructura en {$remoteDir}..."
\$SUDO mkdir -p "{$remoteDir}/releases" "{$remoteDir}/shared/storage/cache" "{$remoteDir}/shared/storage/database" "{$remoteDir}/shared/storage/logs" "{$remoteDir}/shared/storage/sessions" "{$remoteDir}/shared/storage/uploads" "{$remoteDir}/shared/storage/caddy"

if id "{$user}" >/dev/null 2>&1; then
  :
else
  \$SUDO useradd --system --create-home --shell /usr/sbin/nologin "{$user}"
fi

if [ ! -f "{$remoteDir}/shared/.env" ] && [ -f "{$staging}/.env.production" ]; then
  \$SUDO install -m 0600 "{$staging}/.env.production" "{$remoteDir}/shared/.env"
  echo "✔ .env inicial copiado a {$remoteDir}/shared/.env"
else
  echo "› {$remoteDir}/shared/.env ya existe (se conserva)."
fi

\$SUDO chown -R "{$user}:{$user}" "{$remoteDir}"

{$runtimeSetup}

if [ "{$installNginx}" = "1" ]; then
  if ! command -v nginx >/dev/null 2>&1; then
    \$SUDO apt-get update -qq
    \$SUDO DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nginx
  fi

  if [ -d /etc/nginx/sites-available ]; then
    TARGET="/etc/nginx/sites-available/{$domain}.conf"
    ENABLED="/etc/nginx/sites-enabled/{$domain}.conf"
  else
    TARGET="/etc/nginx/conf.d/{$domain}.conf"
    ENABLED=""
  fi

  BACKUP=""
  if [ -f "\$TARGET" ]; then
    BACKUP="\${TARGET}.bak.\$(date +%Y%m%d%H%M%S)"
    \$SUDO cp "\$TARGET" "\$BACKUP"
    echo "› Nginx existente respaldado en \$BACKUP"
  fi

  \$SUDO install -m 0644 "{$staging}/nginx.conf" "\$TARGET"
  if [ -n "\$ENABLED" ]; then
    \$SUDO ln -sf "\$TARGET" "\$ENABLED"
  fi

  if ! \$SUDO nginx -t; then
    echo "✖ nginx -t falló, restaurando configuración anterior..."
    if [ -n "\$BACKUP" ] && [ -f "\$BACKUP" ]; then
      \$SUDO mv "\$BACKUP" "\$TARGET"
    fi
    exit 1
  fi
  \$SUDO systemctl reload nginx
  echo "✔ Nginx configurado para {$domain}"
fi

if [ "{$runCertbot}" = "1" ]; then
  if [ -f "/etc/letsencrypt/live/{$domain}/fullchain.pem" ]; then
    echo "› Certificado HTTPS ya existe para {$domain} (se conserva)."
  else
    if ! command -v certbot >/dev/null 2>&1; then
      \$SUDO apt-get update -qq
      \$SUDO DEBIAN_FRONTEND=noninteractive apt-get install -y -qq certbot python3-certbot-nginx
    fi
    \$SUDO certbot --nginx --non-interactive --agree-tos --redirect -m {$email} {$certbotDomains}
  fi
fi

echo "✔ VPS listo para recibir releases."
BASH . "\n";
    }

    /**
     * @param array<string, mixed> $c
     */
    private function activationScript(array $c, string $ts): string
    {
        $remoteDir = $c['remote_dir'];
        $releaseDir = "{$remoteDir}/releases/{$ts}";
        $tarPath = "{$remoteDir}/releases/{$ts}.tar.gz";
        $service = $c['service'];
        $user = $c['user'];
        $keep = max(2, (int) $c['keep_releases']);
        $keepPlusOne = $keep + 1;
        $phpVer = $c['php_version'];

        $phpBin = $c['runtime'] === 'frankenphp'
            ? '/usr/local/bin/frankenphp php-cli'
            : "php{$phpVer}";

        $restartCmd = $c['runtime'] === 'frankenphp'
            ? "\$SUDO systemctl restart " . escapeshellarg("{$service}.service")
            : "\$SUDO systemctl reload " . escapeshellarg("php{$phpVer}-fpm");

        $pingCmd = $this->pingCommand($c);

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

SUDO=""
if [ "\$(id -u)" -ne 0 ]; then
  SUDO="sudo"
fi

mkdir -p "{$releaseDir}"
tar -xzf "{$tarPath}" -C "{$releaseDir}"
rm -f "{$tarPath}"

ln -sfn "{$remoteDir}/shared/.env" "{$releaseDir}/.env"
rm -rf "{$releaseDir}/storage"
ln -sfn "{$remoteDir}/shared/storage" "{$releaseDir}/storage"

cd "{$releaseDir}"
CLI_ENTRY="cli.php"
if [ ! -f "\$CLI_ENTRY" ] && [ -f "vendor/bin/lila" ]; then
  CLI_ENTRY="vendor/bin/lila"
fi
DATA_DIR="{$remoteDir}/shared/storage" {$phpBin} "\$CLI_ENTRY" migrate --yes --quiet
DATA_DIR="{$remoteDir}/shared/storage" {$phpBin} "\$CLI_ENTRY" optimize

\$SUDO chown -R "{$user}:{$user}" "{$releaseDir}"
ln -sfn "{$releaseDir}" "{$remoteDir}/current"

{$restartCmd}

ok=0
for i in 1 2 3 4 5 6 7 8; do
  if {$pingCmd} | grep -q '"ok"'; then
    ok=1
    break
  fi
  sleep 0.5
done

if [ "\$ok" -ne 1 ]; then
  echo "✖ Health check failed on /_lila/ping"
  exit 1
fi

cd "{$remoteDir}/releases"
ls -1dt */ 2>/dev/null | tail -n +{$keepPlusOne} | xargs -r rm -rf || true
echo "✔ Release {$ts} activo."
BASH . "\n";
    }

    /**
     * @param array<string, mixed> $c
     */
    private function rollbackScript(array $c): string
    {
        $remoteDir = $c['remote_dir'];
        $service = $c['service'];
        $phpVer = $c['php_version'];

        $restartCmd = $c['runtime'] === 'frankenphp'
            ? "\$SUDO systemctl restart " . escapeshellarg("{$service}.service")
            : "\$SUDO systemctl reload " . escapeshellarg("php{$phpVer}-fpm");

        $pingCmd = $this->pingCommand($c);

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

SUDO=""
if [ "\$(id -u)" -ne 0 ]; then
  SUDO="sudo"
fi

CURRENT=\$(readlink -f "{$remoteDir}/current" || true)
PREV=\$(ls -1dt "{$remoteDir}/releases/"*/ 2>/dev/null | sed 's:/$::' | grep -vx "\$CURRENT" | head -n 1 || true)

if [ -z "\$PREV" ] || [ ! -d "\$PREV" ]; then
  echo "✖ No hay una release anterior disponible para rollback."
  exit 1
fi

ln -sfn "\$PREV" "{$remoteDir}/current"
{$restartCmd}
{$pingCmd} | grep -q '"ok"'
echo "✔ Rollback a \$(basename "\$PREV") completado."
BASH . "\n";
    }

    // ------------------------------------------------------------------
    // Packaging & SSH helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     */
    private function pingCommand(array $c): string
    {
        if ($c['runtime'] === 'frankenphp') {
            return "curl -fsS http://127.0.0.1:{$c['port']}/_lila/ping";
        }
        return '(curl -fsSk --resolve ' . escapeshellarg("{$c['domain']}:443:127.0.0.1")
            . ' ' . escapeshellarg("https://{$c['domain']}/_lila/ping")
            . ' 2>/dev/null || curl -fsS -H ' . escapeshellarg("Host: {$c['domain']}")
            . ' http://127.0.0.1/_lila/ping)';
    }

    private function createReleaseTarball(string $project, string $gzPath): int
    {
        $tarPath = preg_replace('/\.gz$/', '', $gzPath) ?: ($gzPath . '.tar');
        @unlink($tarPath);
        @unlink($gzPath);

        $count = 0;
        try {
            $phar = new \PharData($tarPath);
            $rootLen = strlen(rtrim(str_replace('\\', '/', $project), '/')) + 1;

            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($project, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $file, string $key, \RecursiveDirectoryIterator $inner): bool {
                        $name = $file->getFilename();
                        if ($inner->hasChildren()) {
                            return !in_array($name, self::EXCLUDE_DIRS, true);
                        }
                        if (in_array($name, self::EXCLUDE_FILES, true)) {
                            return false;
                        }
                        $lower = strtolower($name);
                        foreach (['.sqlite', '.sqlite3', '.sqlite-wal', '.sqlite-shm', '.db', '.log'] as $ext) {
                            if (str_ends_with($lower, $ext)) {
                                return false;
                            }
                        }
                        return true;
                    }
                ),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($it as $item) {
                $full = str_replace('\\', '/', $item->getPathname());
                $rel = substr($full, $rootLen);
                if ($rel === false || $rel === '') {
                    continue;
                }
                if (str_starts_with($rel, 'storage/') && substr_count($rel, '/') >= 2 && $item->getFilename() !== '.gitkeep') {
                    continue;
                }
                if ($item->isDir()) {
                    $phar->addEmptyDir($rel);
                } elseif ($item->isFile()) {
                    $phar->addFile($full, $rel);
                    $count++;
                }
            }

            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tarPath);
            return $count;
        } catch (\Throwable $e) {
            @unlink($tarPath);
            @unlink($gzPath);
            $this->error($e->getMessage());
            return -1;
        }
    }

    private function scpUpload(string $local, string $remote, string $ssh, int $port): int
    {
        $cmd = 'scp -P ' . $port . ' ' . escapeshellarg($local) . ' ' . escapeshellarg("{$ssh}:{$remote}");
        return $this->execShell($cmd);
    }

    private function runSshScript(string $ssh, int $port, string $script): int
    {
        $cmd = 'ssh -p ' . $port . ' ' . escapeshellarg($ssh) . ' "bash -s"';
        $spec = [
            0 => ['pipe', 'r'],
            1 => STDOUT,
            2 => STDERR,
        ];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            return 1;
        }
        fwrite($pipes[0], str_replace("\r\n", "\n", $script));
        fclose($pipes[0]);
        return proc_close($proc);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadConfig(): ?array
    {
        $file = Config::$DIR_PROJECT . '/deploy/config.json';
        if (!is_file($file)) {
            $this->error($this->t('Falta deploy/config.json. Ejecutá primero: deploy:init', 'Missing deploy/config.json. Run `deploy:init` first.'));
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || empty($data['domain']) || empty($data['ssh']) || empty($data['remote_dir'])) {
            $this->error($this->t('deploy/config.json inválido.', 'Invalid deploy/config.json.'));
            return null;
        }
        return $data;
    }

    private function askDomain(array $args): ?string
    {
        $default = (string) ($this->option($args, 'domain') ?: '');
        if ($default === '') {
            $host = (string) parse_url(Config::$APP_URL, PHP_URL_HOST);
            if (!in_array($host, ['localhost', '127.0.0.1', ''], true)) {
                $default = $host;
            }
        }

        while (true) {
            $domain = strtolower(trim($this->ask($this->t('Dominio (sin http://)', 'Domain (without http://)'), $default)));
            $domain = (string) preg_replace('#^https?://|/.*$#', '', $domain);
            if (preg_match('/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain) === 1) {
                return $domain;
            }
            $this->error($this->t('Dominio inválido.', 'Invalid domain.'));
            if ($this->assumeYes || !$this->interactive()) {
                return null;
            }
        }
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
        return $slug !== '' ? $slug : 'lilaphp';
    }
}

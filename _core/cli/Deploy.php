<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `sudo php cli.php deploy:setup [--dry-run] [--yes]` — guided production setup (Ubuntu/Debian/RHEL).
 *
 * Asks one question at a time (Enter keeps the value read from .env), then:
 *   - updates .env (APP_DEBUG=false, APP_ENV=production, PORT, APP_URL...) keeping .env.bak
 *   - runs migrations, optimize, sitemap/robots and (optionally) Tailwind build
 *   - installs a systemd service for THIS app only (FrankenPHP or PHP built-in server)
 *     plus optional queue worker and daily database backup timer
 *   - writes the Nginx site (static files served by Nginx, the rest proxied) and runs `nginx -t`
 *   - requests HTTPS with Certbot
 *   - fixes ownership/permissions and checks the app answers on its internal port
 *
 * Without root (or with --dry-run) it only writes the files to deploy/ and prints the commands.
 * Each app is an independent service: deploying, restarting or removing one never touches the others.
 */
class Deploy extends Command
{
    private bool $dryRun = false;
    private bool $isRoot = false;
    /** @var array<int, string> */
    private array $failed = [];

    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $this->dryRun = $this->hasFlag($args, 'dry-run');
        $this->isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $project = Config::$DIR_PROJECT;

        $this->banner($this->t('Configuración de producción (Linux)', 'Production setup (Linux)'));

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->warning($this->t('No es Linux: solo se generarán los archivos en deploy/.', 'Not Linux: files will only be generated in deploy/.'));
            $this->dryRun = true;
        }
        if (!$this->isRoot && !$this->dryRun) {
            $this->warning($this->t(
                'Sin root: se generan los archivos en deploy/ y se muestran los comandos. Para aplicar: sudo php cli.php deploy:setup',
                'Not root: files go to deploy/ and commands are printed. To apply: sudo php cli.php deploy:setup'
            ));
            $this->dryRun = true;
        }
        if (!is_file(Config::envFile())) {
            copy($project . '/.env_example', Config::envFile());
            Config::reload();
        }

        // ------------------------------------------------------------------
        // Questions
        // ------------------------------------------------------------------
        $env = [];

        if (Config::$DEBUG && $this->confirm($this->t('APP_DEBUG está en true. ¿Poner APP_DEBUG=false para producción?', 'APP_DEBUG is true. Set APP_DEBUG=false for production?'))) {
            $env['APP_DEBUG'] = 'false';
        }
        $env['APP_ENV'] = 'production';

        if (Config::$HOST !== '127.0.0.1' && $this->confirm($this->t('HOST es ' . Config::$HOST . '. ¿Escuchar solo en 127.0.0.1 (solo Nginx accede)?', 'HOST is ' . Config::$HOST . '. Bind to 127.0.0.1 (only Nginx can reach it)?'))) {
            $env['HOST'] = '127.0.0.1';
        }

        if (strlen(Config::$APP_KEY) < 32) {
            if ($this->confirm($this->t('APP_KEY está vacía. ¿Generarla ahora?', 'APP_KEY is empty. Generate it now?'))) {
                $env['APP_KEY'] = KeyGen::newKey();
            } else {
                $this->warning($this->t('Sin APP_KEY no funcionan Security::encrypt() ni JWT.', 'Without APP_KEY, Security::encrypt() and JWT will not work.'));
            }
        }

        $currentHost = (string) parse_url(Config::$APP_URL, PHP_URL_HOST);
        $defaultDomain = in_array($currentHost, ['localhost', '127.0.0.1', ''], true) ? '' : $currentHost;
        do {
            $domain = strtolower(trim($this->ask($this->t('Dominio (sin http://)', 'Domain (without http://)'), $defaultDomain)));
            $domain = (string) preg_replace('#^https?://|/.*$#', '', $domain);
            $valid = (bool) preg_match('/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain);
            if (!$valid) {
                $this->error($this->t('Dominio inválido.', 'Invalid domain.'));
                if ($this->assumeYes || !$this->interactive()) {
                    $this->error($this->t('Con --yes, APP_URL debe tener un dominio real.', 'With --yes, APP_URL must contain a real domain.'));
                    return 1;
                }
            }
        } while (!$valid);

        $isApex = substr_count($domain, '.') === 1;
        $withWww = $isApex && $this->confirm($this->t("¿Servir también www.{$domain}?", "Also serve www.{$domain}?"));

        $port = (int) $this->ask($this->t('Puerto interno de la app', 'Internal port for the app'), (string) $this->suggestPort());
        $env['PORT'] = (string) $port;

        $defaultService = (string) Config::get('SERVICE_NAME', '');
        if ($defaultService === '' || $defaultService === 'lilaphp') {
            $defaultService = $this->slug(basename($project));
        }
        $service = $this->slug($this->ask($this->t('Nombre del servicio systemd', 'systemd service name'), $defaultService));
        $env['SERVICE_NAME'] = $service;

        $franken = Doctor::findFrankenPhp($this->which('frankenphp'));
        $runtime = $this->choice($this->t('Servidor PHP', 'PHP server'), [
            'frankenphp' => 'FrankenPHP' . ($franken ? " ({$franken})" : $this->t(' — se instala ahora', ' — will be installed now')) . $this->t(' [recomendado]', ' [recommended]'),
            'php' => $this->t('PHP built-in server (php -S, tráfico bajo, sin dependencias)', 'PHP built-in server (php -S, low traffic, no dependencies)'),
        ], $franken !== null ? 'frankenphp' : 'php');

        // PHP2Shell (CVE-2026-109618 / CVE-2026-109619): never deploy a vulnerable PHP.
        $runtimePhp = $runtime === 'frankenphp' && $franken !== null ? Doctor::frankenphpPhpVersion($franken) : ($runtime === 'php' ? PHP_VERSION : null);
        $min = $runtime === 'php' ? Doctor::systemPhpVulnerable() : ($runtimePhp !== null ? Doctor::securePhpMinimum($runtimePhp) : null);
        $missingExt = $runtime === 'frankenphp' && $franken !== null ? Doctor::frankenphpMissingExtensions($franken) : [];
        if ($missingExt === ['__php_cli_unsupported__']) {
            $missingExt = [];
        }
        if ($runtime === 'frankenphp' && $franken !== null && $missingExt !== []) {
            $this->error($this->t('Al PHP de FrankenPHP le faltan extensiones: ', 'FrankenPHP\'s PHP is missing extensions: ') . implode(', ', $missingExt));
            $this->line('  ' . $this->t('Debian/Ubuntu (paquete de FrankenPHP): ', 'Debian/Ubuntu (FrankenPHP package): ') . 'sudo apt install ' . implode(' ', array_map(static fn ($e) => 'php-zts-' . str_replace('_', '-', $e), $missingExt)));
            $this->line('  ' . $this->t('O usá el binario estático: ', 'Or use the static binary: ') . 'curl https://frankenphp.dev/install.sh | sh');
            if (!$this->confirm($this->t('¿Continuar igual?', 'Continue anyway?'), false)) {
                return 1;
            }
        }
        if ($runtimePhp !== null && $min !== null) {
            $this->error($this->t(
                "PHP {$runtimePhp} (" . ($runtime === 'frankenphp' ? 'FrankenPHP' : 'php') . ") es vulnerable a PHP2Shell (CVE-2026-109618/109619). Actualizá a {$min} o superior antes de publicar.",
                "PHP {$runtimePhp} (" . ($runtime === 'frankenphp' ? 'FrankenPHP' : 'php') . ") is vulnerable to PHP2Shell (CVE-2026-109618/109619). Upgrade to {$min} or newer before going live."
            ));
            if (!$this->confirm($this->t('¿Continuar igual? (no recomendado)', 'Continue anyway? (not recommended)'), false)) {
                return 1;
            }
        }

        $user = $this->ask($this->t('Usuario Linux que ejecuta la app', 'Linux user that runs the app'), $this->defaultUser());
        if ($this->isRoot && !$this->userExists($user)) {
            if ($this->confirm($this->t("El usuario '{$user}' no existe. ¿Crearlo (sin login)?", "User '{$user}' does not exist. Create it (no login)?"))) {
                $this->runStep('useradd --system --create-home --shell /usr/sbin/nologin ' . escapeshellarg($user));
            }
        }

        $threads = max(1, (int) $this->ask($this->t('Hilos/workers PHP (más = más RAM)', 'PHP threads/workers (more = more RAM)'), '2'));
        $workerMode = $runtime === 'frankenphp' && $this->confirm($this->t('¿Activar worker mode de FrankenPHP? (más rápido, experimental)', 'Enable FrankenPHP worker mode? (faster, experimental)'), false);

        $installNginx = $this->confirm($this->t('¿Instalar el sitio en Nginx?', 'Install the Nginx site?'));
        $certbot = $installNginx && $this->confirm($this->t('¿Pedir certificado HTTPS gratis con Certbot (Let\'s Encrypt)?', 'Request a free HTTPS certificate with Certbot (Let\'s Encrypt)?'));
        $email = $certbot ? $this->ask($this->t('Email para avisos de Let\'s Encrypt', 'E-mail for Let\'s Encrypt notices'), "admin@{$domain}") : '';
        $env['APP_URL'] = ($certbot ? 'https://' : 'http://') . $domain;

        $hasJobs = (glob(Config::$DIR_APP . '/jobs/*.php') ?: []) !== [];
        $queueWorker = $this->confirm($this->t('¿Instalar el worker de tareas en segundo plano (task:work)?', 'Install the background job worker (task:work)?'), $hasJobs);
        $backups = $this->confirm($this->t('¿Backup diario de la base de datos (14 copias)?', 'Daily database backup (keep 14)?'), Config::$DB_TYPE === 'sqlite');
        $buildCss = $this->confirm($this->t('¿Compilar Tailwind (CSS de producción en vez de tailwind.js)?', 'Compile Tailwind (production CSS instead of tailwind.js)?'), is_file($project . '/bin/tailwindcss'));

        // Permission questions
        $permSteps = $this->permissionSteps($project, $user);

        // ------------------------------------------------------------------
        // Summary
        // ------------------------------------------------------------------
        $names = $domain . ($withWww ? " + www.{$domain}" : '');
        $this->line();
        $this->line("\033[1m" . $this->t('Resumen', 'Summary') . "\033[0m");
        $this->line("  • {$this->t('Dominio', 'Domain')}   {$names}");
        $this->line("  • URL       {$env['APP_URL']}");
        $this->line("  • Service   {$service}.service ({$runtime}" . ($workerMode ? ' worker' : '') . ", {$threads} threads, 127.0.0.1:{$port})");
        $this->line("  • {$this->t('Usuario', 'User')}   {$user}");
        $this->line('  • Nginx     ' . ($installNginx ? $this->t('sí', 'yes') : 'no') . ' · HTTPS ' . ($certbot ? $this->t('sí', 'yes') : 'no'));
        $this->line('  • Worker    ' . ($queueWorker ? "{$service}-worker.service" : 'no') . ' · Backup ' . ($backups ? "{$service}-backup.timer" : 'no'));
        $this->line("  • {$this->t('Archivos', 'Files')}  deploy/");
        $this->line();

        if (!$this->confirm($this->t('¿Aplicar estos cambios?', 'Apply these changes?'))) {
            $this->info($this->t('Cancelado. Nada fue modificado.', 'Cancelled. Nothing was changed.'));
            return 1;
        }

        // ------------------------------------------------------------------
        // Files
        // ------------------------------------------------------------------
        if ($this->dryRun) {
            $this->info($this->t('Cambios para .env (no aplicados en simulación):', 'Changes for .env (not applied in dry run):'));
            foreach ($env as $k => $v) {
                $this->line("  {$k}=" . ($k === 'APP_KEY' ? '(nueva)' : $v));
            }
        } else {
            $this->writeEnv($env, true);
            $this->success('.env ' . $this->t('actualizado (copia en .env.bak)', 'updated (backup in .env.bak)'));
        }

        $deployDir = $project . '/deploy';
        @mkdir($deployDir, 0775, true);

        $frankenBin = $franken ?? '/usr/local/bin/frankenphp';
        $files = [];
        if ($runtime === 'frankenphp') {
            $files['Caddyfile'] = $this->caddyfile($project, $port, $threads, $workerMode);
        }
        $files["{$service}.service"] = $this->serviceUnit($service, $project, $user, $runtime, $frankenBin, $port, $threads);
        if ($queueWorker) {
            $files["{$service}-worker.service"] = $this->workerUnit($service, $project, $user);
        }
        if ($backups) {
            $files["{$service}-backup.service"] = $this->backupService($service, $project, $user);
            $files["{$service}-backup.timer"] = $this->backupTimer($service);
        }
        $files["{$domain}.nginx.conf"] = $this->nginxConf($domain, $withWww, $project, $port);

        foreach ($files as $name => $content) {
            file_put_contents("{$deployDir}/{$name}", str_replace("\r\n", "\n", $content));
        }
        $this->success($this->t('Archivos generados en deploy/: ', 'Files generated in deploy/: ') . implode(', ', array_keys($files)));

        // ------------------------------------------------------------------
        // Apply
        // ------------------------------------------------------------------
        $this->line();
        $php = $this->phpCommand();
        $cli = escapeshellarg($project . '/cli.php');

        $this->runStep("{$php} {$cli} migrate --yes --quiet");
        if ($buildCss) {
            $this->runStep("{$php} {$cli} css:build --yes");
        }
        $this->runStep("{$php} {$cli} sitemap");
        $this->runStep("{$php} {$cli} robots");
        $this->runStep("{$php} {$cli} optimize");

        if ($runtime === 'frankenphp' && $franken === null) {
            $this->runStep('cd /tmp && curl -fsSL https://frankenphp.dev/install.sh | sh && install -m 0755 /tmp/frankenphp /usr/local/bin/frankenphp');
        }

        foreach ($permSteps as $cmd) {
            $this->runStep($cmd);
        }

        foreach (array_keys($files) as $name) {
            if (str_ends_with($name, '.service') || str_ends_with($name, '.timer')) {
                $this->runStep('install -m 0644 ' . escapeshellarg("{$deployDir}/{$name}") . ' ' . escapeshellarg("/etc/systemd/system/{$name}"));
            }
        }
        $this->runStep('systemctl daemon-reload');
        $this->runStep("systemctl enable {$service}.service && systemctl restart {$service}.service");
        if ($queueWorker) {
            $this->runStep("systemctl enable --now {$service}-worker.service && systemctl restart {$service}-worker.service");
        }
        if ($backups) {
            $this->runStep("systemctl enable --now {$service}-backup.timer");
        }

        if ($installNginx) {
            $this->installNginx($deployDir, $domain);
        }
        if ($certbot) {
            $this->runCertbot($domain, $withWww, $email);
        }

        // ------------------------------------------------------------------
        // Check
        // ------------------------------------------------------------------
        if (!$this->dryRun) {
            $ok = false;
            for ($i = 0; $i < 10 && !$ok; $i++) {
                usleep(500000);
                $res = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping", false, stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]));
                $ok = is_string($res) && str_contains($res, '"ok"');
            }
            $ok
                ? $this->success($this->t("La app responde en http://127.0.0.1:{$port}/", "The app answers on http://127.0.0.1:{$port}/"))
                : $this->error($this->t("La app no responde en el puerto {$port}. Revisá: journalctl -u {$service} -n 50", "The app does not answer on port {$port}. Check: journalctl -u {$service} -n 50"));
        }

        $this->line();
        if ($this->failed !== []) {
            $this->warning($this->t('Pasos con error:', 'Failed steps:'));
            foreach ($this->failed as $f) {
                $this->line("  - {$f}");
            }
        }
        if ($this->dryRun) {
            $this->info($this->t('Modo simulación: ejecutá los comandos de arriba como root o corré sudo php cli.php deploy:setup', 'Dry run: run the commands above as root or use sudo php cli.php deploy:setup'));
        } else {
            $this->success('🚀 ' . $this->t('¡Listo! Tu sitio: ', 'Done! Your site: ') . $env['APP_URL']);
            $this->line("  \033[2mjournalctl -u {$service} -f   ·   systemctl restart {$service}   ·   php cli.php deploy:update\033[0m");
        }
        return $this->failed === [] ? 0 : 1;
    }

    // ----------------------------------------------------------------------
    // Templates
    // ----------------------------------------------------------------------

    private function caddyfile(string $project, int $port, int $threads, bool $workerMode): string
    {
        $worker = $workerMode
            ? "\n\t\tworker {\n\t\t\tfile {$project}/worker.php\n\t\t\tnum {$threads}\n\t\t}"
            : '';
        return <<<CADDY
# FrankenPHP config for this app only (generated by php cli.php deploy:setup).
# Nginx terminates HTTPS and proxies here. Admin API is disabled so many apps can coexist.
{
	admin off
	auto_https off
	persist_config off
	frankenphp {
		num_threads {$threads}{$worker}
	}
}

:{$port} {
	bind 127.0.0.1
	root * {$project}/public
	php_server
}

CADDY;
    }

    private function serviceUnit(string $service, string $project, string $user, string $runtime, string $franken, int $port, int $threads): string
    {
        $group = $this->primaryGroup($user);
        if ($runtime === 'frankenphp') {
            $exec = "ExecStart={$franken} run --config {$project}/deploy/Caddyfile --adapter caddyfile";
            $extra = "Environment=XDG_DATA_HOME={$project}/storage/caddy\nEnvironment=XDG_CONFIG_HOME={$project}/storage/caddy";
        } else {
            $php = PHP_BINARY;
            $exec = "ExecStart={$php} -d opcache.enable=1 -d opcache.enable_cli=1 -S 127.0.0.1:{$port} -t {$project}/public {$project}/public/index.php";
            $extra = "Environment=PHP_CLI_SERVER_WORKERS={$threads}\n# The built-in server logs every request to stderr: keep the journal clean (app logs live in storage/logs)\nStandardError=null";
        }

        return <<<UNIT
[Unit]
Description={$service} (LilaPHP)
After=network.target

[Service]
Type=simple
User={$user}
Group={$group}
WorkingDirectory={$project}
{$exec}
{$extra}
Restart=always
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full

[Install]
WantedBy=multi-user.target

UNIT;
    }

    private function workerUnit(string $service, string $project, string $user): string
    {
        $php = $this->phpExec();
        $group = $this->primaryGroup($user);
        return <<<UNIT
[Unit]
Description={$service} background jobs (LilaPHP)
After=network.target

[Service]
Type=simple
User={$user}
Group={$group}
WorkingDirectory={$project}
ExecStart={$php} {$project}/cli.php task:work
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target

UNIT;
    }

    private function backupService(string $service, string $project, string $user): string
    {
        $php = $this->phpExec();
        return <<<UNIT
[Unit]
Description={$service} database backup (LilaPHP)

[Service]
Type=oneshot
User={$user}
WorkingDirectory={$project}
ExecStart={$php} {$project}/cli.php db:backup --keep=14

UNIT;
    }

    private function backupTimer(string $service): string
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

    private function nginxConf(string $domain, bool $withWww, string $project, int $port): string
    {
        $names = $domain . ($withWww ? " www.{$domain}" : '');
        return <<<NGINX
# {$domain} → LilaPHP app on 127.0.0.1:{$port} (generated by php cli.php deploy:setup)
server {
    listen 80;
    listen [::]:80;
    server_name {$names};

    root {$project}/public;
    client_max_body_size 25m;
    server_tokens off;

    gzip on;
    gzip_comp_level 5;
    gzip_min_length 512;
    gzip_vary on;
    gzip_types text/plain text/css application/javascript application/json image/svg+xml application/xml;

    # Static files straight from disk (versioned with ?v=, safe to cache long)
    location ~* \.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|txt|xml|webmanifest|pdf)$ {
        try_files \$uri @app;
        expires 30d;
        add_header Cache-Control "public";
        access_log off;
    }

    location ^~ /.well-known/ {
        try_files \$uri =404;
    }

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
}

NGINX;
    }

    // ----------------------------------------------------------------------
    // Steps
    // ----------------------------------------------------------------------

    private function installNginx(string $deployDir, string $domain): void
    {
        if ($this->which('nginx') === null) {
            if ($this->which('apt-get') !== null && $this->confirm($this->t('Nginx no está instalado. ¿Instalarlo con apt-get?', 'Nginx is not installed. Install it with apt-get?'))) {
                $this->runStep('apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nginx');
            } elseif (!$this->dryRun) {
                $this->failed[] = 'nginx ' . $this->t('no instalado', 'not installed');
                return;
            }
        }

        $src = escapeshellarg("{$deployDir}/{$domain}.nginx.conf");
        if (is_dir('/etc/nginx/sites-available') || $this->dryRun) {
            $available = "/etc/nginx/sites-available/{$domain}.conf";
            $enabled = "/etc/nginx/sites-enabled/{$domain}.conf";
            $this->runStep("install -m 0644 {$src} " . escapeshellarg($available));
            $this->runStep('ln -sf ' . escapeshellarg($available) . ' ' . escapeshellarg($enabled));
            if ($this->runStep('nginx -t') !== 0 && !$this->dryRun) {
                $this->runStep('rm -f ' . escapeshellarg($enabled));
                $this->error($this->t('nginx -t falló: el sitio se deshabilitó para no romper los demás.', 'nginx -t failed: the site was disabled so other sites keep working.'));
                return;
            }
        } else {
            $conf = "/etc/nginx/conf.d/{$domain}.conf";
            $this->runStep("install -m 0644 {$src} " . escapeshellarg($conf));
            if ($this->runStep('nginx -t') !== 0 && !$this->dryRun) {
                $this->runStep('rm -f ' . escapeshellarg($conf));
                return;
            }
        }
        $this->runStep('systemctl reload nginx');
    }

    private function runCertbot(string $domain, bool $withWww, string $email): void
    {
        if ($this->which('certbot') === null) {
            if ($this->which('apt-get') !== null && $this->confirm($this->t('Certbot no está instalado. ¿Instalar certbot + python3-certbot-nginx?', 'Certbot is not installed. Install certbot + python3-certbot-nginx?'))) {
                $this->runStep('DEBIAN_FRONTEND=noninteractive apt-get install -y -qq certbot python3-certbot-nginx');
            } elseif (!$this->dryRun) {
                $this->failed[] = 'certbot';
                return;
            }
        }
        $domains = '-d ' . escapeshellarg($domain) . ($withWww ? ' -d ' . escapeshellarg("www.{$domain}") : '');
        $this->warning($this->t('El DNS del dominio ya debe apuntar a este servidor.', 'The domain DNS must already point to this server.'));
        $this->runStep('certbot --nginx --non-interactive --agree-tos --redirect -m ' . escapeshellarg($email) . " {$domains}");
    }

    /**
     * @return array<int, string>
     */
    private function permissionSteps(string $project, string $user): array
    {
        $steps = [];
        $group = $this->primaryGroup($user);
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($project))['name'] ?? '') : '';

        if ($owner !== $user && $this->confirm($this->t(
            "{$project} pertenece a '{$owner}' pero el servicio corre como '{$user}' (necesita escribir storage/). ¿Ejecutar chown -R {$user}:{$group}?",
            "{$project} is owned by '{$owner}' but the service runs as '{$user}' (it writes storage/). Run chown -R {$user}:{$group}?"
        ))) {
            $steps[] = 'chown -R ' . escapeshellarg("{$user}:{$group}") . ' ' . escapeshellarg($project);
        }

        $env = Config::envFile();
        $perms = @fileperms($env);
        if ($perms !== false && ($perms & 0o044) !== 0 && $this->confirm($this->t(
            ".env es legible por otros usuarios (tiene secretos). ¿Restringirlo a '{$user}' (chmod 600)?",
            ".env is readable by other users (it contains secrets). Restrict it to '{$user}' (chmod 600)?"
        ))) {
            $steps[] = 'chown ' . escapeshellarg("{$user}:{$group}") . ' ' . escapeshellarg($env) . ' && chmod 600 ' . escapeshellarg($env);
            $steps[] = 'chmod 600 ' . escapeshellarg($env . '.bak') . ' 2>/dev/null || true';
        }

        // Nginx (www-data) must traverse the parent folders to read public/
        $blocked = [];
        $dir = dirname($project);
        while ($dir !== '/' && $dir !== '' && $dir !== '.') {
            $p = @fileperms($dir);
            if ($p !== false && ($p & 0o001) === 0) {
                $blocked[] = $dir;
            }
            $dir = dirname($dir);
        }
        if ($blocked !== [] && $this->confirm($this->t(
            'Nginx no puede atravesar ' . implode(', ', $blocked) . ' para leer public/. ¿Ejecutar chmod o+x en esas carpetas?',
            'Nginx cannot traverse ' . implode(', ', $blocked) . ' to read public/. Run chmod o+x on them?'
        ))) {
            foreach ($blocked as $b) {
                $steps[] = 'chmod o+x ' . escapeshellarg($b);
            }
        }
        $steps[] = 'chown -R ' . escapeshellarg("{$user}:{$group}") . ' ' . escapeshellarg($project . '/storage');
        $steps[] = 'chmod -R o+rX ' . escapeshellarg($project . '/public');
        $steps[] = 'chmod -R ug+rwX ' . escapeshellarg($project . '/storage');

        return $steps;
    }

    /**
     * Prints and runs a command (or only prints it in dry-run mode). Returns the exit code.
     */
    private function runStep(string $cmd): int
    {
        if ($this->dryRun) {
            echo "  \033[2m\$ {$cmd}\033[0m" . PHP_EOL;
            return 0;
        }
        $code = $this->execShell($cmd);
        if ($code !== 0) {
            $this->failed[] = $cmd;
            $this->error($this->t('Falló (código ', 'Failed (exit ') . $code . ')');
        }
        return $code;
    }

    // ----------------------------------------------------------------------

    private function suggestPort(): int
    {
        if (Config::$PORT !== 8000 && Config::$PORT > 0) {
            return Config::$PORT;
        }
        for ($p = 3000; $p < 3100; $p++) {
            if (!Doctor::isPortOccupied($p)) {
                return $p;
            }
        }
        return 3000;
    }

    private function defaultUser(): string
    {
        $sudoUser = (string) (getenv('SUDO_USER') ?: '');
        if ($sudoUser !== '' && $sudoUser !== 'root') {
            return $sudoUser;
        }
        if (function_exists('posix_getpwuid')) {
            $owner = posix_getpwuid((int) fileowner(Config::$DIR_PROJECT))['name'] ?? '';
            if ($owner !== '' && $owner !== 'root') {
                return $owner;
            }
        }
        return 'www-data';
    }

    private function userExists(string $user): bool
    {
        return function_exists('posix_getpwnam') ? posix_getpwnam($user) !== false : true;
    }

    private function primaryGroup(string $user): string
    {
        if (function_exists('posix_getpwnam') && ($pw = posix_getpwnam($user)) !== false && function_exists('posix_getgrgid')) {
            return (string) (posix_getgrgid($pw['gid'])['name'] ?? $user);
        }
        return $user;
    }

    private function slug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));
        return $slug !== '' ? $slug : 'lilaphp';
    }
}

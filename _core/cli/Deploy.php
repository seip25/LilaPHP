<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `sudo php cli.php deploy:setup [--runtime=php-fpm|frankenphp|php] [--dry-run] [--yes]` — guided production setup (Ubuntu/Debian/RHEL).
 *
 * Asks one question at a time (Enter keeps the value read from .env), then:
 *   - updates .env (APP_DEBUG=false, APP_ENV=production, PORT, APP_URL...) keeping .env.bak
 *   - runs migrations, optimize, sitemap/robots and (optionally) Tailwind build
 *   - installs a PHP-FPM pool with its own Linux user (default) or a systemd service (FrankenPHP or PHP
 *     built-in server) for THIS app only, plus optional queue worker and daily database backup timer
 *   - writes the Nginx site (static files served by Nginx, the rest proxied) and runs `nginx -t`
 *   - requests HTTPS with Certbot
 *   - fixes ownership/permissions and checks the app answers on its internal port
 *
 * Without root (or with --dry-run) it only writes the files to deploy/ and prints the commands.
 * Each app is an independent service: deploying, restarting or removing one never touches the others.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#deploy-setup
 */
class Deploy extends Command
{
    use ServerApp;

    private bool $dryRun = false;
    private bool $isRoot = false;
    /** @var array<int, string> */
    private array $failed = [];

    /**
     * Runs `php cli.php deploy:setup`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php deploy:setup
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#deploy-setup
     */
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

        $defaultService = (string) Config::get('SERVICE_NAME', '');
        if ($defaultService === '' || $defaultService === 'lilaphp') {
            $defaultService = $this->slug(basename($project));
        }
        $service = $this->slug($this->ask($this->t('Nombre del servicio systemd', 'systemd service name'), $defaultService));
        $env['SERVICE_NAME'] = $service;

        $franken = Doctor::findFrankenPhp($this->which('frankenphp'));
        $runtimes = [
            'php-fpm' => $this->t('PHP-FPM ' . $this->fpmVersion() . ' (pool propio, ~0 MB en reposo) [recomendado]', 'PHP-FPM ' . $this->fpmVersion() . ' (own pool, ~0 MB idle) [recommended]'),
            'frankenphp' => 'FrankenPHP' . ($franken ? " ({$franken})" : $this->t(' — se instala ahora', ' — will be installed now')),
            'php' => $this->t('PHP built-in server (php -S, tráfico bajo, sin dependencias)', 'PHP built-in server (php -S, low traffic, no dependencies)'),
        ];
        // The FPM setup needs apt (Debian/Ubuntu layout: /etc/php/<ver>/fpm/pool.d).
        if ($this->which('apt-get') === null) {
            unset($runtimes['php-fpm']);
        }
        $runtime = (string) $this->option($args, 'runtime');
        if (!isset($runtimes[$runtime])) {
            $runtime = $this->choice($this->t('Servidor PHP', 'PHP server'), $runtimes, $this->defaultRuntime($service, array_keys($runtimes), $franken !== null));
        }
        $isFpm = $runtime === 'php-fpm';

        $port = Config::$PORT;
        if (!$isFpm) {
            $port = (int) $this->ask($this->t('Puerto interno de la app', 'Internal port for the app'), (string) $this->suggestPort());
            $env['PORT'] = (string) $port;
        }

        // PHP2Shell (CVE-2026-109618 / CVE-2026-109619): never deploy a vulnerable PHP.
        $runtimePhp = $runtime === 'frankenphp' && $franken !== null ? Doctor::frankenphpPhpVersion($franken) : ($runtime !== 'frankenphp' ? PHP_VERSION : null);
        $min = $runtime !== 'frankenphp' ? Doctor::systemPhpVulnerable() : ($runtimePhp !== null ? Doctor::securePhpMinimum($runtimePhp) : null);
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

        $user = $this->ask($this->t('Usuario Linux que ejecuta la app', 'Linux user that runs the app'), $isFpm ? ($this->fpmPool($service)['user'] ?? ServerScripts::appUser($service)) : $this->defaultUser());
        $createUser = '';
        if (!$this->userExists($user)) {
            if ($this->confirm($this->t("El usuario '{$user}' no existe. ¿Crearlo (sin login)?", "User '{$user}' does not exist. Create it (no login)?"))) {
                $createUser = 'useradd --system --user-group --no-create-home --home-dir ' . escapeshellarg($project . '/storage') . ' --shell /usr/sbin/nologin ' . escapeshellarg($user);
            }
        }

        $pools = implode("\n", array_map(static fn (string $file): string => (string) @file_get_contents($file), glob('/etc/php/*/fpm/pool.d/*.conf') ?: []));
        $children = ServerScripts::maxChildren($this->ramMb(), ServerScripts::otherChildren($pools, $service));
        $threads = $isFpm
            ? max(1, (int) $this->ask($this->t('Procesos PHP-FPM máximos (según la RAM)', 'Max PHP-FPM children (from RAM)'), (string) $children))
            : max(1, (int) $this->ask($this->t('Hilos/workers PHP (más = más RAM)', 'PHP threads/workers (more = more RAM)'), '2'));
        $pool = ['pm' => 'ondemand', 'memory_mb' => 128, 'upload_mb' => 25];
        if ($isFpm && $this->confirm($this->t('¿Configurar en detalle PHP-FPM para este proyecto? (tipo de procesos, memoria, subidas)', 'Configure PHP-FPM for this project in detail? (process manager, memory, uploads)'), false)) {
            $pool['pm'] = $this->choice($this->t('Procesos PHP-FPM de esta app', 'PHP-FPM processes of this app'), [
                'ondemand' => $this->t('ondemand: ~0 MB en reposo (VPS chica o varias apps)', 'ondemand: ~0 MB while idle (small VPS or several apps)'),
                'dynamic' => $this->t('dynamic: siempre hay algunos listos (tráfico constante)', 'dynamic: some are always ready (steady traffic)'),
                'static' => $this->t('static: cantidad fija (servidor solo para esta app)', 'static: fixed number (server dedicated to this app)'),
            ], 'ondemand');
            $pool['memory_mb'] = (int) $this->ask($this->t('Memoria máxima por petición en MB (memory_limit)', 'Max memory per request in MB (memory_limit)'), '128');
            $pool['upload_mb'] = (int) $this->ask($this->t('Tamaño máximo de subida (MB)', 'Max upload size (MB)'), '25');
        }
        $workerMode = $runtime === 'frankenphp' && $this->confirm($this->t('¿Activar worker mode de FrankenPHP? (más rápido, experimental)', 'Enable FrankenPHP worker mode? (faster, experimental)'), false);

        $installNginx = $this->confirm($this->t('¿Instalar el sitio en Nginx?', 'Install the Nginx site?'));
        $certbot = $installNginx && !$this->hasFlag($args, 'no-certbot') && $this->confirm($this->t('¿Pedir certificado HTTPS gratis con Certbot (Let\'s Encrypt)?', 'Request a free HTTPS certificate with Certbot (Let\'s Encrypt)?'));
        $email = $certbot ? $this->ask($this->t('Email para avisos de Let\'s Encrypt', 'E-mail for Let\'s Encrypt notices'), "admin@{$domain}") : '';
        $env['APP_URL'] = ($certbot ? 'https://' : 'http://') . $domain;

        $hasJobs = (glob(Config::$DIR_APP . '/jobs/*.php') ?: []) !== [];
        $queueWorker = $this->confirm($this->t('¿Instalar el worker de tareas en segundo plano (task:work)?', 'Install the background job worker (task:work)?'), $hasJobs);
        $wsPort = 0;
        if (is_dir($project . '/vendor/workerman/workerman') && $this->confirm($this->t('¿Publicar el servidor WebSocket (ws:serve) en /ws?', 'Publish the WebSocket server (ws:serve) at /ws?'))) {
            $wsPort = $this->freeWsPort((int) Config::get('WS_PORT', 0), $service);
            $env['WS_PORT'] = (string) $wsPort;
        }
        $backups = $this->confirm($this->t('¿Backup diario de la base de datos (14 copias)?', 'Daily database backup (keep 14)?'), Config::$DB_TYPE === 'sqlite');
        $buildCss = $this->confirm($this->t('¿Compilar Tailwind (CSS de producción en vez de tailwind.js)?', 'Compile Tailwind (production CSS instead of tailwind.js)?'), is_file($project . '/bin/tailwindcss'));

        // Permission questions
        $permSteps = $this->permissionSteps($project, $user, $isFpm);

        // ------------------------------------------------------------------
        // Summary
        // ------------------------------------------------------------------
        $names = $domain . ($withWww ? " + www.{$domain}" : '');
        $this->line();
        $this->line("\033[1m" . $this->t('Resumen', 'Summary') . "\033[0m");
        $this->line("  • {$this->t('Dominio', 'Domain')}   {$names}");
        $this->line("  • URL       {$env['APP_URL']}");
        $this->line($isFpm
            ? "  • Service   PHP-FPM {$this->fpmVersion()} · pool {$service} (pm={$pool['pm']}, max_children={$threads}, {$pool['memory_mb']} MB)"
            : "  • Service   {$service}.service ({$runtime}" . ($workerMode ? ' worker' : '') . ", {$threads} threads, 127.0.0.1:{$port})");
        $this->line("  • {$this->t('Usuario', 'User')}   {$user}");
        $this->line('  • Nginx     ' . ($installNginx ? $this->t('sí', 'yes') : 'no') . ' · HTTPS ' . ($certbot ? $this->t('sí', 'yes') : 'no'));
        $this->line('  • Worker    ' . ($queueWorker ? "{$service}-worker.service" : 'no') . ' · WebSocket ' . ($wsPort > 0 ? "127.0.0.1:{$wsPort}" : 'no') . ' · Backup ' . ($backups ? "{$service}-backup.timer" : 'no'));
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
        if ($isFpm) {
            $files["{$service}-fpm.conf"] = ServerScripts::fpmPool(['service' => $service, 'user' => $user, 'data_dir' => Config::storage(), 'max_children' => $threads, 'ws_port' => $wsPort] + $pool);
        } else {
            $files["{$service}.service"] = $this->serviceUnit($service, $project, $user, $runtime, $frankenBin, $port, $threads);
        }
        if ($queueWorker) {
            $files["{$service}-worker.service"] = ServerScripts::workerUnit($service, $user, $createUser !== '' ? $user : $this->primaryGroup($user), $project, $this->phpExec());
        }
        if ($wsPort > 0) {
            $files["{$service}-ws.service"] = ServerScripts::wsUnit($service, $user, $createUser !== '' ? $user : $this->primaryGroup($user), $project, $this->phpExec(), $wsPort);
        }
        if ($backups) {
            $files["{$service}-backup.service"] = ServerScripts::backupService($service, $user, $project, $this->phpExec());
            $files["{$service}-backup.timer"] = ServerScripts::backupTimer($service);
        }
        $files["{$domain}.nginx.conf"] = ServerScripts::nginxSite(['domain' => $domain, 'with_www' => $withWww, 'public' => $project . '/public', 'runtime' => $runtime, 'service' => $service, 'port' => $port, 'ws_port' => $wsPort, 'upload_mb' => $pool['upload_mb']]);
        // Same steps as the remote deploy (tested config, graceful reload, HTTPS kept), in one script.
        $files['setup-server.sh'] = "#!/usr/bin/env bash\nset -euo pipefail\n" . ServerScripts::vars([
            'SERVICE' => $service,
            'DOMAIN' => $domain,
            'APP_USER' => $user,
            'STAGING' => $deployDir,
            'STATE_DIR' => $deployDir,
            'PHP_VER' => $this->fpmVersion(),
            'DB_TYPE' => Config::$DB_TYPE,
            'NGINX_FILE' => "{$domain}.nginx.conf",
            'CERTBOT' => $certbot,
            'CERTBOT_ARGS' => '-m ' . preg_replace('/[^A-Za-z0-9.@_+-]/', '', $email) . " -d {$domain}" . ($withWww ? " -d www.{$domain}" : ''),
            'ENV_FILE' => Config::envFile(),
            'ALLOW_VULNERABLE' => $isFpm && $min !== null,
        ]) . ServerScripts::phpVars(ServerScripts::extensions(Config::$DB_TYPE, in_array('redis', [(string) Config::get('CACHE_DRIVER', ''), (string) Config::get('QUEUE_DRIVER', '')], true), $project))
            . "\n" . ServerScripts::APT . ($isFpm ? ServerScripts::PHP . ServerScripts::FPM : '') . ($installNginx ? ServerScripts::NGINX : '') . ($isFpm ? ServerScripts::DROP_SERVICE : '');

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

        if ($createUser !== '') {
            $this->runStep($createUser);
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
        if (!$isFpm) {
            $this->runStep("systemctl enable {$service}.service && systemctl restart {$service}.service");
        }
        if ($queueWorker) {
            $this->runStep("systemctl enable --now {$service}-worker.service && systemctl restart {$service}-worker.service");
        }
        if ($wsPort > 0) {
            $this->runStep("systemctl enable {$service}-ws.service && systemctl restart {$service}-ws.service");
        }
        if ($backups) {
            $this->runStep("systemctl enable --now {$service}-backup.timer");
        }

        if ($certbot) {
            $this->warning($this->t('El DNS del dominio ya debe apuntar a este servidor.', 'The domain DNS must already point to this server.'));
        }
        if ($isFpm || $installNginx) {
            $this->runStep('bash ' . escapeshellarg("{$deployDir}/setup-server.sh"));
        }
        if (!$isFpm && ($pool = $this->fpmPool($service)) !== null) {
            $this->runStep('rm -f ' . escapeshellarg($pool['file']) . " && systemctl reload php{$pool['version']}-fpm");
        }

        // ------------------------------------------------------------------
        // Check
        // ------------------------------------------------------------------
        if (!$this->dryRun && $certbot && !$this->siteHasHttps($domain)) {
            $this->failed[] = 'certbot (HTTPS)';
        }
        if (!$this->dryRun && $isFpm) {
            if ($installNginx && !$this->pingNginx($domain)) {
                $this->failed[] = '/_lila/ping';
            }
        } elseif (!$this->dryRun) {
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
            if ($this->failed === []) {
                $this->success('🚀 ' . $this->t('¡Listo! Tu sitio: ', 'Done! Your site: ') . $env['APP_URL']);
            }
            $this->line("  \033[2mphp cli.php deploy:status   ·   deploy:logs   ·   deploy:restart   ·   deploy:update\033[0m");
        }
        return $this->failed === [] ? 0 : 1;
    }

    // ----------------------------------------------------------------------
    // Templates
    // ----------------------------------------------------------------------

    /**
     * Caddyfile of the FrankenPHP runtime.
     *
     * @param string $project
     * @param int $port
     * @param int $threads
     * @param bool $workerMode
     * @return string
     */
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

    /**
     * systemd unit of the app.
     *
     * @param string $service
     * @param string $project
     * @param string $user
     * @param string $runtime
     * @param string $franken
     * @param int $port
     * @param int $threads
     * @return string
     */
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

    // ----------------------------------------------------------------------
    // Steps
    // ----------------------------------------------------------------------

    /**
     * @param string $project
     * @param string $user
     * @param bool $isFpm
     * @return array<int, string>
     */
    private function permissionSteps(string $project, string $user, bool $isFpm): array
    {
        $steps = [];
        $group = $this->userExists($user) ? $this->primaryGroup($user) : $user;
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($project))['name'] ?? '') : '';

        if ($isFpm) {
            // The code stays with whoever deploys it (git pull keeps working); the app only owns storage/ and .env.
            foreach (['app', '_core', 'vendor', 'cli.php', 'public'] as $path) {
                $p = @fileperms("{$project}/{$path}");
                if ($p !== false && ($p & 0o004) === 0) {
                    $steps[] = 'chmod -R o+rX ' . escapeshellarg("{$project}/{$path}");
                }
            }
        } elseif ($owner !== $user && $this->confirm($this->t(
            "{$project} pertenece a '{$owner}' pero el servicio corre como '{$user}' (necesita escribir storage/). ¿Ejecutar chown -R {$user}:{$group}?",
            "{$project} is owned by '{$owner}' but the service runs as '{$user}' (it writes storage/). Run chown -R {$user}:{$group}?"
        ))) {
            $steps[] = 'chown -R ' . escapeshellarg("{$user}:{$group}") . ' ' . escapeshellarg($project);
        }

        $env = Config::envFile();
        $perms = @fileperms($env);
        $private = false;
        if ($isFpm) {
            // For the app and, when they have a private group, the person who deploys (git and deploy:status without sudo).
            $private = $owner !== '' && $owner !== 'root' && $this->primaryGroup($owner) === $owner;
            $steps[] = 'chown ' . escapeshellarg($user . ':' . ($private ? $owner : $group)) . ' ' . escapeshellarg($env)
                . ' && chmod ' . ($private ? '640 ' : '600 ') . escapeshellarg($env);
            $steps[] = 'chmod 600 ' . escapeshellarg($env . '.bak') . ' 2>/dev/null || true';
        } elseif ($perms !== false && ($perms & 0o044) !== 0 && $this->confirm($this->t(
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
        $storageGroup = $isFpm && $private ? $owner : $group;
        $steps[] = 'chown -R ' . escapeshellarg("{$user}:{$storageGroup}") . ' ' . escapeshellarg($project . '/storage');
        $steps[] = 'chmod -R o+rX ' . escapeshellarg($project . '/public');
        // storage/ holds the database and the compiled .env: other users stay out.
        $steps[] = 'chmod -R ug+rwX' . ($isFpm ? ',o-rwx ' : ' ') . escapeshellarg($project . '/storage');
        if ($isFpm) {
            $steps[] = 'find ' . escapeshellarg($project . '/storage') . ' -type d -exec chmod g+s {} +';
        }

        return $steps;
    }

    /**
     * Prints and runs a command (or only prints it in dry-run mode). Returns the exit code.
     *
     * @param string $cmd
     * @return int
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

    /**
     * Same PHP as the CLI that runs the setup: its extensions are already the ones the app uses.
     *
     * @return string
     */
    private function fpmVersion(): string
    {
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /**
     * PHP-FPM, unless this app is already installed with another runtime.
     *
     * @param string $service
     * @param array<int, string> $available
     * @param bool $hasFranken
     * @return string
     */
    private function defaultRuntime(string $service, array $available, bool $hasFranken): string
    {
        $unit = (string) @file_get_contents("/etc/systemd/system/{$service}.service");
        if ($unit !== '') {
            return str_contains($unit, 'frankenphp') ? 'frankenphp' : 'php';
        }
        return in_array('php-fpm', $available, true) ? 'php-fpm' : ($hasFranken ? 'frankenphp' : 'php');
    }

    /**
     * Memory of the server, in MB.
     *
     * @return int
     */
    private function ramMb(): int
    {
        return preg_match('/^MemTotal:\s+(\d+)/m', (string) @file_get_contents('/proc/meminfo'), $m) === 1 ? intdiv((int) $m[1], 1024) : 0;
    }

    /**
     * First free port.
     *
     * @return int
     */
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

    /**
     * Port for the WebSocket server: the one of this app, or the first free pair (it also uses the next one).
     *
     * @param int $current WS_PORT of the .env, 0 when it has none.
     * @param string $service
     * @return int
     */
    private function freeWsPort(int $current, string $service): int
    {
        if ($current > 0 && is_file("/etc/systemd/system/{$service}-ws.service")) {
            return $current;
        }
        for ($p = $current ?: 8001; $p < 8200; $p += 2) {
            if (!Doctor::isPortOccupied($p) && !Doctor::isPortOccupied($p + 1)) {
                return $p;
            }
        }
        return 8001;
    }

    /**
     * Linux user suggested for the app.
     *
     * @return string
     */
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

    /**
     * True when the Linux user exists.
     *
     * @param string $user
     * @return bool
     */
    private function userExists(string $user): bool
    {
        return function_exists('posix_getpwnam') ? posix_getpwnam($user) !== false : true;
    }

    /**
     * Main group of a Linux user.
     *
     * @param string $user
     * @return string
     */
    private function primaryGroup(string $user): string
    {
        if (function_exists('posix_getpwnam') && ($pw = posix_getpwnam($user)) !== false && function_exists('posix_getgrgid')) {
            return (string) (posix_getgrgid($pw['gid'])['name'] ?? $user);
        }
        return $user;
    }
}

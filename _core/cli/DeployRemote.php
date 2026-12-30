<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Remote VPS deployment over SSH from Windows, macOS or Linux.
 *
 *   lila deploy            first time: asks domain + SSH, detects the rest, provisions and publishes. Then: push
 *   lila deploy:init       generates deploy/config.json, nginx.conf, FPM pool (or Caddyfile), units and setup.sh
 *   lila deploy:push       release tarball → backup → migrate → switch symlink → health check (reverts if it fails)
 *   lila deploy:rollback   points the current symlink to the previous healthy release
 *
 * PHP-FPM (own pool and Linux user per app) is the default runtime; FrankenPHP with --runtime=frankenphp.
 * An existing deploy/config.json keeps its runtime and user.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#deploy-remoto
 */
class DeployRemote extends Command
{
    /** Excluded at any depth. */
    private const EXCLUDE_DIRS = [
        '.git',
        '.github',
        'node_modules',
        '.idea',
        '.vscode',
    ];

    /** Excluded only at the project root (app/pages/desktop/ or app/pages/build/ must ship). */
    private const EXCLUDE_ROOT = [
        'deploy', 'build', 'dist', 'desktop', 'tests',
        '.agents', '.claude', '.cursor', 'AGENTS.md', 'CLAUDE.md', 'GEMINI.md', '.env_example', '.gitignore', '.gitattributes',
    ];

    /** auth.json and .npmrc hold the Composer and npm tokens of the developer. */
    private const EXCLUDE_FILES = ['.DS_Store', 'Thumbs.db', 'auth.json', '.npmrc'];

    /** Exit codes of the first SSH call. */
    private const SSH_READY = 0;
    private const SSH_NEEDS_SETUP = 10;
    private const SSH_NO_SUDO = 11;

    /** Inside `deploy`: init is followed by the push. */
    protected bool $publishing = false;

    /** `--no-ssh`: prepares deploy/package to be uploaded by hand. */
    protected bool $manual = false;

    /** Accepted (or asked with --upgrade-php): the setup updates the PHP packages of the VPS when they are vulnerable. */
    protected bool $upgradePhp = false;

    /**
     * Runs `php cli.php deploy`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php deploy
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#deploy-remoto
     */
    public function run(array $args): int
    {
        $raw = strtolower((string) ($_SERVER['argv'][1] ?? 'deploy:init'));
        return match ($raw) {
            'deploy' => $this->deploy($args),
            'deploy:push' => $this->push($args),
            'deploy:rollback' => $this->rollback($args),
            default => $this->init($args),
        };
    }

    // ------------------------------------------------------------------
    // deploy
    // ------------------------------------------------------------------

    /**
     * One command for everything: the wizard the first time, deploy:push afterwards.
     *
     * @param array $args
     * @return int
     */
    private function deploy(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $this->manual = $this->hasFlag($args, 'no-ssh');
        if (is_file(Config::$DIR_PROJECT . '/deploy/config.json')) {
            return $this->publish($args);
        }
        $rootOnLinux = PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($this->option($args, 'ssh') === null) {
            $places = $rootOnLinux ? ['local' => $this->t('En este servidor (deploy:setup)', 'On this server (deploy:setup)')] : [];
            $places += [
                'ssh' => $this->t('Subirla por SSH a un VPS: crea la carpeta, la configura y la publica', 'Upload it over SSH to a VPS: creates the folder, configures it and publishes'),
                'manual' => $this->t('Sin SSH: preparar un paquete para subirlo a mano (--no-ssh)', 'Without SSH: prepare a package to upload by hand (--no-ssh)'),
            ];
            $where = $this->manual
                ? ($rootOnLinux ? 'local' : 'manual')
                : $this->choice($this->t('¿Cómo publicar la app?', 'How should the app be published?'), $places, (string) array_key_first($places));
            if ($where === 'local') {
                return (new Deploy())->run($args);
            }
            $this->manual = $where === 'manual';
        }
        $this->publishing = true;
        $code = $this->init($args);
        if ($code !== 0) {
            return $code;
        }
        $this->line();
        return $this->publish($args);
    }

    /**
     * Second half of `deploy`: the database, when the production one is still missing, and the release (or the package).
     *
     * @param array<int, string> $args
     * @return int
     */
    private function publish(array $args): int
    {
        if (!$this->hasFlag($args, 'no-db')) {
            $this->offerDatabase();
        }
        $env = Config::parseEnvFile(Config::$DIR_PROJECT . '/deploy/.env.production');
        if (($env['DB_TYPE'] ?? 'sqlite') !== 'sqlite' && ($env['DB_PASSWORD'] ?? '') === '') {
            $this->warning($this->t(
                'Todavía no se publicó nada: completá DB_PASSWORD en deploy/.env.production y volvé a correr deploy.',
                'Nothing was published yet: fill in DB_PASSWORD in deploy/.env.production and run deploy again.'
            ));
            return 1;
        }
        return $this->manual ? $this->package($args) : $this->push($args);
    }

    /**
     * MySQL/PostgreSQL project without production password: offers to install the engine on the VPS and create the
     * database and its user, with a new random password that only goes to deploy/.env.production.
     *
     * @return bool True when the setup will create the database.
     */
    protected function offerDatabase(): bool
    {
        $file = Config::$DIR_PROJECT . '/deploy/.env.production';
        $env = Config::parseEnvFile($file);
        $type = (string) ($env['DB_TYPE'] ?? 'sqlite');
        $host = (string) ($env['DB_HOST'] ?? '');
        if ($type === 'sqlite' || (string) ($env['DB_PASSWORD'] ?? '') !== '' || !in_array($host, ['', '127.0.0.1', 'localhost'], true)) {
            return false;
        }
        $config = $this->loadConfig(true);
        if ($config === null) {
            return false;
        }
        $engine = $type === 'mysql' ? 'MySQL/MariaDB' : 'PostgreSQL';
        if (!$this->confirm($this->t("Tu .env usa {$engine}. ¿Instalarlo en el VPS (si falta) y crear la base y el usuario?", "Your .env uses {$engine}. Install it on the VPS (when missing) and create the database and the user?"), true)) {
            return false;
        }
        $values = $this->askDatabase($type, (string) ($env['DB_NAME'] ?? ''), (string) ($env['DB_USER'] ?? ''), (string) $config['service']);
        $this->setEnvValues($file, $values);
        $config['db_setup'] = true;
        $this->writeLf(Config::$DIR_PROJECT . '/deploy/config.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->success($this->t("Base {$values['DB_NAME']}, usuario {$values['DB_USER']} y contraseña nueva en deploy/.env.production", "Database {$values['DB_NAME']}, user {$values['DB_USER']} and a new password in deploy/.env.production"));
        return true;
    }

    /**
     * Name and user of a database that the server has to create, with a random password.
     *
     * @param string $type mysql or pgsql.
     * @param string $name Suggested name.
     * @param string $user Suggested user. `root` and `postgres` are replaced: the app must not be the administrator.
     * @param string $service
     * @return array<string, string> DB_* values for the .env.
     */
    protected function askDatabase(string $type, string $name, string $user, string $service): array
    {
        $safe = static fn (string $v, int $max): string => substr((string) preg_replace('/[^A-Za-z0-9_-]/', '_', $v), 0, $max);
        $default = $safe(str_replace('-', '_', $service), 32);
        // "lilaphp" is the example of .env_example: two projects with it would ask for the same database.
        $name = $safe(trim($this->ask($this->t('Nombre de la base', 'Database name'), in_array($name, ['', 'lilaphp'], true) ? $default : $name)), 63);
        $user = $safe(trim($this->ask($this->t('Usuario de la base', 'Database user'), in_array($user, ['', 'root', 'postgres'], true) ? $default : $user)), 32);
        return [
            'DB_TYPE' => $type,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => $type === 'mysql' ? '3306' : '5432',
            'DB_NAME' => $name,
            'DB_USER' => $user,
            'DB_PASSWORD' => bin2hex(random_bytes(16)),
        ];
    }

    /**
     * Writes values in an env file: replaces the line of each key or adds it at the end.
     *
     * @param string $path
     * @param array<string, string> $values
     * @return void
     */
    protected function setEnvValues(string $path, array $values): void
    {
        $content = str_replace("\r\n", "\n", (string) @file_get_contents($path));
        foreach ($values as $key => $value) {
            $line = "{$key}={$value}";
            $content = preg_match("/^{$key}=.*$/m", $content) === 1
                ? (string) preg_replace_callback("/^{$key}=.*$/m", static fn (): string => $line, $content)
                : ($content === '' ? '' : rtrim($content, "\n") . "\n") . $line . "\n";
        }
        file_put_contents($path, $content);
        @chmod($path, 0600);
    }

    /**
     * `deploy --no-ssh`: everything the server needs in deploy/package. There, `sudo bash install.sh` does the same as
     * the SSH deploy (folder, PHP, pool, Nginx, HTTPS and the release).
     *
     * @param array<int, string> $args
     * @return int
     */
    private function package(array $args): int
    {
        $project = Config::$DIR_PROJECT;
        $config = $this->loadConfig(true);
        if ($config === null) {
            return 1;
        }
        $this->upgradePhp = $this->upgradePhp || $this->hasFlag($args, 'upgrade-php');
        $this->banner($this->t('Paquete para subir a mano → ', 'Package to upload by hand → ') . $config['domain']);
        if (!$this->hasFlag($args, 'no-build') && !$this->buildAssets($project, $config, false)) {
            return 1;
        }
        $dir = $project . '/deploy/package';
        if (is_dir($dir)) {
            BuildBinary::removeTree($dir);
        }
        @mkdir($dir, 0700, true);
        $count = $this->createReleaseTarball($project, $dir . '/release.tar.gz');
        if ($count < 0) {
            $this->error($this->t('No se pudo crear el paquete de release.', 'Could not build release tarball.'));
            return 1;
        }
        foreach ($this->setupFiles($config) as $file) {
            copy($file, $dir . '/' . basename($file));
        }
        $here = 'STAGING="$(cd "$(dirname "$0")" && pwd)"' . "\n";
        $this->writeLf($dir . '/install.sh', "#!/usr/bin/env bash\n# LilaPHP: installs this release on the server. Run it with: sudo bash install.sh\n"
            . 'if [ "$(id -u)" -ne 0 ]; then exec sudo bash "$0" "$@"; fi' . "\n"
            . $here . 'bash "$STAGING/setup.sh" || exit 1' . "\n"
            . $this->activationScript($config, gmdate('YmdHis'), $this->hasFlag($args, 'allow-vulnerable-php'), $here));

        $size = round((@filesize($dir . '/release.tar.gz') ?: 0) / 1024, 1);
        $this->success("deploy/package ({$count} " . $this->t('archivos', 'files') . ", {$size} KB)");
        $this->line();
        $this->info($this->t('Subí la carpeta deploy/package al servidor (scp, SFTP, panel...) y ejecutá ahí:', 'Upload the deploy/package folder to the server (scp, SFTP, panel...) and run there:'));
        $this->line('  sudo bash package/install.sh');
        $this->warning($this->t('Tiene las claves de producción (.env.production): borrala de tu PC y del servidor cuando termines.', 'It holds the production secrets (.env.production): delete it from your PC and the server when done.'));
        return 0;
    }

    // ------------------------------------------------------------------
    // deploy:init
    // ------------------------------------------------------------------

    /**
     * `deploy:init`: writes deploy/config.json and the server files.
     *
     * @param array $args
     * @return int
     */
    protected function init(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $project = Config::$DIR_PROJECT;
        $deployDir = $project . '/deploy';

        $this->banner($this->t('Asistente de deploy remoto (VPS)', 'Remote VPS deploy wizard'));

        $this->manual = $this->manual || $this->hasFlag($args, 'no-ssh');
        $previous = is_file($deployDir . '/config.json') ? $this->loadConfig(true) : null;
        if (is_file($deployDir . '/config.json') && !$force && !$this->confirm(
            $this->t('deploy/config.json ya existe. ¿Actualizarlo? (sus valores quedan por defecto)', 'deploy/config.json already exists. Update it? (its values are the defaults)'),
            false
        )) {
            $this->info($this->t('Sin cambios. Para regenerar los archivos: deploy:init --force', 'No changes. To regenerate the files: deploy:init --force'));
            return 0;
        }

        $domain = $this->askDomain($args, (string) ($previous['domain'] ?? ''));
        if ($domain === null) {
            return 1;
        }
        [$ssh, $sshPort] = $this->manual ? ['', 22] : $this->askSshPort(
            trim($this->ask($this->t('Destino SSH (usuario@host)', 'SSH target (user@host)'), (string) ($this->option($args, 'ssh') ?: ($previous['ssh'] ?? '')))),
            $args,
            (int) ($previous['ssh_port'] ?? 22)
        );
        if ($ssh === '' && !$this->manual) {
            $this->error($this->t('Falta el destino SSH: --ssh=usuario@host (o --no-ssh para preparar un paquete)', 'Missing SSH target: --ssh=user@host (or --no-ssh to prepare a package)'));
            return 1;
        }
        $sshKey = (string) ($this->option($args, 'ssh-key') ?: ($previous['ssh_key'] ?? ''));

        $this->upgradePhp = $this->hasFlag($args, 'upgrade-php');
        $probe = $this->manual || $this->hasFlag($args, 'no-probe') ? self::NO_PROBE : $this->probeRemote($ssh, $sshPort, $sshKey);
        if ($probe['vulnerable'] !== [] && !$this->upgradePhp && !$this->hasFlag($args, 'allow-vulnerable-php')) {
            $this->upgradePhp = $this->confirm($this->t('¿Actualizar los paquetes de PHP del VPS antes de publicar?', 'Update the PHP packages of the VPS before publishing?'), true);
        }
        $config = $this->buildConfig($args, $domain, $ssh, $sshPort, $sshKey, $probe, $previous, $this->hasFlag($args, 'advanced'));
        $this->summary($config);
        if ($probe['ram_mb'] > 0) {
            $this->info(in_array($config['remote_dir'], $probe['apps'], true)
                ? $this->t("Este proyecto ya está publicado en {$config['remote_dir']}: se actualiza.", "This project is already published in {$config['remote_dir']}: it will be updated.")
                : $this->t("Es el primer deploy de este proyecto en el VPS: se crea {$config['remote_dir']}.", "First deploy of this project on the VPS: {$config['remote_dir']} will be created."));
        }
        if (!$this->hasFlag($args, 'advanced') && !$this->confirm($this->t('¿Usar esta configuración? (n = configurar PHP-FPM, Nginx, HTTPS, etc.)', 'Use this configuration? (n = configure PHP-FPM, Nginx, HTTPS, etc.)'), true)) {
            $config = $this->buildConfig($args, $domain, $ssh, $sshPort, $sshKey, $probe, $previous, true);
            $this->summary($config);
        }

        @mkdir($deployDir, 0775, true);
        $this->writeGenerated($deployDir . '/config.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->writeEnvProduction($config, $deployDir . '/.env.production');
        foreach ($this->generatedFiles($config) as $name => $content) {
            $this->writeGenerated("{$deployDir}/{$name}", $content);
        }

        if ($this->publishing) {
            return 0;
        }
        $this->line();
        $this->info($this->t('Para publicar (la primera vez también prepara el VPS):', 'To publish (the first time it also provisions the VPS):'));
        $this->line('  php cli.php deploy');

        return 0;
    }

    /**
     * Everything has a default: only `--advanced` (or answering "n" to the summary) asks one by one.
     *
     * @param array $args
     * @param string $domain
     * @param string $ssh
     * @param int $sshPort
     * @param string $sshKey
     * @param array<string, mixed> $probe
     * @param array<string, mixed>|null $previous
     * @param bool $advanced
     * @return array<string, mixed>
     */
    private function buildConfig(array $args, string $domain, string $ssh, int $sshPort, string $sshKey, array $probe, ?array $previous, bool $advanced): array
    {
        $project = Config::$DIR_PROJECT;
        $prev = static fn (string $key, mixed $default): mixed => $previous[$key] ?? $default;
        $ask = fn (string $question, string $default): string => $advanced ? trim($this->ask($question, $default)) : $default;
        $yes = fn (string $question, bool $default): bool => $advanced ? $this->confirm($question, $default) : $default;

        $slug = $this->slug(Config::$APP_NAME !== 'LilaPHP' ? Config::$APP_NAME : basename($project));
        $service = $this->slug((string) ($this->option($args, 'service') ?: $ask($this->t('Nombre del servicio', 'Service name'), (string) $prev('service', $slug))));

        $runtimes = [
            'php-fpm' => $this->t('PHP-FPM (pool propio, ~0 MB en reposo) [recomendado]', 'PHP-FPM (own pool, ~0 MB idle) [recommended]'),
            'frankenphp' => $this->t('FrankenPHP (servicio systemd dedicado, worker mode opcional)', 'FrankenPHP (dedicated systemd service, optional worker mode)'),
        ];
        $runtime = (string) $this->option($args, 'runtime');
        if (!isset($runtimes[$runtime])) {
            $runtime = (string) $prev('runtime', 'php-fpm');
            $runtime = $advanced ? $this->choice($this->t('Runtime PHP en el VPS', 'PHP runtime on the VPS'), $runtimes, $runtime) : $runtime;
        }

        $port = (int) $prev('port', (int) ($this->option($args, 'port') ?: (Config::$PORT ?: 8000)));
        $threads = (int) $prev('threads', 2);
        $workerMode = (bool) $prev('worker_mode', false);
        $phpVersion = (string) ($this->option($args, 'php-version') ?: $prev('php_version', $probe['fpm_versions'][0] ?? ($probe['fpm_candidate'] ?: 'auto')));
        if ($runtime === 'frankenphp') {
            $port = max(1024, (int) $ask($this->t('Puerto interno (127.0.0.1)', 'Internal port (127.0.0.1)'), (string) ($this->option($args, 'port') ?: $port)));
            $threads = max(1, (int) $ask($this->t('Hilos FrankenPHP', 'FrankenPHP threads'), (string) $threads));
            $workerMode = $yes($this->t('¿Activar worker mode de FrankenPHP?', 'Enable FrankenPHP worker mode?'), $workerMode);
        } else {
            $phpVersion = $ask($this->t('Versión de PHP-FPM (auto = la mejor del VPS)', 'PHP-FPM version (auto = best on the VPS)'), $phpVersion);
        }
        if (preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
            $phpVersion = 'auto';
        }

        $others = ServerScripts::otherChildren((string) $probe['pools'], $service);
        $pool = [
            'pm' => (string) $prev('pm', 'ondemand'),
            'max_children' => (int) $prev('max_children', ServerScripts::maxChildren((int) $probe['ram_mb'], $others)),
            'idle_timeout' => (int) $prev('idle_timeout', 10),
            'max_requests' => (int) $prev('max_requests', 500),
            'memory_mb' => (int) $prev('memory_mb', 128),
        ];
        if ($runtime === 'php-fpm') {
            foreach (['max-children' => 'max_children', 'memory-mb' => 'memory_mb', 'pm' => 'pm'] as $flag => $key) {
                $pool[$key] = $this->option($args, $flag) ?: $pool[$key];
            }
            if ($advanced) {
                $pool = $this->askPool($pool);
            }
        }
        $root = $previous === null && in_array("/opt/{$service}", $probe['apps'], true) ? "/opt/{$service}" : "/var/www/{$service}";
        $workerman = is_dir($project . '/vendor/workerman/workerman');
        $websocket = $yes($this->t('¿Publicar el servidor WebSocket (ws:serve) en /ws?', 'Publish the WebSocket server (ws:serve) at /ws?'), ($this->hasFlag($args, 'websocket') || (bool) $prev('websocket', $workerman)) && !$this->hasFlag($args, 'no-websocket'));
        if ($websocket && !$workerman) {
            $this->warning($this->t('El WebSocket necesita: composer require workerman/workerman', 'The WebSocket server needs: composer require workerman/workerman'));
        }

        $isApex = substr_count($domain, '.') === 1;
        $isLocal = (bool) preg_match('/\.(test|local|localhost|internal)$/i', $domain);
        $nginx = !$this->hasFlag($args, 'no-nginx') && $yes($this->t('¿Configurar sitio Nginx?', 'Configure Nginx site?'), (bool) $prev('nginx', true));
        $certbot = $nginx && !$this->hasFlag($args, 'no-certbot')
            && $yes($this->t('¿HTTPS con Certbot?', 'HTTPS with Certbot?'), $this->hasFlag($args, 'certbot') || (bool) $prev('certbot', !$isLocal));

        return [
            'app_name' => Config::$APP_NAME,
            'service' => $service,
            'domain' => $domain,
            'with_www' => $isApex && $yes($this->t("¿Servir también www.{$domain}?", "Also serve www.{$domain}?"), !$this->hasFlag($args, 'no-www') && (bool) $prev('with_www', true)),
            'ssh' => $ssh,
            'ssh_port' => $sshPort,
            'ssh_key' => $advanced && $sshKey === ''
                ? $ask($this->t('Llave privada SSH (opcional, Enter = default ~/.ssh)', 'SSH private key path (optional, Enter = default ~/.ssh)'), '')
                : $sshKey,
            // Git Bash (MSYS) rewrites `--path=/var/www/x` into `C:/Program Files/Git/var/www/x`: undo it.
            'remote_dir' => rtrim($ask($this->t('Carpeta en el VPS', 'Remote directory on VPS'), (string) preg_replace('#^[A-Za-z]:/.*?/Git(?=/)#', '', (string) ($this->option($args, 'path') ?: $prev('remote_dir', $root)))), '/'),
            'user' => $ask($this->t('Usuario Linux de la app', 'Linux user for the app'), (string) ($this->option($args, 'user') ?: $prev('user', ServerScripts::appUser($service)))),
            'runtime' => $runtime,
            'frankenphp_bin' => $probe['frankenphp'] ?: (string) $prev('frankenphp_bin', '/usr/local/bin/frankenphp'),
            'port' => $port,
            'threads' => $threads,
            'worker_mode' => $workerMode,
            'php_version' => $phpVersion,
            'allow_ppa' => $this->hasFlag($args, 'ppa') || (bool) $prev('allow_ppa', false),
            'pm' => in_array($pool['pm'], ['dynamic', 'static'], true) ? $pool['pm'] : 'ondemand',
            'max_children' => max(1, (int) $pool['max_children']),
            'idle_timeout' => max(1, (int) $pool['idle_timeout']),
            'max_requests' => max(0, (int) $pool['max_requests']),
            'memory_mb' => max(32, (int) $pool['memory_mb']),
            'upload_mb' => max(1, (int) $ask($this->t('Tamaño máximo de subida (MB)', 'Max upload size (MB)'), (string) ($this->option($args, 'upload-mb') ?: $prev('upload_mb', 25)))),
            'db_type' => $this->productionDbType(),
            'redis' => $this->usesRedis(),
            'db_setup' => (bool) $prev('db_setup', false),
            'websocket' => $websocket,
            'ws_port' => (int) $prev('ws_port', $probe['ws_port'] ?: 8001),
            'nginx' => $nginx,
            'certbot' => $certbot,
            'email' => $certbot ? $ask($this->t('Email para Let\'s Encrypt', 'Email for Let\'s Encrypt'), (string) ($this->option($args, 'email') ?: ($prev('email', '') ?: "admin@{$domain}"))) : '',
            'worker' => $yes($this->t('¿Worker de tareas en segundo plano (task:work)?', 'Background job worker (task:work)?'), $this->hasFlag($args, 'worker') || (bool) $prev('worker', (glob(Config::$DIR_APP . '/jobs/*.php') ?: []) !== [])),
            'backup' => $yes($this->t('¿Backup diario de la base (14 copias)?', 'Daily database backup (keep 14)?'), !$this->hasFlag($args, 'no-backup') && (bool) $prev('backup', Config::$DB_TYPE !== 'pgsql')),
            'health_path' => (string) $prev('health_path', '/'),
            'build_css' => $yes($this->t('¿Compilar CSS Tailwind antes de subir (`css:build`)?', 'Build Tailwind CSS before pushing (`css:build`)?'), (bool) $prev('build_css', is_file($project . '/bin/tailwindcss') || is_file($project . '/bin/tailwindcss.exe'))),
            'keep_releases' => max(2, (int) $ask($this->t('Releases a conservar en el VPS', 'Releases to keep on VPS'), (string) $prev('keep_releases', 5))),
        ];
    }

    /**
     * Questions about the PHP-FPM pool of this app.
     *
     * @param array{pm: string, max_children: int|string, idle_timeout: int, max_requests: int, memory_mb: int|string} $pool Defaults.
     * @return array<string, int|string>
     */
    private function askPool(array $pool): array
    {
        $pool['pm'] = $this->choice($this->t('Procesos PHP-FPM de esta app', 'PHP-FPM processes of this app'), [
            'ondemand' => $this->t('ondemand: se crean con las visitas, ~0 MB en reposo (VPS chica o varias apps)', 'ondemand: created with the visits, ~0 MB while idle (small VPS or several apps)'),
            'dynamic' => $this->t('dynamic: siempre hay algunos listos (tráfico constante)', 'dynamic: some are always ready (steady traffic)'),
            'static' => $this->t('static: cantidad fija (servidor solo para esta app)', 'static: fixed number (server dedicated to this app)'),
        ], (string) $pool['pm']);
        $pool['max_children'] = (int) $this->ask($this->t('Procesos máximos, pm.max_children (según la RAM)', 'Max processes, pm.max_children (from RAM)'), (string) $pool['max_children']);
        if ($pool['pm'] === 'ondemand') {
            $pool['idle_timeout'] = (int) $this->ask($this->t('Segundos sin uso antes de cerrar un proceso', 'Idle seconds before closing a process'), (string) $pool['idle_timeout']);
        }
        $pool['max_requests'] = (int) $this->ask($this->t('Peticiones por proceso antes de reciclarlo (pm.max_requests)', 'Requests per process before recycling it (pm.max_requests)'), (string) $pool['max_requests']);
        $pool['memory_mb'] = (int) $this->ask($this->t('Memoria máxima por petición en MB (memory_limit)', 'Max memory per request in MB (memory_limit)'), (string) $pool['memory_mb']);
        return $pool;
    }

    /**
     * DB_TYPE of production: deploy/.env.production, the database that server:setup created, or the one of the project.
     *
     * @return string
     */
    private function productionDbType(): string
    {
        foreach (['.env.production', '.env.database'] as $name) {
            $file = Config::$DIR_PROJECT . "/deploy/{$name}";
            $type = is_file($file) ? (string) (Config::parseEnvFile($file)['DB_TYPE'] ?? '') : '';
            if (in_array($type, ['sqlite', 'mysql', 'pgsql'], true)) {
                return $type;
            }
        }
        return Config::$DB_TYPE;
    }

    /**
     * The project uses Redis for the cache or the queue.
     *
     * @return bool
     */
    protected function usesRedis(): bool
    {
        return in_array('redis', [strtolower((string) Config::get('CACHE_DRIVER', '')), strtolower((string) Config::get('QUEUE_DRIVER', ''))], true);
    }

    /** @param array<string, mixed> $c */
    private function summary(array $c): void
    {
        $on = fn (mixed $v): string => $v ? $this->t('sí', 'yes') : 'no';
        $rows = [
            $this->t('Dominio', 'Domain') => $c['domain'] . ($c['with_www'] ? " + www.{$c['domain']}" : ''),
            'VPS' => ($c['ssh'] !== '' ? "{$c['ssh']}:{$c['ssh_port']} → " : '') . $c['remote_dir'],
            'Runtime' => $c['runtime'] === 'php-fpm'
                ? "PHP-FPM {$c['php_version']} (pm={$c['pm']}, max_children={$c['max_children']}, {$c['memory_mb']} MB, " . $this->t('subidas', 'uploads') . " {$c['upload_mb']} MB)"
                : "FrankenPHP 127.0.0.1:{$c['port']} ({$c['threads']} threads)",
            $this->t('Usuario', 'User') => $c['user'],
            $this->t('Base', 'Database') => $c['db_type'] . ' · ' . $this->t('Caché', 'Cache') . ' ' . ($c['redis'] ? 'Redis' : 'APCu') . ($c['websocket'] ? " · WebSocket 127.0.0.1:{$c['ws_port']}" : ''),
            'Nginx' => $on($c['nginx']) . ' · HTTPS ' . $on($c['certbot']),
            'Worker' => $on($c['worker']) . ' · Backup ' . $on($c['backup']),
        ];
        $this->line();
        foreach ($rows as $label => $value) {
            $this->line('  • ' . $label . str_repeat(' ', max(1, 10 - mb_strlen($label))) . $value);
        }
        $this->line();
    }

    /**
     * Files the user may customize (deploy:push never regenerates the existing ones).
     *
     * @param array<string, mixed> $c
     * @return array<string, string>
     */
    private function generatedFiles(array $c): array
    {
        $dataDir = "{$c['remote_dir']}/shared/storage";
        $current = "{$c['remote_dir']}/current";
        $files = [];
        if (!$c['websocket']) {
            unset($c['ws_port']);
        }
        if ($c['nginx']) {
            $files['nginx.conf'] = ServerScripts::nginxSite($c + ['public' => "{$current}/public"]);
        }
        if ($c['runtime'] === 'frankenphp') {
            $files['Caddyfile'] = $this->caddyfile($c);
            $files["{$c['service']}.service"] = $this->serviceUnit($c);
        } else {
            $files["{$c['service']}-fpm.conf"] = ServerScripts::fpmPool($c + ['data_dir' => $dataDir]);
        }
        if ($c['worker']) {
            $files["{$c['service']}-worker.service"] = ServerScripts::workerUnit($c['service'], $c['user'], $c['user'], $current, '@PHP@', $dataDir);
        }
        if ($c['websocket']) {
            $files["{$c['service']}-ws.service"] = ServerScripts::wsUnit($c['service'], $c['user'], $c['user'], $current, '@PHP@', (int) $c['ws_port'], $dataDir);
        }
        if ($c['backup']) {
            $files["{$c['service']}-backup.service"] = ServerScripts::backupService($c['service'], $c['user'], $current, '@PHP@', $dataDir);
            $files["{$c['service']}-backup.timer"] = ServerScripts::backupTimer($c['service']);
        }
        return $files;
    }

    /**
     * Writes a generated file keeping the previous one in .bak when it changes.
     *
     * @param string $path
     * @param string $content
     */
    private function writeGenerated(string $path, string $content): void
    {
        $old = is_file($path) ? (string) file_get_contents($path) : null;
        $changed = $old !== null && $old !== str_replace("\r\n", "\n", $content);
        if ($changed) {
            file_put_contents($path . '.bak', $old);
        }
        $this->writeLf($path, $content);
        $this->success('deploy/' . basename($path) . ($changed ? $this->t(' (anterior en .bak)', ' (previous one in .bak)') : ''));
    }

    /**
     * @param array<string, mixed> $c
     * @param string $path
     */
    private function writeEnvProduction(array $c, string $path): void
    {
        if (is_file($path)) {
            $this->info('deploy/.env.production ' . $this->t('ya existe (se mantiene).', 'already exists (kept).'));
            return;
        }
        $content = $this->envProduction($c);
        $this->writeLf($path, $content);
        @chmod($path, 0600);
        // Database already created by server:setup.
        $database = dirname($path) . '/.env.database';
        if (is_file($database)) {
            $this->setEnvValues($path, array_map('strval', Config::parseEnvFile($database)));
            unlink($database);
            $content = (string) file_get_contents($path);
        }
        $this->success('deploy/.env.production');

        if ($c['db_type'] !== 'sqlite' && !$this->publishing && preg_match('/^DB_PASSWORD=./m', $content) !== 1) {
            $this->warning($this->t(
                "Falta DB_PASSWORD en deploy/.env.production: completala si la base {$c['db_type']} ya existe, o dejala vacía y `deploy` ofrece instalarla y crearla en el VPS.",
                "DB_PASSWORD is missing in deploy/.env.production: fill it in if the {$c['db_type']} database already exists, or leave it empty and `deploy` offers to install and create it on the VPS."
            ));
        }
        // Names only: local values are usually not the production ones.
        $local = is_file(Config::envFile()) ? (string) file_get_contents(Config::envFile()) : '';
        preg_match_all('/^([A-Z][A-Z0-9_]*)[ \t]*=[ \t]*[^\s#]/m', $local, $mLocal);
        preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $content, $mProd);
        $missing = array_diff($mLocal[1], $mProd[1], ['DATA_DIR', 'APP_MODE', 'DB_FILE', 'LILA_AUTO_MIGRATE']);
        // Untouched defaults are not worth a warning.
        $defaults = Config::parseEnvFile(Config::$DIR_PACKAGE . '/.env_example');
        $missing = array_filter($missing, static fn (string $k): bool => !array_key_exists($k, $defaults) || (string) $defaults[$k] !== (string) Config::get($k, ''));
        if ($missing !== []) {
            $this->info($this->t('En tu .env hay variables que no pasé a producción: ', 'Your .env has variables not copied to production: ') . implode(', ', $missing));
        }
    }

    // ------------------------------------------------------------------
    // deploy:push
    // ------------------------------------------------------------------

    /**
     * `deploy:push`: uploads a release and activates it.
     *
     * @param array $args
     * @return int
     */
    private function push(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $dryRun = $this->hasFlag($args, 'dry-run');
        $noBuild = $this->hasFlag($args, 'no-build');
        $this->upgradePhp = $this->upgradePhp || $this->hasFlag($args, 'upgrade-php');
        $project = Config::$DIR_PROJECT;

        $config = $this->loadConfig();
        if ($config === null) {
            return 1;
        }

        $this->banner($this->t('Deploy remoto → ', 'Remote deploy → ') . $config['domain']);

        if (!$noBuild && !$this->buildAssets($project, $config, $dryRun)) {
            return 1;
        }

        // Packages left by a deploy that was interrupted.
        array_map('unlink', glob($project . '/deploy/release-*.tar*') ?: []);

        $ts = gmdate('YmdHis');
        $tarPath = $project . "/deploy/release-{$ts}.tar.gz";
        $this->info($this->t('Empaquetando release...', 'Packaging release...'));
        $fileCount = $this->createReleaseTarball($project, $tarPath);
        if ($fileCount < 0) {
            $this->error($this->t('No se pudo crear el paquete de release.', 'Could not build release tarball.'));
            return 1;
        }

        try {
            $sizeKb = round((@filesize($tarPath) ?: 0) / 1024, 1);
            $this->success("release-{$ts}.tar.gz ({$fileCount} " . $this->t('archivos', 'files') . ", {$sizeKb} KB)");
            $target = "{$config['ssh']}:{$config['ssh_port']}";

            if ($dryRun) {
                $this->line();
                $this->info("[dry-run] scp release-{$ts}.tar.gz → {$target} (~/.lila-deploy/{$config['service']}/)");
                $this->info('[dry-run] ' . $this->t('primera vez o --setup: ', 'first time or --setup: ') . 'bash setup.sh (' . implode(', ', array_keys($this->generatedFiles($config))) . ')');
                $this->info("[dry-run] {$config['remote_dir']}: extract → link .env & storage → backup → migrate → optimize → switch current → reload → health check");
                return 0;
            }
            if (!$this->assumeYes && $this->interactive()) {
                $this->line("  • VPS      {$target} ({$config['remote_dir']})");
                $this->line("  • Runtime  {$config['runtime']}");
                if (!$this->confirm($this->t('¿Continuar con la subida y activación?', 'Proceed with upload and activation?'), true)) {
                    $this->info($this->t('Deploy cancelado.', 'Deploy cancelled.'));
                    return 0;
                }
            }

            $state = $this->ssh($config, $this->prepareScript($config));
            if ($state === self::SSH_NO_SUDO) {
                $this->error($this->t(
                    'El usuario SSH no es root ni tiene sudo sin contraseña. Conectate como root o agregá en el VPS (visudo): <usuario> ALL=(ALL) NOPASSWD:ALL',
                    'The SSH user is neither root nor has passwordless sudo. Connect as root or add on the VPS (visudo): <user> ALL=(ALL) NOPASSWD:ALL'
                ));
                return 1;
            }
            if (!in_array($state, [self::SSH_READY, self::SSH_NEEDS_SETUP], true)) {
                $this->error($this->t('Falló la conexión SSH al VPS.', 'SSH connection to VPS failed.'));
                return 1;
            }
            $withSetup = $this->hasFlag($args, 'setup') || $state === self::SSH_NEEDS_SETUP;

            $this->info($this->t('Subiendo por SCP...', 'Uploading via SCP...'));
            $release = $project . '/deploy/release.tar.gz';
            @rename($tarPath, $release);
            $tarPath = $release;
            $uploads = [$release, ...($withSetup ? $this->setupFiles($config) : [])];
            if ($this->scpUpload($uploads, $config) !== 0) {
                $this->error($this->t('Falló la subida SCP.', 'SCP upload failed.'));
                return 1;
            }

            $this->info($withSetup
                ? $this->t('Preparando el VPS y activando la release...', 'Provisioning the VPS and activating the release...')
                : $this->t('Activando release en el VPS...', 'Activating release on VPS...'));
            $allow = $this->hasFlag($args, 'allow-vulnerable-php');
            $script = ($withSetup ? $this->stagingVar($config) . ($allow ? 'ALLOW_VULNERABLE=1 ' : '') . "bash \"\$STAGING/setup.sh\" || exit 1\n" : '')
                . $this->activationScript($config, $ts, $allow);
            if ($this->ssh($config, $script, true) !== 0) {
                $this->error($this->t('El deploy no se completó: mirá el motivo arriba.', 'The deploy did not complete: see the reason above.'));
                return 1;
            }

            $this->success('🚀 ' . $this->t('Deploy completado: ', 'Deploy complete: ') . $config['domain']);
            if (!$withSetup) {
                $this->line('  ' . $this->t('El servidor (PHP, Nginx, HTTPS) quedó como estaba. Para volver a prepararlo: deploy --setup', 'The server (PHP, Nginx, HTTPS) was left as it was. To prepare it again: deploy --setup'));
            }
            return 0;
        } finally {
            @unlink($tarPath);
        }
    }

    /**
     * @param string $project
     * @param array<string, mixed> $config
     * @param bool $dryRun
     * @return bool
     */
    private function buildAssets(string $project, array $config, bool $dryRun): bool
    {
        if (!empty($config['build_css'])) {
            if ($dryRun) {
                $this->info('[dry-run] css:build');
            } elseif (is_file($project . '/bin/tailwindcss.exe') || is_file($project . '/bin/tailwindcss') || $this->which('tailwindcss') !== null) {
                $this->info($this->t('Compilando CSS Tailwind...', 'Building Tailwind CSS...'));
                (new CssBuild())->run(['--yes']);
            }
        }
        if (is_file($project . '/package.json')) {
            if ($dryRun) {
                $this->info('[dry-run] npm run build');
            } elseif ($this->which('npm') !== null) {
                $this->info($this->t('Compilando frontend (npm run build)...', 'Building frontend (npm run build)...'));
                if ($this->execShell('cd ' . escapeshellarg($project) . ' && npm run build') !== 0) {
                    $this->error($this->t('npm run build falló.', 'npm run build failed.'));
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Local paths needed by setup.sh. It is framework logic, so it is always regenerated (a `composer update`
     * takes effect); the other files may be customized: only the missing ones are created.
     *
     * @param array<string, mixed> $config
     * @return array<int, string>
     */
    private function setupFiles(array $config): array
    {
        $dir = Config::$DIR_PROJECT . '/deploy';
        $this->writeLf($dir . '/setup.sh', $this->setupScript($config));
        $paths = [$dir . '/setup.sh'];
        foreach ($this->generatedFiles($config) as $name => $content) {
            if (!is_file("{$dir}/{$name}")) {
                $this->writeLf("{$dir}/{$name}", $content);
            } elseif (str_ends_with($name, '-fpm.conf') && !str_contains((string) file_get_contents("{$dir}/{$name}"), 'upload_max_filesize')) {
                $this->warning("deploy/{$name}: " . $this->t(
                    'es de una versión anterior y PHP limita las subidas a 2 MB. Regeneralo con deploy:init --force (guarda .bak).',
                    'comes from an older version and PHP caps uploads at 2 MB. Regenerate it with deploy:init --force (keeps a .bak).'
                ));
            }
            $paths[] = "{$dir}/{$name}";
        }
        $this->warnUploadLimits("{$dir}/nginx.conf", "{$dir}/{$config['service']}-fpm.conf");
        if (is_file($dir . '/.env.production')) {
            $paths[] = $dir . '/.env.production';
        }
        return $paths;
    }

    /**
     * Warns when an edited Nginx site and the PHP-FPM pool allow uploads of different sizes.
     *
     * @param string $site File of the Nginx site.
     * @param string $pool File of the pool.
     * @return void
     */
    private function warnUploadLimits(string $site, string $pool): void
    {
        $diff = is_file($site) && is_file($pool) ? ServerScripts::uploadMismatch((string) file_get_contents($site), (string) file_get_contents($pool)) : null;
        if ($diff === null) {
            return;
        }
        $files = 'deploy/' . basename($site) . ' (client_max_body_size) · deploy/' . basename($pool) . ' (upload_max_filesize, post_max_size)';
        $this->warning($diff['blocks'] === 'nginx'
            ? $this->t(
                "Límites de subida distintos: PHP acepta archivos de {$diff['php']}, pero Nginx rechaza (413) lo que pase de {$diff['nginx']}. Igualalos en {$files}.",
                "Different upload limits: PHP accepts files of {$diff['php']}, but Nginx rejects (413) anything over {$diff['nginx']}. Match them in {$files}."
            )
            : $this->t(
                'Límites de subida distintos: Nginx deja pasar ' . ($diff['nginx'] === '0' ? 'cualquier tamaño' : $diff['nginx']) . ", pero PHP descarta los envíos de más de {$diff['php']}. Igualalos en {$files}.",
                'Different upload limits: Nginx lets through ' . ($diff['nginx'] === '0' ? 'any size' : $diff['nginx']) . ", but PHP discards requests over {$diff['php']}. Match them in {$files}."
            ));
    }

    // ------------------------------------------------------------------
    // deploy:rollback
    // ------------------------------------------------------------------

    /**
     * `deploy:rollback`: returns to the previous healthy release.
     *
     * @param array $args
     * @return int
     */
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

        if ($this->ssh($config, $script, true) !== 0) {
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
     * @return string
     */
    private function envProduction(array $c): string
    {
        $scheme = $c['certbot'] ? 'https://' : 'http://';
        $value = static fn (string $v): string => preg_match('/[\s#"\']/', $v) === 1 ? '"' . str_replace('"', '\"', $v) . '"' : $v;
        $env = [
            'APP_NAME' => $value((string) $c['app_name']),
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $scheme . $c['domain'],
            'APP_LANG' => Config::$APP_LANG,
            'APP_TIMEZONE' => (string) Config::get('APP_TIMEZONE', 'UTC'),
            'HOST' => '127.0.0.1',
            'PORT' => (string) $c['port'],
            'SERVICE_NAME' => (string) $c['service'],
            'APP_KEY' => KeyGen::newKey(),
            'DB_TYPE' => Config::$DB_TYPE,
        ];
        // Same engine as the project; the password is never copied from the local .env.
        $env += Config::$DB_TYPE === 'sqlite' ? ['DB_FILE' => 'storage/database/app.sqlite'] : [
            'DB_HOST' => $value(Config::$DB_HOST),
            'DB_PORT' => (string) Config::$DB_PORT,
            'DB_NAME' => $value(Config::$DB_NAME),
            'DB_USER' => $value(Config::$DB_USER),
            'DB_PASSWORD' => '',
        ];
        // auto: APCu (RAM shared by the pool) and files when it is missing.
        $redis = static fn (string $key): bool => strtolower((string) Config::get($key, '')) === 'redis';
        $env += [
            'CACHE_DRIVER' => $redis('CACHE_DRIVER') ? 'redis' : 'auto',
            'QUEUE_DRIVER' => $redis('QUEUE_DRIVER') ? 'redis' : 'database',
            'LOG_ENABLED' => 'true',
        ];
        if (!empty($c['redis'])) {
            $env += ['REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => '6379'];
        }
        if (!empty($c['websocket'])) {
            $env += ['WS_PORT' => (string) $c['ws_port']];
        }
        foreach (['UI_FRAMEWORK', 'UI_THEME', 'UI_ACCENT', 'UI_ICONS'] as $key) {
            $current = (string) Config::get($key, '');
            if ($current !== '') {
                $env[$key] = $value($current);
            }
        }
        $out = '';
        foreach ($env as $key => $v) {
            $out .= "{$key}={$v}\n";
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $c
     * @return string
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
     * @return string
     */
    private function serviceUnit(array $c): string
    {
        $frankenBin = (string) ($c['frankenphp_bin'] ?? '/usr/local/bin/frankenphp');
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
ExecStart={$frankenBin} run --config {$c['remote_dir']}/shared/Caddyfile --adapter caddyfile
Restart=always
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target

UNIT;
    }

    /**
     * Quoted values + helpers shared by the scripts that run on the VPS as root.
     *
     * @param array<string, mixed> $c
     * @return string
     */
    private function scriptHead(array $c): string
    {
        return "set -euo pipefail\numask 022\n" . ServerScripts::vars([
            'SERVICE' => $c['service'],
            'DOMAIN' => $c['domain'],
            'REMOTE_DIR' => $c['remote_dir'],
            'DATA_DIR' => "{$c['remote_dir']}/shared/storage",
            'STATE_DIR' => "{$c['remote_dir']}/shared",
            'APP_USER' => $c['user'],
            'RUNTIME' => $c['runtime'],
            'PORT' => (int) $c['port'],
            'PHP_VER' => $c['php_version'],
            'ALLOW_PPA' => (bool) $c['allow_ppa'],
            'DB_TYPE' => $c['db_type'],
            'REDIS' => (bool) $c['redis'],
            'WS_PORT' => $c['websocket'] ? (int) $c['ws_port'] : 0,
            'NGINX' => (bool) $c['nginx'],
            'NGINX_FILE' => 'nginx.conf',
            'CERTBOT' => (bool) $c['certbot'],
            'CERTBOT_ARGS' => '-m ' . preg_replace('/[^A-Za-z0-9.@_+-]/', '', (string) $c['email']) . " -d {$c['domain']}" . ($c['with_www'] ? " -d www.{$c['domain']}" : ''),
            'HEALTH_PATH' => $c['health_path'],
        ]) . "\n";
    }

    /**
     * Upload folder: private, inside the SSH user's home, so it also works without being root.
     *
     * @param array<string, mixed> $c
     * @return string
     */
    private function stagingVar(array $c): string
    {
        return 'STAGING="$(getent passwd "${SUDO_USER:-$(id -un)}" | cut -d: -f6)/.lila-deploy/' . $c['service'] . "\"\n";
    }

    /**
     * Runs as the SSH user: checks sudo, creates the upload folder and reports if the VPS needs setup.
     *
     * @param array<string, mixed> $c
     * @return string
     */
    private function prepareScript(array $c): string
    {
        return ServerScripts::vars(['SERVICE' => $c['service'], 'REMOTE_DIR' => $c['remote_dir'], 'RUNTIME' => $c['runtime']])
            . 'NO_SUDO=' . self::SSH_NO_SUDO . "\nNEEDS_SETUP=" . self::SSH_NEEDS_SETUP . "\n"
            . <<<'BASH'
if [ "$(id -u)" -ne 0 ] && ! sudo -n true 2>/dev/null; then exit "$NO_SUDO"; fi
umask 077
mkdir -p "$HOME/.lila-deploy/$SERVICE" || exit 1
# Missing after deploy:remove or when the runtime changed in config.json.
if [ "$RUNTIME" = "frankenphp" ]; then
  [ -f "/etc/systemd/system/$SERVICE.service" ] || exit "$NEEDS_SETUP"
else
  ls /etc/php/*/fpm/pool.d/"$SERVICE.conf" >/dev/null 2>&1 || exit "$NEEDS_SETUP"
fi
# Until a release is live the setup runs again: .env.production may have been completed after a failed attempt.
[ -f "$REMOTE_DIR/current/public/index.php" ] || exit "$NEEDS_SETUP"
BASH;
    }

    /**
     * @param array<string, mixed> $c
     * @return string
     */
    private function setupScript(array $c): string
    {
        return "#!/usr/bin/env bash\n# LilaPHP: prepares the VPS for this app (safe to repeat). Regenerated by deploy:push --setup.\n"
            . 'if [ "$(id -u)" -ne 0 ]; then exec sudo bash "$0" "$@"; fi' . "\n"
            . $this->scriptHead($c)
            . 'STAGING="$(cd "$(dirname "$0")" && pwd)"' . "\n"
            . 'ENV_FILE="$REMOTE_DIR/shared/.env"' . "\n"
            . ServerScripts::vars(['UPGRADE_PHP' => $this->upgradePhp])
            . ServerScripts::phpVars(ServerScripts::extensions((string) $c['db_type'], (bool) $c['redis'], Config::$DIR_PROJECT))
            . ServerScripts::ENV_GET . ServerScripts::APT
            . <<<'BASH'
# Never write over a folder or a pool that belongs to something else.
if [ -d "$REMOTE_DIR" ] && [ ! -d "$REMOTE_DIR/releases" ] && [ -n "$(ls -A "$REMOTE_DIR")" ]; then
  echo "✖ $REMOTE_DIR ya existe y no es un deploy de LilaPHP: no se tocó."
  echo "   Elegí otra carpeta: php cli.php deploy:init --force --path=/var/www/otro-nombre"
  exit 1
fi
for taken in /etc/php/*/fpm/pool.d/"$SERVICE.conf"; do
  if [ -f "$taken" ] && ! grep -Fq "$REMOTE_DIR/" "$taken"; then
    echo "✖ Ya hay otra app llamada $SERVICE en este servidor ($taken): no se tocó."
    echo "   Elegí otro nombre de servicio con: php cli.php deploy:init --force --advanced"
    exit 1
  fi
done

BASH
            . ($c['runtime'] === 'frankenphp' ? '' : ServerScripts::PHP)
            . <<<'BASH'
command -v curl >/dev/null 2>&1 || apt_install curl
if [ ! -d "$REMOTE_DIR/releases" ]; then echo "✔ Primer deploy: se crea $REMOTE_DIR"; else echo "› Preparando $REMOTE_DIR..."; fi
mkdir -p "$REMOTE_DIR/releases"
for d in cache database logs sessions uploads backups caddy; do mkdir -p "$DATA_DIR/$d"; done

BASH
            . ServerScripts::USER
            . <<<'BASH'
ENV_COPIED="$REMOTE_DIR/shared/.env.copied" # checksum of the .env this script copied: tells it from one edited on the VPS
if [ -f "$STAGING/.env.production" ] && { [ ! -f "$REMOTE_DIR/shared/.env" ] \
  || { [ ! -f "$REMOTE_DIR/current/public/index.php" ] && sha256sum --status -c "$ENV_COPIED" 2>/dev/null; }; }; then
  cp "$STAGING/.env.production" "$REMOTE_DIR/shared/.env"
  sha256sum "$REMOTE_DIR/shared/.env" > "$ENV_COPIED"
  echo "✔ .env inicial copiado a $REMOTE_DIR/shared/.env"
else
  echo "› $REMOTE_DIR/shared/.env ya existe (se conserva)."
fi
rm -f "$STAGING/.env.production"
# Nginx, the ws unit and Ws::publish() must agree on the port.
if [ "$WS_PORT" != 0 ] && ! grep -Eq "^WS_PORT=$WS_PORT\$" "$ENV_FILE"; then
  sed -i '/^WS_PORT=/d' "$ENV_FILE"
  if [ -n "$(tail -c 1 "$ENV_FILE")" ]; then echo >> "$ENV_FILE"; fi
  echo "WS_PORT=$WS_PORT" >> "$ENV_FILE"
fi
chown "$APP_USER:" "$REMOTE_DIR/shared/.env"
chmod 600 "$REMOTE_DIR/shared/.env"
chown -R "$APP_USER:" "$DATA_DIR"
chmod 750 "$DATA_DIR"
if [ ! -e "$REMOTE_DIR/current" ]; then
  mkdir -p "$REMOTE_DIR/releases/_init"
  ln -sfn "$REMOTE_DIR/releases/_init" "$REMOTE_DIR/current"
fi

BASH
            . ($c['runtime'] === 'frankenphp' ? self::FRANKEN_SETUP : ServerScripts::FPM)
            . <<<'BASH'

BASH
            . (empty($c['redis']) ? '' : "if [[ \"\$(env_get REDIS_HOST)\" =~ ^(127\\.0\\.0\\.1|localhost|)\$ ]]; then\n" . ServerScripts::REDIS . "fi\n")
            . (empty($c['db_setup']) ? '' : "DB_NAME=\"\$(env_get DB_NAME)\"\nDB_USER=\"\$(env_get DB_USER)\"\nDB_PASSWORD=\"\$(env_get DB_PASSWORD)\"\n" . ServerScripts::DATABASE)
            . <<<'BASH'
if [ "$DB_TYPE" = "mysql" ] && ! command -v mysqldump >/dev/null 2>&1; then
  apt_install default-mysql-client || true
elif [ "$DB_TYPE" = "pgsql" ] && ! command -v pg_dump >/dev/null 2>&1; then
  apt_install postgresql-client || true
fi

BASH
            . ServerScripts::UNITS
            . ($c['runtime'] === 'frankenphp' ? '' : ServerScripts::DROP_SERVICE)
            . ($c['nginx'] ? ServerScripts::NGINX : '')
            . <<<'BASH'
echo "$PHP_VER" > "$REMOTE_DIR/shared/php-version"
echo "✔ VPS listo."
BASH . "\n";
    }

    /** FrankenPHP binary + dedicated systemd service. Sets PHP_CLI for the worker and backup units. */
    private const FRANKEN_SETUP = <<<'BASH'
FRANKEN_BIN="$(command -v frankenphp 2>/dev/null || true)"
if [ -z "$FRANKEN_BIN" ]; then
  echo "› Instalando FrankenPHP..."
  (cd "$(mktemp -d)" && curl -fsSL https://frankenphp.dev/install.sh | sh && install -m 0755 ./frankenphp /usr/local/bin/frankenphp)
  FRANKEN_BIN="/usr/local/bin/frankenphp"
fi
echo "✔ FrankenPHP en $FRANKEN_BIN"
PHP_CLI="$FRANKEN_BIN php-cli"
if ! "$FRANKEN_BIN" php-cli -r "echo 1;" >/dev/null 2>&1; then
  echo "› FrankenPHP php-cli no disponible en esta versión; se usa el PHP CLI del sistema."
  if ! command -v php >/dev/null 2>&1; then
    apt_install php-cli php-sqlite3 php-mbstring php-xml php-curl php-zip
  fi
  PHP_CLI="$(command -v php)"
fi
if ss -tlnp 2>/dev/null | grep ":$PORT " >/dev/null && ! systemctl is-active --quiet "$SERVICE.service"; then
  echo "⚠  El puerto $PORT ya está en uso en el servidor por otro programa."
fi
cp "$STAGING/Caddyfile" "$REMOTE_DIR/shared/Caddyfile"
sed "s|^ExecStart=.*|ExecStart=$FRANKEN_BIN run --config $REMOTE_DIR/shared/Caddyfile --adapter caddyfile|" \
  "$STAGING/$SERVICE.service" > "/etc/systemd/system/$SERVICE.service"
chmod 0644 "/etc/systemd/system/$SERVICE.service"
systemctl daemon-reload
systemctl enable "$SERVICE.service"
for old_pool in /etc/php/*/fpm/pool.d/"$SERVICE.conf"; do
  [ -f "$old_pool" ] || continue
  old_ver="$(echo "$old_pool" | cut -d/ -f4)"
  rm -f "$old_pool"
  systemctl reload "php$old_ver-fpm" || true
  echo "› Se quitó el pool PHP-FPM de $SERVICE: ahora la app corre en FrankenPHP."
done

BASH;

    /** PHP_BIN (array), restart_app and switch_to, shared by activation and rollback. */
    private const RELEASE_HELPERS = <<<'BASH'
if [ -f "$REMOTE_DIR/shared/php-version" ]; then PHP_VER="$(cat "$REMOTE_DIR/shared/php-version")"; fi
if [ "$RUNTIME" = "php-fpm" ]; then
  if ! command -v "php$PHP_VER" >/dev/null 2>&1; then
    echo "✖ No se encontró php$PHP_VER en el VPS. Repetí con: deploy:push --setup"
    exit 1
  fi
  PHP_BIN=("php$PHP_VER")
else
  FRANKEN_BIN="$(command -v frankenphp 2>/dev/null || true)"
  if [ -n "$FRANKEN_BIN" ] && "$FRANKEN_BIN" php-cli -r "echo 1;" >/dev/null 2>&1; then
    PHP_BIN=("$FRANKEN_BIN" php-cli)
  elif command -v php >/dev/null 2>&1; then
    PHP_BIN=(php)
  else
    echo "✖ No se encontró PHP CLI ni FrankenPHP php-cli en el VPS."
    exit 1
  fi
fi
# App code never runs as root: it would leave root-owned files in storage/ and widen any bug.
lila() {
  local entry="cli.php"
  if [ ! -f "$entry" ]; then entry="vendor/bin/lila"; fi
  runuser -u "$APP_USER" -- env DATA_DIR="$DATA_DIR" "${PHP_BIN[@]}" "$entry" "$@"
}
restart_app() {
  if [ "$RUNTIME" = "frankenphp" ]; then
    systemctl restart "$SERVICE.service"
  else
    systemctl reload "php$PHP_VER-fpm"
  fi
  local extra
  for extra in "$SERVICE-worker.service" "$SERVICE-ws.service"; do
    if [ -f "/etc/systemd/system/$extra" ]; then systemctl restart "$extra" || true; fi
  done
}
# rename() is atomic; `ln -sfn` alone removes the link first and requests in between fail.
switch_to() {
  ln -sfn "$1" "$REMOTE_DIR/current.new"
  mv -Tf "$REMOTE_DIR/current.new" "$REMOTE_DIR/current"
}

BASH;

    /**
     * @param array<string, mixed> $c
     * @param string $ts
     * @param bool $allowVulnerable
     * @param string $staging Shell line that sets STAGING. Default: the SSH upload folder.
     * @return string
     */
    private function activationScript(array $c, string $ts, bool $allowVulnerable = false, string $staging = ''): string
    {
        return $this->scriptHead($c)
            . ServerScripts::vars(['TS' => $ts, 'KEEP' => max(2, (int) $c['keep_releases']), 'ALLOW_VULNERABLE' => $allowVulnerable])
            . ($staging !== '' ? $staging : $this->stagingVar($c))
            . self::RELEASE_HELPERS
            . ServerScripts::HEALTH
            . <<<'BASH'
NEW="$REMOTE_DIR/releases/$TS"
PREV="$(readlink -f "$REMOTE_DIR/current" 2>/dev/null || true)"
if [ ! -f "$PREV/public/index.php" ]; then PREV=""; fi

SWITCHED=0
on_exit() {
  local code=$?
  if [ "$code" -ne 0 ] && [ "$SWITCHED" = 0 ]; then
    rm -rf "$NEW"
    echo "✖ La release no se activó${PREV:+: el sitio sigue en $(basename "$PREV")}."
  fi
}
trap on_exit EXIT

mkdir -p "$NEW"
tar --warning=no-timestamp -xzf "$STAGING/release.tar.gz" -C "$NEW" --no-same-owner --no-same-permissions
rm -f "$STAGING/release.tar.gz"
chmod -R u+rwX,go+rX,go-w "$NEW"
# Removed when the release proves healthy: rollback ignores releases that still have it.
touch "$NEW/.lila-pending"
ln -sfn "$REMOTE_DIR/shared/.env" "$NEW/.env"
rm -rf "$NEW/storage"
ln -sfn "$DATA_DIR" "$NEW/storage"
chown -R "$APP_USER:" "$NEW" "$DATA_DIR"
cd "$NEW"

if ! lila doctor --security --runtime="$RUNTIME"; then
  if [ "$ALLOW_VULNERABLE" != 1 ]; then
    echo "   Actualizá PHP en el VPS (apt-get update && apt-get upgrade) o, bajo tu responsabilidad, usá --allow-vulnerable-php."
    exit 1
  fi
fi

BACKUPS="$DATA_DIR/backups/pre-deploy"
if ! lila db:backup --keep=5 --dir="$BACKUPS" --if-exists; then
  if grep -Eq '^DB_TYPE=(mysql|pgsql)' .env; then
    echo "⚠  Sin backup previo a la migración (mirá el motivo arriba)."
  else
    echo "✖ No se pudo respaldar la base antes de migrar."
    exit 1
  fi
fi
lila migrate --yes --quiet
lila optimize

switch_to "$NEW"
SWITCHED=1
restart_app

if ! healthy; then
  tail -n 5 "$DATA_DIR/logs/$(date +%Y-%m-%d)/error.log" 2>/dev/null || true
  if [ -n "$PREV" ]; then
    switch_to "$PREV"
    (cd "$PREV" && lila optimize >/dev/null) || true
    restart_app
    if healthy; then
      echo "↩  Se volvió automáticamente a la release $(basename "$PREV"): el sitio sigue funcionando."
    else
      echo "✖ La release anterior tampoco responde: revisá el servidor (deploy:logs)."
    fi
    echo "   Las migraciones no se revierten. Backup previo: $BACKUPS"
  else
    echo "✖ Es la primera release: no hay una anterior a la cual volver."
  fi
  exit 1
fi
rm -f "$NEW/.lila-pending"

cd "$REMOTE_DIR/releases"
rm -rf _init
ls -1 | grep -E '^[0-9]{14}$' | sort -r | tail -n +"$((KEEP + 1))" | while IFS= read -r old; do
  if [ "$REMOTE_DIR/releases/$old" != "$NEW" ]; then rm -rf "./$old"; fi
done || true
echo "✔ Release $TS activa."
BASH . "\n";
    }

    /**
     * @param array<string, mixed> $c
     * @return string
     */
    private function rollbackScript(array $c): string
    {
        return $this->scriptHead($c) . self::RELEASE_HELPERS . ServerScripts::HEALTH . <<<'BASH'
CURRENT="$(readlink -f "$REMOTE_DIR/current" || true)"
PREV=""
while IFS= read -r dir; do
  # Older than the current one, complete, and that passed its health check.
  if [[ "$dir" < "$(basename "$CURRENT")" ]] && [ -f "$REMOTE_DIR/releases/$dir/public/index.php" ] \
    && [ ! -f "$REMOTE_DIR/releases/$dir/.lila-pending" ]; then
    PREV="$REMOTE_DIR/releases/$dir"
    break
  fi
done < <(ls -1 "$REMOTE_DIR/releases" | grep -E '^[0-9]{14}$' | sort -r || true)

if [ -z "$PREV" ]; then
  echo "✖ No hay una release anterior disponible para rollback: el sitio queda como está."
  exit 1
fi

switch_to "$PREV"
(cd "$PREV" && lila optimize >/dev/null) || true
restart_app
if ! healthy; then
  switch_to "$CURRENT"
  (cd "$CURRENT" && lila optimize >/dev/null) || true
  restart_app
  echo "✖ La release $(basename "$PREV") no responde: se dejó $(basename "$CURRENT")."
  exit 1
fi
echo "✔ Rollback a $(basename "$PREV") completado. Las migraciones no se revierten."
BASH . "\n";
    }

    // ------------------------------------------------------------------
    // Packaging & SSH helpers
    // ------------------------------------------------------------------

    /**
     * Packs the project without development files.
     *
     * @param string $project
     * @param string $gzPath
     * @return int
     */
    private function createReleaseTarball(string $project, string $gzPath): int
    {
        $tarPath = preg_replace('/\.gz$/', '', $gzPath) ?: ($gzPath . '.tar');
        @unlink($tarPath);
        @unlink($gzPath);
        // PharData compresses in memory: a project with big images or videos needs more than the default 128 MB.
        @ini_set('memory_limit', '-1');

        $count = 0;
        try {
            $phar = new \PharData($tarPath);
            $rootLen = strlen(rtrim(str_replace('\\', '/', $project), '/')) + 1;

            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($project, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $file, string $key, \RecursiveDirectoryIterator $inner) use ($rootLen): bool {
                        $name = $file->getFilename();
                        $rel = substr(str_replace('\\', '/', $file->getPathname()), $rootLen);
                        if (!str_contains($rel, '/') && in_array($name, self::EXCLUDE_ROOT, true)) {
                            return false;
                        }
                        // css:build downloads it here: ~100 MB that the server never uses.
                        if (str_starts_with($rel, 'bin/tailwindcss')) {
                            return false;
                        }
                        if ($inner->hasChildren()) {
                            return !in_array($name, self::EXCLUDE_DIRS, true);
                        }
                        // .env, .env.bak, .env.local...: secrets never travel inside a release.
                        if (in_array($name, self::EXCLUDE_FILES, true) || $name === '.env' || str_starts_with($name, '.env.')) {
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

            $files = [];
            foreach ($it as $item) {
                $full = str_replace('\\', '/', $item->getPathname());
                $rel = substr($full, $rootLen);
                if ($rel === false || $rel === '') {
                    continue;
                }
                if (str_starts_with($rel, 'storage/') && substr_count($rel, '/') >= 2 && $item->getFilename() !== '.gitkeep') {
                    continue;
                }
                if ($item->isFile()) {
                    $files[$rel] = $full;
                    $count++;
                }
            }
            // All at once: addFile() rewrites the whole archive on every call (minutes with a few hundred files).
            $phar->buildFromIterator(new \ArrayIterator($files));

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

    /**
     * One scp call for all the files (a single password prompt when there is no key).
     *
     * @param array<int, string> $files
     * @param array<string, mixed> $c
     * @return int
     */
    private function scpUpload(array $files, array $c): int
    {
        $keyArg = (string) $c['ssh_key'] !== '' ? '-i ' . escapeshellarg((string) $c['ssh_key']) . ' ' : '';
        return $this->execShell('scp -o StrictHostKeyChecking=accept-new -P ' . (int) $c['ssh_port'] . ' ' . $keyArg
            . implode(' ', array_map('escapeshellarg', $files)) . ' '
            . escapeshellarg("{$c['ssh']}:.lila-deploy/{$c['service']}/"), false);
    }

    /**
     * @param array<string, mixed> $c
     * @param string $script
     * @param bool $asRoot
     * @return int
     */
    protected function ssh(array $c, string $script, bool $asRoot = false): int
    {
        return $this->runSshScript((string) $c['ssh'], (int) $c['ssh_port'], $script, (string) $c['ssh_key'], $asRoot)[0];
    }

    /**
     * Runs a script on the VPS through stdin: as an argument, cmd.exe on Windows would cut it at the first newline.
     *
     * @param string $ssh
     * @param int $port
     * @param string $script
     * @param string $sshKey
     * @param bool $asRoot
     * @param bool $capture
     * @return array{0: int, 1: string} exit code and, with $capture, the output
     */
    protected function runSshScript(string $ssh, int $port, string $script, string $sshKey = '', bool $asRoot = false, bool $capture = false): array
    {
        $keyArg = $sshKey !== '' ? '-i ' . escapeshellarg($sshKey) . ' ' : '';
        // No double quotes: Windows escapeshellarg() would blank them.
        $shell = $asRoot ? 'if [ $(id -u) -eq 0 ]; then exec bash -s; else exec sudo -n bash -s; fi' : 'bash -s';
        // Without target: this same server.
        $cmd = $ssh === '' ? 'bash -s'
            : 'ssh -o StrictHostKeyChecking=accept-new ' . ($capture ? '-o ConnectTimeout=8 ' : '') . '-p ' . $port . ' ' . $keyArg . escapeshellarg($ssh) . ' ' . escapeshellarg($shell);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $capture ? ['pipe', 'w'] : STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($proc)) {
            return [1, ''];
        }
        // In a function with its own stdin: commands like apt or php would otherwise eat the rest of the script.
        fwrite($pipes[0], "lila_main() {\n" . str_replace("\r\n", "\n", $script) . "\n}\nlila_main </dev/null\n");
        fclose($pipes[0]);
        $out = '';
        if ($capture) {
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        return [proc_close($proc), $out];
    }

    private const NO_PROBE = ['frankenphp' => null, 'fpm_versions' => [], 'fpm_candidate' => '', 'ram_mb' => 0, 'vulnerable' => [], 'apps' => [], 'ws_port' => 0, 'pools' => ''];

    /**
     * Detects PHP-FPM (installed or available in the distro), FrankenPHP and RAM.
     *
     * @param string $ssh
     * @param int $port
     * @param string $sshKey
     * @return array{frankenphp: ?string, fpm_versions: array<int, string>, fpm_candidate: string, ram_mb: int, vulnerable: array<int, string>, apps: array<int, string>, ws_port: int, pools: string}
     */
    private function probeRemote(string $ssh, int $port, string $sshKey = ''): array
    {
        $res = self::NO_PROBE;
        $this->info($this->t("Detectando el VPS ({$ssh})...", "Detecting the VPS ({$ssh})..."));
        [, $out] = $this->runSshScript($ssh, $port, ServerScripts::phpVars([]) . ServerScripts::PHP_SAFE . <<<'BASH'
echo "OS=$(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-?}")"
echo "FRANKEN=$(command -v frankenphp || true)"
FPM=""
CANDIDATE=""
UNSAFE=""
for v in 8.5 8.4 8.3; do
  if command -v "php-fpm$v" >/dev/null 2>&1 || [ -x "/usr/sbin/php-fpm$v" ]; then
    FPM="$FPM$v,"
    if ! php_is_safe "php$v"; then UNSAFE="$UNSAFE$PHP_FULL,"; fi
  fi
  if [ -z "$CANDIDATE" ] && LC_ALL=C apt-cache policy "php$v-fpm" 2>/dev/null | grep -E 'Candidate: [0-9]' >/dev/null; then CANDIDATE="$v"; fi
done
echo "FPM=$FPM"
echo "CANDIDATE=$CANDIDATE"
echo "UNSAFE=$UNSAFE"
echo "NGINX=$(command -v nginx >/dev/null 2>&1 || [ -x /usr/sbin/nginx ] && echo 1)"
echo "APPS=$(ls -d /var/www/*/current /opt/*/current 2>/dev/null | sed 's|/current$||' | tr '\n' ',')"
P=8001
while [ "$P" -lt 8200 ] && { ss -tln 2>/dev/null | grep -E ":($P|$((P + 1))) " >/dev/null || grep -rqs "127.0.0.1:$P;" /etc/nginx/; }; do P=$((P + 2)); done
echo "WSPORT=$P"
echo "POOLS=$(grep -hoE '^[[:space:]]*(\[[^]]+\]|pm\.max_children[[:space:]]*=[[:space:]]*[0-9]+)' /etc/php/*/fpm/pool.d/*.conf 2>/dev/null | tr '\n' ',')"
echo "RAM=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null)"
BASH, $sshKey, false, true);
        preg_match_all('/^([A-Z]+)=(.*)$/m', $out, $m);
        $found = array_map('trim', array_combine($m[1], $m[2]));
        if (!isset($found['RAM'])) {
            $this->warning($this->t('No se pudo conectar por SSH: se usan valores genéricos y la versión de PHP se resuelve al publicar.', 'Could not connect over SSH: using generic values; the PHP version is resolved when publishing.'));
            return $res;
        }
        $res['frankenphp'] = ($found['FRANKEN'] ?? '') !== '' ? $found['FRANKEN'] : null;
        $res['fpm_versions'] = array_values(array_filter(explode(',', $found['FPM'] ?? '')));
        $res['fpm_candidate'] = $found['CANDIDATE'] ?? '';
        $res['ram_mb'] = (int) $found['RAM'];
        $res['vulnerable'] = array_values(array_filter(explode(',', $found['UNSAFE'] ?? '')));
        $res['apps'] = array_values(array_filter(explode(',', $found['APPS'] ?? '')));
        $res['ws_port'] = (int) ($found['WSPORT'] ?? 0);
        $res['pools'] = str_replace(',', "\n", $found['POOLS'] ?? '');
        $fpm = $res['fpm_versions'] !== []
            ? implode(', ', $res['fpm_versions'])
            : ($res['fpm_candidate'] !== '' ? $res['fpm_candidate'] . $this->t(' (se instala)', ' (will be installed)') : 'no');
        $this->success(($found['OS'] ?? 'Linux') . " · {$res['ram_mb']} MB RAM · PHP-FPM {$fpm}" . (($found['NGINX'] ?? '') === '1' ? ' · Nginx' : $this->t(' · Nginx (se instala)', ' · Nginx (will be installed)')) . ($res['frankenphp'] !== null ? ' · FrankenPHP' : ''));
        if ($res['vulnerable'] !== []) {
            $this->warning($this->t('PHP vulnerable a PHP2Shell (CVE-2026-109618/109619) en el VPS: ', 'PHP vulnerable to PHP2Shell (CVE-2026-109618/109619) on the VPS: ') . implode(', ', $res['vulnerable']));
        }
        if ($res['fpm_versions'] === [] && $res['fpm_candidate'] === '') {
            $this->warning($this->t(
                'Este VPS no ofrece PHP 8.3+ en sus repositorios. Con --ppa se agrega el de Ondřej Surý.',
                'This VPS does not offer PHP 8.3+ in its repositories. Use --ppa to add the one by Ondřej Surý.'
            ));
        }
        return $res;
    }

    /**
     * Port of an SSH target: `user@host:port`, then `--ssh-port=`, and otherwise it asks.
     *
     * @param string $target `user@host` or `user@host:port`.
     * @param array<int, string> $args Arguments of the command.
     * @param int $default Port offered in the question, and used without a terminal or with `--yes`.
     * @return array{0: string, 1: int} Target without the port, and the port.
     *
     * @example
     * ```php
     * [$ssh, $port] = $this->askSshPort('root@203.0.113.10', $args); // ? Puerto SSH [22]
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#server-setup
     */
    protected function askSshPort(string $target, array $args, int $default = 22): array
    {
        $option = $this->option($args, 'ssh-port');
        $option = is_string($option) ? (int) $option : 0;
        [$ssh, $port] = $this->parseSsh($target, $option ?: $default);
        if ($ssh === '' || $ssh !== $target || $option > 0) {
            return [$ssh, $port];
        }
        while (true) {
            $answer = $this->ask($this->t('Puerto SSH', 'SSH port'), (string) $port);
            if (ctype_digit($answer) && (int) $answer >= 1 && (int) $answer <= 65535) {
                return [$ssh, (int) $answer];
            }
            $this->warning($this->t('Tiene que ser un número entre 1 y 65535.', 'It must be a number between 1 and 65535.'));
        }
    }

    /**
     * Splits `user@host:port`.
     *
     * @param string $ssh
     * @param int $port
     * @return array{0: string, 1: int}
     */
    protected function parseSsh(string $ssh, int $port): array
    {
        if (preg_match('/^([^:\s]+):(\d+)$/', $ssh, $m) === 1) {
            return [$m[1], (int) $m[2]];
        }
        return [$ssh, max(1, $port)];
    }

    /**
     * Writes a file with Linux line endings.
     *
     * @param string $path
     * @param string $content
     */
    protected function writeLf(string $path, string $content): void
    {
        file_put_contents($path, str_replace("\r\n", "\n", $content));
    }

    /**
     * deploy/config.json with the defaults of the keys that older versions did not write.
     *
     * @param bool $withoutSsh Accept a configuration without SSH target (`--no-ssh`).
     * @return array<string, mixed>|null
     */
    protected function loadConfig(bool $withoutSsh = false): ?array
    {
        $file = Config::$DIR_PROJECT . '/deploy/config.json';
        if (!is_file($file)) {
            $this->error($this->t('Falta deploy/config.json. Ejecutá primero: deploy:init', 'Missing deploy/config.json. Run `deploy:init` first.'));
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && empty($data['ssh']) && !$withoutSsh) {
            $this->error($this->t('deploy/config.json no tiene destino SSH. Usá --no-ssh, o agregalo con: deploy:init --force --ssh=usuario@host', 'deploy/config.json has no SSH target. Use --no-ssh, or add it with: deploy:init --force --ssh=user@host'));
            return null;
        }
        if (!is_array($data) || empty($data['domain']) || empty($data['remote_dir'])) {
            $this->error($this->t('deploy/config.json inválido.', 'Invalid deploy/config.json.'));
            return null;
        }
        // Keys added in 2.6: a config.json from an earlier version keeps behaving the same.
        $data += [
            'service' => $this->slug(basename(Config::$DIR_PROJECT)),
            'ssh' => '',
            'ssh_port' => 22,
            'ssh_key' => '',
            'user' => 'www-data',
            'runtime' => 'frankenphp',
            'port' => 8000,
            'threads' => 2,
            'worker_mode' => false,
            'php_version' => 'auto',
            'with_www' => false,
            'nginx' => true,
            'certbot' => false,
            'email' => '',
            'keep_releases' => 5,
            'allow_ppa' => false,
            'pm' => 'ondemand',
            'max_children' => 10,
            'idle_timeout' => 10,
            'max_requests' => 500,
            'memory_mb' => 128,
            'redis' => false,
            'db_setup' => false,
            'websocket' => false,
            'ws_port' => 8001,
            'upload_mb' => 25,
            'db_type' => Config::$DB_TYPE,
            'worker' => false,
            'backup' => false,
            'health_path' => '/',
        ];
        foreach (['service' => '/^[a-z0-9-]+$/', 'user' => '/^[a-z_][a-z0-9_-]*$/', 'remote_dir' => '#^/[A-Za-z0-9._/-]+$#', 'domain' => '/^[a-z0-9.-]+$/'] as $key => $pattern) {
            if (preg_match($pattern, (string) $data[$key]) !== 1) {
                $this->error("deploy/config.json: `{$key}` " . $this->t('tiene un valor inválido.', 'has an invalid value.'));
                return null;
            }
        }
        return $data;
    }

    /**
     * Asks for the domain until it is valid.
     *
     * @param array $args
     * @param string $previous
     * @return string|null
     */
    private function askDomain(array $args, string $previous = ''): ?string
    {
        $default = (string) ($this->option($args, 'domain') ?: $previous);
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
}

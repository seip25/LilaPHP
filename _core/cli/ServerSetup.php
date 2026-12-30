<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `server:setup`: prepares a new server before (or apart from) the first deploy. It looks at what is installed, reads the
 * database, cache and queue of the `.env`, asks what to install and leaves DB_* ready for the app.
 *
 * From the development machine it works over SSH; as root on the server itself, without it. It is safe to repeat: what is
 * already installed is kept, and it never touches other apps, databases or passwords.
 *
 * ```bash
 * php cli.php server:setup --ssh=root@203.0.113.10
 * php cli.php server:setup --check        # only the report
 * ```
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#server-setup
 */
final class ServerSetup extends DeployRemote
{
    /**
     * Runs the command.
     *
     * @param array<int, string> $args `--ssh=user@host --ssh-port= --ssh-key= --db=none|mysql|pgsql --redis --no-nginx
     *                                 --php-version= --ppa --upgrade-php --check --yes`.
     * @return int
     *
     * @example
     * ```php
     * (new ServerSetup())->run(['--ssh=root@203.0.113.10', '--check']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#server-setup
     */
    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $this->banner($this->t('Preparar el servidor', 'Prepare the server'));

        $deploy = Config::$DIR_PROJECT . '/deploy';
        $config = is_file($deploy . '/config.json') ? $this->loadConfig(true) : null;
        $root = PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid') && posix_geteuid() === 0;
        $target = (string) ($this->option($args, 'ssh') ?: ($config['ssh'] ?? ''));
        $local = $root && $target === '';
        if (!$local && $target === '') {
            $target = trim($this->ask($this->t('Destino SSH (usuario@host)', 'SSH target (user@host)')));
            if ($target === '') {
                $this->error($this->t('Falta el destino: --ssh=usuario@host, o ejecutalo como root en el servidor.', 'Missing target: --ssh=user@host, or run it as root on the server.'));
                return 1;
            }
        }
        if ($local) {
            [$ssh, $port] = ['', 22];
        } elseif ($target === ($config['ssh'] ?? null)) {
            // Server of deploy/config.json: its port is already known.
            [$ssh, $port] = $this->parseSsh($target, (int) ($this->option($args, 'ssh-port') ?: $config['ssh_port']));
        } else {
            [$ssh, $port] = $this->askSshPort($target, $args);
        }
        $key = (string) ($this->option($args, 'ssh-key') ?: ($config['ssh_key'] ?? ''));

        // Production values when there are some; otherwise the ones of the project.
        $envFile = $local ? Config::envFile() : $deploy . '/.env.production';
        // A previous server:setup left its database here: the same password is needed to repeat it.
        $before = is_file($deploy . '/.env.database') ? Config::parseEnvFile($deploy . '/.env.database') : [];
        $env = (is_file($envFile) ? Config::parseEnvFile($envFile) : []) + $before;
        $value = static fn (string $name): string => (string) ($env[$name] ?? Config::get($name, ''));
        $service = $this->slug((string) ($config['service'] ?? ($value('SERVICE_NAME') ?: ($value('APP_NAME') ?: basename(Config::$DIR_PROJECT)))));
        $dbType = in_array($value('DB_TYPE'), ['mysql', 'pgsql'], true) ? $value('DB_TYPE') : 'sqlite';
        $redis = in_array('redis', [strtolower($value('CACHE_DRIVER')), strtolower($value('QUEUE_DRIVER'))], true) || $this->hasFlag($args, 'redis');
        $extensions = ServerScripts::extensions($dbType, $redis, Config::$DIR_PROJECT);

        [$code, $out] = $this->runSshScript($ssh, $port, ServerScripts::phpVars($extensions) . ServerScripts::PHP_SAFE . self::REPORT, $key, false, true);
        preg_match_all('/^([A-Z_]+)=(.*)$/m', $out, $m);
        $found = array_map('trim', array_combine($m[1], $m[2]));
        if ($code !== 0 || !isset($found['RAM'])) {
            $this->error($this->t('No se pudo leer el servidor por SSH: revisá usuario, llave y puerto.', 'Could not read the server over SSH: check user, key and port.'));
            return 1;
        }
        $this->report($found, $dbType, $redis);
        if ($this->hasFlag($args, 'check')) {
            return 0;
        }
        if ($found['APT'] !== '1') {
            $this->error($this->t('Este servidor no usa apt (Debian/Ubuntu): instalá lo que falta a mano.', 'This server does not use apt (Debian/Ubuntu): install what is missing by hand.'));
            return 1;
        }
        if ($found['SUDO'] !== '1') {
            $this->error($this->t('El usuario SSH no es root ni tiene sudo sin contraseña.', 'The SSH user is neither root nor has passwordless sudo.'));
            return 1;
        }

        // ------------------------------------------------------------------
        // Questions
        // ------------------------------------------------------------------
        $upgrade = $this->hasFlag($args, 'upgrade-php') || ($found['PHP_UNSAFE'] !== '' && $this->confirm(
            $this->t('PHP es vulnerable a PHP2Shell. ¿Actualizar sus paquetes?', 'PHP is vulnerable to PHP2Shell. Update its packages?'),
            true
        ));
        $php = $this->confirm($this->t('¿Instalar o completar PHP-FPM con las extensiones de tu proyecto?', 'Install or complete PHP-FPM with the extensions of your project?'), true);
        $nginx = !$this->hasFlag($args, 'no-nginx') && ($found['NGINX'] === '' || $found['CERTBOT'] === '')
            && $this->confirm($this->t('¿Instalar Nginx y Certbot (HTTPS)?', 'Install Nginx and Certbot (HTTPS)?'), true);

        $wanted = $this->option($args, 'db');
        $engine = in_array($wanted, ['none', 'mysql', 'pgsql'], true) ? (string) $wanted : $this->choice($this->t('Base de datos en el servidor', 'Database on the server'), [
            'none' => $this->t('Ninguna: SQLite (no instala nada) o una base externa', 'None: SQLite (installs nothing) or an external database'),
            'mysql' => 'MySQL / MariaDB',
            'pgsql' => 'PostgreSQL',
        ], $dbType === 'sqlite' || !in_array($value('DB_HOST'), ['', '127.0.0.1', 'localhost'], true) ? 'none' : $dbType);
        $db = [];
        if ($engine !== 'none') {
            $db = $this->askDatabase($engine, $value('DB_NAME'), $value('DB_USER'), $service);
            // The password of the local .env is not the one of production; a value of the production file is.
            if (($env['DB_PASSWORD'] ?? '') !== '' && ($env['DB_USER'] ?? '') === $db['DB_USER'] && ($env['DB_TYPE'] ?? '') === $engine) {
                $db['DB_PASSWORD'] = (string) $env['DB_PASSWORD'];
            }
        }
        $redis = $found['REDIS'] === '' && $this->confirm($this->t('¿Instalar Redis? (solo si la caché o la cola lo usan; por defecto alcanza con APCu)', 'Install Redis? (only when the cache or the queue use it; APCu is enough by default)'), $redis);

        if (!$php && !$nginx && $db === [] && !$redis) {
            $this->info($this->t('Nada para instalar.', 'Nothing to install.'));
            return 0;
        }

        // ------------------------------------------------------------------
        // Apply
        // ------------------------------------------------------------------
        $script = "set -euo pipefail\numask 022\n"
            . ServerScripts::vars([
                'PHP_VER' => (string) ($this->option($args, 'php-version') ?: ($config['php_version'] ?? 'auto')),
                'ALLOW_PPA' => $this->hasFlag($args, 'ppa') || !empty($config['allow_ppa']),
                'UPGRADE_PHP' => $upgrade,
                'ALLOW_VULNERABLE' => $this->hasFlag($args, 'allow-vulnerable-php'),
                'DB_TYPE' => $engine === 'none' ? $dbType : $engine,
                'DB_NAME' => $db['DB_NAME'] ?? '',
                'DB_USER' => $db['DB_USER'] ?? '',
                'DB_PASSWORD' => $db['DB_PASSWORD'] ?? '',
            ])
            . ServerScripts::phpVars($engine === 'none' ? $extensions : array_values(array_unique([...ServerScripts::extensions($engine, $redis, Config::$DIR_PROJECT), ...$extensions])))
            . ServerScripts::APT
            . ($php ? ServerScripts::PHP : '')
            . ($nginx ? self::NGINX_INSTALL : '')
            . ($db !== [] ? ServerScripts::DATABASE : '')
            . ($redis ? ServerScripts::REDIS : '')
            . 'echo "✔ Servidor listo."' . "\n";
        if ($db !== []) {
            // Before running: when a later step fails, the user already exists with this password.
            $this->saveDatabase($db, $envFile, $deploy);
        }
        $this->line();
        if ($this->runSshScript($ssh, $port, $script, $key, !$local)[0] !== 0) {
            $this->error($this->t('No se completó: mirá el motivo arriba. Podés repetirlo sin riesgo.', 'It did not complete: see the reason above. It is safe to repeat.'));
            return 1;
        }

        $this->line();
        $this->success($this->t('Siguiente paso: ', 'Next step: ') . ($local ? 'php cli.php deploy:setup' : 'php cli.php deploy'));
        return 0;
    }

    /**
     * Prints what the server has.
     *
     * @param array<string, string> $found Values of the report script.
     * @param string $dbType Driver of the project.
     * @param bool $redis The project uses Redis.
     * @return void
     */
    private function report(array $found, string $dbType, bool $redis): void
    {
        $no = $this->t('no instalado', 'not installed');
        $show = function (string $label, string $value, bool $needed) use ($no): void {
            $text = $label . ': ' . ($value !== '' ? $value : $no);
            $value !== '' ? $this->success($text) : ($needed ? $this->warning($text) : $this->info($text));
        };
        $this->info(($found['OS'] ?? 'Linux') . " · {$found['RAM']} MB RAM · " . $this->t('disco libre', 'free disk') . ' ' . ($found['DISK'] ?? '?') . ' · swap ' . ($found['SWAP'] ?? '0') . ' MB');
        $show('PHP-FPM', $found['PHP'] ?? '', true);
        if (($found['PHP_UNSAFE'] ?? '') !== '') {
            $this->warning($this->t('Vulnerable a PHP2Shell (CVE-2026-109618/109619): ', 'Vulnerable to PHP2Shell (CVE-2026-109618/109619): ') . $found['PHP_UNSAFE']);
        }
        if (($found['PHP'] ?? '') !== '' && ($found['MISSING'] ?? '') !== '') {
            $this->warning($this->t('Extensiones que faltan: ', 'Missing extensions: ') . $found['MISSING']);
        }
        $show('Nginx', $found['NGINX'] ?? '', true);
        $show('Certbot', $found['CERTBOT'] ?? '', true);
        $show('MySQL/MariaDB', $found['MYSQL'] ?? '', $dbType === 'mysql');
        $show('PostgreSQL', $found['PGSQL'] ?? '', $dbType === 'pgsql');
        $show('Redis', $found['REDIS'] ?? '', $redis);
        $this->line();
    }

    /**
     * Leaves DB_* in the env file of production, or shows them when the project has no deploy configuration yet.
     *
     * @param array<string, string> $db
     * @param string $envFile
     * @param string $deploy
     * @return void
     */
    private function saveDatabase(array $db, string $envFile, string $deploy): void
    {
        if (!is_file($envFile)) {
            // `deploy` reads it when it creates .env.production.
            @mkdir($deploy, 0775, true);
            $envFile = $deploy . '/.env.database';
        }
        $this->setEnvValues($envFile, $db);
        Config::reload();
        $this->success($this->t("Base {$db['DB_NAME']}, usuario {$db['DB_USER']}: datos guardados en ", "Database {$db['DB_NAME']}, user {$db['DB_USER']}: saved in ")
            . str_replace(str_replace('\\', '/', Config::$DIR_PROJECT) . '/', '', str_replace('\\', '/', $envFile)));
    }

    /** Read only: prints KEY=value lines. */
    private const REPORT = <<<'BASH'
echo "OS=$(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-?}")"
echo "RAM=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
echo "SWAP=$(awk '/SwapTotal/ {print int($2/1024)}' /proc/meminfo)"
echo "DISK=$(df -h / 2>/dev/null | awk 'NR==2 {print $4}')"
echo "APT=$(command -v apt-get >/dev/null 2>&1 && echo 1)"
if [ "$(id -u)" -eq 0 ] || sudo -n true 2>/dev/null; then echo "SUDO=1"; else echo "SUDO="; fi
PHP=""
UNSAFE=""
MISSING=""
for v in 8.5 8.4 8.3; do
  [ -x "/usr/sbin/php-fpm$v" ] || continue
  if ! php_is_safe "php$v"; then UNSAFE="$UNSAFE $PHP_FULL"; fi
  if [ -z "$PHP" ]; then
    for ext in $EXTENSIONS apcu; do
      "php$v" -m 2>/dev/null | tr 'A-Z' 'a-z' | grep -E "^(zend )?$ext\$" >/dev/null || MISSING="$MISSING $ext"
    done
  fi
  PHP="$PHP $PHP_FULL"
done
echo "PHP=$PHP"
echo "PHP_UNSAFE=$UNSAFE"
echo "MISSING=$MISSING"
PATH="$PATH:/usr/sbin:/usr/local/sbin"
echo "NGINX=$(nginx -v 2>&1 | sed -n 's|.*nginx/\([0-9.]*\).*|\1|p')"
echo "CERTBOT=$(certbot --version 2>/dev/null | awk '{print $2}')"
echo "MYSQL=$( (mysqld --version 2>/dev/null || mariadbd --version 2>/dev/null) | sed -n 's/.*Ver \([^ ]*\).*/\1/p')"
echo "PGSQL=$(ls /usr/lib/postgresql 2>/dev/null | sort -V | tail -n 1)"
echo "REDIS=$(redis-server --version 2>/dev/null | sed -n 's/.*v=\([^ ]*\).*/\1/p')"
BASH;

    private const NGINX_INSTALL = <<<'BASH'
command -v nginx >/dev/null 2>&1 || apt_install nginx || true
command -v certbot >/dev/null 2>&1 || apt_install certbot python3-certbot-nginx || true
if command -v nginx >/dev/null 2>&1 && systemctl enable --now nginx >/dev/null 2>&1; then
  echo "✔ Nginx y Certbot"
else
  echo "⚠  Nginx no arrancó: puede que otro programa use el puerto 80 (ss -tlnp | grep ':80 ')."
fi

BASH;
}

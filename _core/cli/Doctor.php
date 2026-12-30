<?php

declare(strict_types=1);

namespace Cli;

use Core\Cache;
use Core\Config;
use Core\Database;

/**
 * `php cli.php doctor` — checks PHP, extensions, configuration, storage, database and runtime.
 * `php cli.php doctor --security [--runtime=php-fpm|frankenphp]` — only PHP2Shell; exit code 1 when vulnerable (deploys).
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#produccion
 */
class Doctor extends Command
{
    private int $problems = 0;

    /**
     * Runs `php cli.php doctor`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php doctor
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public function run(array $args): int
    {
        if ($this->hasFlag($args, 'security')) {
            return $this->security($this->option($args, 'runtime') === 'frankenphp');
        }
        $this->banner('Doctor');

        $this->check(PHP_VERSION_ID >= 80300, 'PHP ' . PHP_VERSION, 'PHP 8.3+ requerido');
        $minimum = self::securePhpMinimum(PHP_VERSION);
        $backport = $minimum !== null ? self::distroPatchSource() : null;
        if ($minimum === null) {
            $this->success('PHP ' . PHP_VERSION . $this->t(' sin PHP2Shell', ' not affected by PHP2Shell'));
        } elseif ($backport !== null) {
            $this->success('PHP ' . PHP_VERSION . $this->t(' con parche de la distro contra PHP2Shell (', ' with distro patch for PHP2Shell (') . $backport . ')');
        } else {
            $this->check(false, '', $this->t(
                'PHP ' . PHP_VERSION . " es vulnerable a PHP2Shell (CVE-2026-109618/109619): actualizá a {$minimum}+.",
                'PHP ' . PHP_VERSION . " is vulnerable to PHP2Shell (CVE-2026-109618/109619): upgrade to {$minimum}+."
            ));
            $this->line('   ' . $this->t(
                'Si tu distro ya aplicó el parche sin cambiar la versión (ej. 8.5.4-0ubuntu1.5), verificalo con:',
                'If your distro backported the fix without changing the version (e.g. 8.5.4-0ubuntu1.5), check with:'
            ));
            $this->line('   zgrep -E "CVE-2026-10961[89]" /usr/share/doc/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-common/changelog.Debian.gz');
            $this->line('   ' . $this->t('y si aparece, agregá PHP_SECURITY_PATCHED=true al .env', 'and if it shows up, add PHP_SECURITY_PATCHED=true to .env'));
        }
        foreach (['pdo', 'mbstring', 'openssl', 'json', 'fileinfo', 'session', 'xml', 'zip'] as $ext) {
            $this->check(extension_loaded($ext), "ext-{$ext}", "ext-{$ext} " . $this->t('falta', 'missing'));
        }
        $driverExt = ['sqlite' => 'pdo_sqlite', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'][Config::$DB_TYPE] ?? 'pdo_sqlite';
        $this->check(extension_loaded($driverExt), "ext-{$driverExt}", "ext-{$driverExt} " . $this->t('falta (DB_TYPE=', 'missing (DB_TYPE=') . Config::$DB_TYPE . ')');
        if (Config::$DB_TYPE === 'sqlite') {
            $this->soft(extension_loaded('sqlite3'), 'ext-sqlite3', 'ext-sqlite3 ' . $this->t('falta (opcional para utilidades SQLite)', 'missing (optional for SQLite utilities)'));
        }
        $this->soft(extension_loaded('curl'), 'ext-curl', $this->t('ext-curl falta (Http/AI)', 'ext-curl missing (Http/AI)'));
        $this->soft(function_exists('opcache_get_status') || ini_get('opcache.enable'), 'OPcache', $this->t('OPcache no disponible: activalo en producción', 'OPcache unavailable: enable it in production'));
        $this->soft(Cache::apcuEnabled(), 'APCu', $this->t('APCu no activo (opcional, CACHE_DRIVER=file funciona bien)', 'APCu inactive (optional, CACHE_DRIVER=file works fine)'));

        $this->line();
        $this->check(is_file(Config::envFile()), '.env', $this->t('.env no existe: cp .env_example .env', '.env missing: cp .env_example .env'));
        $this->check(strlen(Config::$APP_KEY) >= 32, 'APP_KEY', $this->t('APP_KEY vacía o corta: php cli.php key:generate', 'APP_KEY empty or short: php cli.php key:generate'));
        if (Config::$APP_ENV === 'production') {
            $this->check(!Config::$DEBUG, 'APP_DEBUG=false', $this->t('APP_DEBUG=true en producción', 'APP_DEBUG=true in production'));
            $this->soft(str_starts_with(Config::$APP_URL, 'https://'), 'APP_URL https', $this->t('APP_URL no usa https', 'APP_URL is not https'));
            $perms = @fileperms(Config::envFile());
            $this->soft($perms === false || ($perms & 0o004) === 0, '.env ' . $this->t('privado', 'private'), $this->t('.env es legible por otros usuarios: chmod 600 .env', '.env is world-readable: chmod 600 .env'));
        }

        foreach (['', 'cache', 'logs', 'sessions', 'database'] as $dir) {
            $path = Config::storage($dir);
            @mkdir($path, 0775, true);
            $this->check(self::isDirWritable($path), 'storage/' . $dir . ' ' . $this->t('escribible', 'writable'), "storage/{$dir} " . $this->t('no es escribible', 'is not writable'));
        }

        $this->line();
        try {
            Database::fetchColumn('SELECT 1');
            $this->check(true, $this->t('Base de datos', 'Database') . ' (' . Config::$DB_TYPE . ')', '');
            if (Config::$DB_TYPE === 'sqlite') {
                $mode = (string) Database::fetchColumn('PRAGMA journal_mode');
                $this->soft(strtolower($mode) === 'wal', "SQLite journal_mode={$mode}", 'SQLite sin WAL');
            }
        } catch (\Throwable $e) {
            $this->check(false, '', $this->t('Base de datos: ', 'Database: ') . $e->getMessage());
        }

        $this->check(is_dir(Config::$DIR_APP . '/pages') || is_dir(Config::$DIR_APP . '/routes'), 'app/pages', 'app/pages ' . $this->t('no existe', 'not found'));
        $this->soft(is_file(Config::$DIR_PUBLIC . '/js/bluebird-client.js'), 'bluebird-client.js', 'public/js/bluebird-client.js ' . $this->t('no existe', 'missing'));
        // Composer installs: `composer update` refreshes vendor/ but not the copy in public/js/.
        $pkgClient = Config::$DIR_PACKAGE . '/public/js/bluebird-client.js';
        $appClient = Config::$DIR_PUBLIC . '/js/bluebird-client.js';
        if (Config::$DIR_PACKAGE !== '' && realpath($pkgClient) !== realpath($appClient) && is_file($pkgClient) && is_file($appClient)) {
            $this->soft(
                hash_file('sha256', $pkgClient) === hash_file('sha256', $appClient),
                'bluebird-client.js ' . $this->t('al día con LilaPHP ', 'matches LilaPHP ') . LILAPHP_VERSION,
                $this->t('public/js/bluebird-client.js desactualizado: php cli.php init --assets', 'public/js/bluebird-client.js is outdated: php cli.php init --assets')
            );
        }
        if (is_file(Config::$DIR_PUBLIC . '/css/app.css')) {
            $this->soft(\Core\View::hasCompiledCss(), $this->t('CSS compilado', 'Compiled CSS') . ' (public/css/app.css)', $this->t(
                'public/css/app.css es de otro tema y no se usa: php cli.php css:build',
                'public/css/app.css belongs to another theme and is not used: php cli.php css:build'
            ));
        } elseif (Config::isDev()) {
            $this->soft(is_file(Config::$DIR_PUBLIC . '/js/tailwind.js'), 'Tailwind (dev: tailwind.js)', 'public/js/tailwind.js ' . $this->t('no existe', 'missing'));
        } else {
            $this->soft(false, '', $this->t('Producción sin CSS compilado: php cli.php css:build', 'Production without compiled CSS: php cli.php css:build'));
        }

        $franken = self::findFrankenPhp($this->which('frankenphp'));
        $this->soft($franken !== null, 'FrankenPHP ' . ($franken ?? ''), $this->t('FrankenPHP no instalado (opcional): curl https://frankenphp.dev/install.sh | sh', 'FrankenPHP not installed (optional): curl https://frankenphp.dev/install.sh | sh'));
        if ($franken !== null) {
            $missing = self::frankenphpMissingExtensions($franken);
            if ($missing === ['__php_cli_unsupported__']) {
                $this->soft(true, 'FrankenPHP php-cli ' . $this->t('no soportado en esta compilación (< PHP 8.6); usará php del sistema', 'not supported in this build (< PHP 8.6); system php will be used'), '');
            } else {
                $this->check($missing === [], 'FrankenPHP ' . $this->t('extensiones', 'extensions') . ' (pdo, ' . self::driverExtension() . ', mbstring...)', $this->t(
                    'Al PHP de FrankenPHP le faltan extensiones: ' . implode(', ', $missing) . '. Ver https://seip25.github.io/LilaPHP/deploy.html#frankenphp-extensiones',
                    'FrankenPHP\'s PHP is missing extensions: ' . implode(', ', $missing) . '. See https://seip25.github.io/LilaPHP/deploy.html#frankenphp-extensiones'
                ));
            }
        }
        if ($franken !== null && ($embedded = self::frankenphpPhpVersion($franken)) !== null) {
            $fMin = self::securePhpMinimum($embedded);
            $this->check($fMin === null, "FrankenPHP PHP {$embedded}" . $this->t(' sin PHP2Shell', ' not affected by PHP2Shell'), $this->t(
                "FrankenPHP trae PHP {$embedded}, vulnerable a PHP2Shell: actualizá FrankenPHP (PHP {$fMin}+)",
                "FrankenPHP bundles PHP {$embedded}, vulnerable to PHP2Shell: upgrade FrankenPHP (PHP {$fMin}+)"
            ));
        }
        $this->soft(!self::isPortOccupied(Config::$PORT), $this->t('Puerto ', 'Port ') . Config::$PORT . ' ' . $this->t('libre', 'free'), $this->t('Puerto ', 'Port ') . Config::$PORT . ' ' . $this->t('en uso (¿la app ya está corriendo?)', 'in use (is the app already running?)'));

        $free = @disk_free_space(Config::$DIR_PROJECT);
        if ($free !== false) {
            $this->soft($free > 500 * 1048576, $this->t('Disco libre: ', 'Free disk: ') . round($free / 1073741824, 1) . ' GB', $this->t('Poco espacio en disco', 'Low disk space'));
        }

        $this->line();
        if ($this->problems === 0) {
            $this->success($this->t('Todo en orden.', 'All good.'));
            return 0;
        }
        $this->error($this->problems . $this->t(' problema(s).', ' problem(s).'));
        return 1;
    }

    /**
     * Security checks.
     *
     * @param bool $franken
     * @return int
     */
    private function security(bool $franken): int
    {
        $bin = $franken ? self::findFrankenPhp($this->which('frankenphp')) : null;
        $version = $bin !== null ? self::frankenphpPhpVersion($bin) : PHP_VERSION;
        $minimum = $bin !== null ? ($version !== null ? self::securePhpMinimum($version) : null) : self::systemPhpVulnerable();
        $name = ($bin !== null ? 'FrankenPHP · ' : '') . 'PHP ' . ($version ?? '?');
        $this->check($minimum === null, $name . $this->t(' sin PHP2Shell', ' not affected by PHP2Shell'), $this->t(
            "{$name} es vulnerable a PHP2Shell (CVE-2026-109618/109619): hace falta {$minimum}+ o el paquete parcheado de tu distro (PHP_SECURITY_PATCHED=true en .env si ya lo verificaste).",
            "{$name} is vulnerable to PHP2Shell (CVE-2026-109618/109619): {$minimum}+ or your distro's patched package is needed (PHP_SECURITY_PATCHED=true in .env once verified)."
        ));
        return $this->problems === 0 ? 0 : 1;
    }

    /**
     * Prints ✔, or ✖ and counts a problem.
     *
     * @param bool $ok
     * @param string $label
     * @param string $problem
     */
    private function check(bool $ok, string $label, string $problem): void
    {
        if ($ok) {
            $this->success($label);
            return;
        }
        $this->problems++;
        $this->error($problem);
    }

    /**
     * Prints ✔, or ⚠ without counting a problem.
     *
     * @param bool $ok
     * @param string $label
     * @param string $warning
     */
    private function soft(bool $ok, string $label, string $warning): void
    {
        $ok ? $this->success($label) : $this->warning($warning);
    }

    /**
     * First patched release for PHP2Shell (CVE-2026-109618 / CVE-2026-109619) per minor version.
     */
    public const SECURE_PHP = ['8.2' => '8.2.35', '8.3' => '8.3.36', '8.4' => '8.4.27', '8.5' => '8.5.12'];

    /**
     * Returns the minimum patched version when `$version` is vulnerable, or null when it is safe.
     *
     * @param string $version PHP version, e.g. '8.4.27'.
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function securePhpMinimum(string $version): ?string
    {
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m)) {
            return null;
        }
        $minor = "{$m[1]}.{$m[2]}";
        $patched = self::SECURE_PHP[$minor] ?? null;
        if ($patched === null) {
            // Older than 8.2: unsupported; newer than 8.5: assumed patched.
            return version_compare($minor, '8.2', '<') ? self::SECURE_PHP['8.3'] : null;
        }
        return version_compare("{$m[1]}.{$m[2]}.{$m[3]}", $patched, '<') ? $patched : null;
    }

    /**
     * Distro packages (Ubuntu/Debian) backport security fixes without changing PHP_VERSION.
     * Returns where the fix was confirmed, or null.
     *   - PHP_SECURITY_PATCHED=true in .env / environment (manual confirmation)
     *   - the CVE ids in the Debian/Ubuntu package changelog
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function distroPatchSource(): ?string
    {
        if (filter_var(\Core\Config::get('PHP_SECURITY_PATCHED', false), FILTER_VALIDATE_BOOLEAN)) {
            return 'PHP_SECURITY_PATCHED=true';
        }
        $minor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        foreach (["/usr/share/doc/php{$minor}-common/changelog.Debian.gz", "/usr/share/doc/php{$minor}-cli/changelog.Debian.gz"] as $file) {
            if (is_readable($file) && function_exists('gzdecode')) {
                $log = (string) @gzdecode((string) file_get_contents($file));
                if (str_contains($log, 'CVE-2026-109618') || str_contains($log, 'CVE-2026-109619')) {
                    return 'changelog.Debian';
                }
            }
        }
        return null;
    }

    /**
     * Minimum patched version when the *system* PHP running this command is vulnerable
     * (taking distro backports into account), or null when it is safe.
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function systemPhpVulnerable(): ?string
    {
        $min = self::securePhpMinimum(PHP_VERSION);
        return $min !== null && self::distroPatchSource() === null ? $min : null;
    }

    /**
     * PDO extension needed by DB_TYPE.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function driverExtension(): string
    {
        return ['sqlite' => 'pdo_sqlite', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'][\Core\Config::$DB_TYPE] ?? 'pdo_sqlite';
    }

    /**
     * Checks directory writability reliably on both POSIX and Windows.
     *
     * @param string $path Folder.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function isDirWritable(string $path): bool
    {
        if (!is_dir($path)) {
            return false;
        }
        if (PHP_OS_FAMILY !== 'Windows' && is_writable($path)) {
            return true;
        }
        $probe = rtrim($path, '\\/') . DIRECTORY_SEPARATOR . '.lila_w_' . bin2hex(random_bytes(4));
        $ok = @file_put_contents($probe, '1') !== false;
        if ($ok) {
            @unlink($probe);
        }
        return $ok;
    }

    /**
     * Path of FrankenPHP, or null.
     *
     * @param string|null $fromWhich Result of `which`, when it is already known.
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function findFrankenPhp(?string $fromWhich = null): ?string
    {
        if ($fromWhich !== null && $fromWhich !== '') {
            return $fromWhich;
        }
        foreach (['/usr/local/bin/frankenphp', '/usr/bin/frankenphp'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Extensions LilaPHP needs that FrankenPHP's own PHP does not have.
     *
     * @param string $binary Path of FrankenPHP.
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function frankenphpMissingExtensions(string $binary): array
    {
        $out = strtolower((string) @shell_exec(escapeshellarg($binary) . ' php-cli -m 2>&1'));
        if (str_contains($out, 'not available in frankenphp php-cli')) {
            return ['__php_cli_unsupported__'];
        }
        if (!str_contains($out, 'core')) {
            return []; // could not list modules: do not report false positives
        }
        $modules = array_map('trim', explode("\n", $out));
        $missing = [];
        foreach (['pdo', self::driverExtension(), 'mbstring', 'openssl', 'session', 'fileinfo', 'ctype', 'tokenizer'] as $ext) {
            if (!in_array($ext, $modules, true)) {
                $missing[] = $ext;
            }
        }
        return $missing;
    }

    /**
     * PHP version embedded in a FrankenPHP binary (`frankenphp version`), or null if unknown.
     *
     * @param string $binary Path of FrankenPHP.
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function frankenphpPhpVersion(string $binary): ?string
    {
        $out = (string) @shell_exec(escapeshellarg($binary) . ' version 2>&1');
        return preg_match('/PHP\s+(\d+\.\d+\.\d+)/', $out, $m) ? $m[1] : null;
    }

    /**
     * True when something is listening on the port.
     *
     * @param int $port Port.
     * @param string $host Host.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function isPortOccupied(int $port, string $host = '127.0.0.1'): bool
    {
        $conn = @fsockopen($host, $port, $errno, $errstr, 0.2);
        if (is_resource($conn)) {
            fclose($conn);
            return true;
        }
        return false;
    }
}

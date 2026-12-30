<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php db:switch sqlite|mysql|pgsql` — changes DB_TYPE in .env.
 *
 * @link https://seip25.github.io/LilaPHP/database.html#configuracion
 */
class DbSwitch extends Command
{
    /**
     * Runs `php cli.php db:switch`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php db:switch mysql
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#configuracion
     */
    public function run(array $args): int
    {
        $driver = strtolower((string) ($args[0] ?? ''));
        if (!in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            $this->error('Uso: php cli.php db:switch sqlite|mysql|pgsql');
            return 1;
        }

        $values = ['DB_TYPE' => $driver];
        if ($driver === 'sqlite' && Config::get('DB_FILE', '') === '') {
            $values['DB_FILE'] = 'storage/database/app.sqlite';
        }
        if ($driver !== 'sqlite') {
            foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => $driver === 'pgsql' ? '5432' : '3306', 'DB_NAME' => basename(Config::$DIR_PROJECT), 'DB_USER' => 'root', 'DB_PASSWORD' => ''] as $k => $default) {
                $values[$k] = $this->ask($k, (string) Config::get($k, $default));
            }
        }

        $this->writeEnv($values);
        $this->success($this->t("Base cambiada a {$driver}. Ejecutá: php cli.php migrate", "Database switched to {$driver}. Run: php cli.php migrate"));
        return 0;
    }
}

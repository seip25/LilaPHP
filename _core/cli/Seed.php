<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php seed` — runs every `app/seeders/*.php` in alphabetical order.
 *
 * @link https://seip25.github.io/LilaPHP/database.html#seeders
 */
class Seed extends Command
{
    /**
     * Runs `php cli.php seed`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php seed
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#seeders
     */
    public function run(array $args): int
    {
        $this->banner('Seeders');
        $files = glob(Config::$DIR_APP . '/seeders/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $this->info(basename($file));
            (static function (string $__file): void {
                require $__file;
            })($file);
        }
        if ($files === []) {
            $this->warning($this->t('No hay seeders en app/seeders/.', 'No seeders in app/seeders/.'));
        } else {
            $this->success(count($files) . ' seeder(s).');
        }
        return 0;
    }
}

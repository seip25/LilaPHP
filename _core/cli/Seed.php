<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php seed` — runs every `app/seeders/*.php` in alphabetical order.
 */
class Seed extends Command
{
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

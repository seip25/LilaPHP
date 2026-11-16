<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Database;

/**
 * `php cli.php db:backup [--keep=14] [--dir=storage/backups]`
 *
 * SQLite: consistent online copy with `VACUUM INTO` (the app keeps running).
 * MySQL:  mysqldump (must be installed). Old backups beyond --keep are deleted.
 */
class Backup extends Command
{
    public function run(array $args): int
    {
        $keep = max(1, (int) ($this->option($args, 'keep') ?: 14));
        $dir = Config::absolute((string) ($this->option($args, 'dir') ?: Config::storage('backups')));
        if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
            $this->error("No se pudo crear {$dir}");
            return 1;
        }

        $stamp = date('Ymd-His');

        if (Config::$DB_TYPE === 'sqlite') {
            $target = "{$dir}/app-{$stamp}.sqlite";
            Database::query('VACUUM INTO ' . Database::getInstance()?->quote($target));
            @chmod($target, 0600);
            $pattern = "{$dir}/app-*.sqlite";
        } elseif (Config::$DB_TYPE === 'mysql') {
            if ($this->which('mysqldump') === null) {
                $this->error('mysqldump no está instalado.');
                return 1;
            }
            $target = "{$dir}/" . Config::$DB_NAME . "-{$stamp}.sql.gz";
            $cnf = tempnam(sys_get_temp_dir(), 'lila');
            file_put_contents($cnf, "[client]\nuser=" . Config::$DB_USER . "\npassword=\"" . Config::$DB_PASSWORD . "\"\nhost=" . Config::$DB_HOST . "\nport=" . Config::$DB_PORT . "\n");
            $code = $this->execShell('mysqldump --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --quick ' . escapeshellarg(Config::$DB_NAME) . ' | gzip > ' . escapeshellarg($target), false);
            @unlink($cnf);
            if ($code !== 0) {
                $this->error('mysqldump falló.');
                return 1;
            }
            $pattern = "{$dir}/" . Config::$DB_NAME . '-*.sql.gz';
        } else {
            $this->error('db:backup soporta sqlite y mysql. Para PostgreSQL usá pg_dump.');
            return 1;
        }

        $files = glob($pattern) ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }

        $this->success($this->t('Backup creado: ', 'Backup created: ') . $target . ' (' . round(filesize($target) / 1024, 1) . ' KB)');
        return 0;
    }
}

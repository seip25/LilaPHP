<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Database;

/**
 * `php cli.php db:backup [--keep=14] [--dir=storage/backups] [--if-exists]`
 *
 * SQLite: consistent online copy with `VACUUM INTO` (the app keeps running).
 * MySQL: mysqldump. PostgreSQL: pg_dump (must be installed). Old backups beyond --keep are deleted.
 * `--if-exists`: exit 0 when the SQLite file was not created yet (first deploy).
 *
 * @link https://seip25.github.io/LilaPHP/database.html#backups
 */
class Backup extends Command
{
    /**
     * Runs `php cli.php db:backup`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php db:backup --keep=14
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#backups
     */
    public function run(array $args): int
    {
        $keep = max(1, (int) ($this->option($args, 'keep') ?: 14));
        if (Config::$DB_TYPE === 'sqlite' && $this->hasFlag($args, 'if-exists') && !is_file(Config::$DB_FILE)) {
            $this->info($this->t('Todavía no hay base que respaldar.', 'There is no database to back up yet.'));
            return 0;
        }
        $dir = Config::absolute((string) ($this->option($args, 'dir') ?: Config::storage('backups')));
        if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
            $this->error("No se pudo crear {$dir}");
            return 1;
        }

        $stamp = date('Ymd-His');

        if (Config::$DB_TYPE === 'sqlite') {
            $target = "{$dir}/app-{$stamp}.sqlite";
            for ($i = 1; is_file($target); $i++) {
                $target = "{$dir}/app-{$stamp}-{$i}.sqlite";
            }
            Database::query('VACUUM INTO ' . Database::getInstance()?->quote($target));
            @chmod($target, 0600);
            $pattern = "{$dir}/app-*.sqlite";
        } else {
            $postgres = Config::$DB_TYPE === 'pgsql';
            $tool = $postgres ? 'pg_dump' : 'mysqldump';
            if ($this->which($tool) === null) {
                $this->error($this->t("{$tool} no está instalado.", "{$tool} is not installed."));
                return 1;
            }
            $target = "{$dir}/" . Config::$DB_NAME . "-{$stamp}.sql.gz";
            $raw = substr($target, 0, -3);
            // The password goes in a private file, never in the command line (other users can read it with ps).
            $secret = (string) tempnam(sys_get_temp_dir(), 'lila');
            @chmod($secret, 0600);
            if ($postgres) {
                $e = static fn (string $v): string => addcslashes($v, '\\:');
                file_put_contents($secret, '*:*:*:' . $e(Config::$DB_USER) . ':' . $e(Config::$DB_PASSWORD) . "\n");
                putenv('PGPASSFILE=' . $secret);
                $dump = 'pg_dump --no-password --no-owner --no-privileges --host=' . escapeshellarg(Config::$DB_HOST) . ' --port=' . (int) Config::$DB_PORT
                    . ' --username=' . escapeshellarg(Config::$DB_USER) . ' --file=' . escapeshellarg($raw) . ' ' . escapeshellarg(Config::$DB_NAME);
            } else {
                file_put_contents($secret, "[client]\nuser=" . Config::$DB_USER . "\npassword=\"" . addcslashes(Config::$DB_PASSWORD, '\\"') . "\"\nhost=" . Config::$DB_HOST . "\nport=" . Config::$DB_PORT . "\n");
                $dump = 'mysqldump --defaults-extra-file=' . escapeshellarg($secret) . ' --single-transaction --quick --no-tablespaces --result-file=' . escapeshellarg($raw) . ' ' . escapeshellarg(Config::$DB_NAME);
            }
            // Not piped to gzip: the pipe would return gzip's exit code and hide a failed dump.
            $old = umask(0077);
            $code = $this->execShell($dump . ' && gzip -f ' . escapeshellarg($raw), false);
            umask($old);
            putenv('PGPASSFILE');
            @unlink($secret);
            if ($code !== 0) {
                @unlink($raw);
                $this->error($this->t("{$tool} falló.", "{$tool} failed."));
                return 1;
            }
            $pattern = "{$dir}/" . Config::$DB_NAME . '-*.sql.gz';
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

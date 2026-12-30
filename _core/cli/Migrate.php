<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Database;
use Core\Logger;

/**
 * `php cli.php migrate [--plan] [--fresh] [--quiet]`
 *
 * Creates the tables declared by `getSchema()` in app/models/*.php and adds new columns
 * to existing tables (never drops data). `--plan` previews changes without touching the DB.
 *
 * @link https://seip25.github.io/LilaPHP/database.html#migraciones
 */
class Migrate extends Command
{
    private static bool $autoMigrated = false;

    /**
     * Runs `php cli.php migrate`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php migrate --plan
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function run(array $args): int
    {
        $quiet = $this->hasFlag($args, 'quiet');
        $planOnly = $this->hasFlag($args, 'plan');
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');

        if (!$quiet) {
            $this->banner($planOnly ? $this->t('Plan de migraciones', 'Migration plan') : $this->t('Migraciones', 'Migrations'));
        }

        if (!$planOnly && in_array(Config::$DB_TYPE, ['mysql', 'pgsql'], true)) {
            $setup = new Database(dbName: '');
            if ($setup->getConnection() !== null) {
                $setup->createDatabase(Config::$DB_NAME);
            }
        }

        $db = new Database();
        if ($db->getConnection() === null) {
            $this->error($this->t('No se pudo conectar a la base (' . Config::$DB_TYPE . '). Revisá .env', 'Could not connect to the database (' . Config::$DB_TYPE . '). Check .env'));
            return 1;
        }

        $models = $this->discoverModels($quiet);

        if ($planOnly) {
            return $this->printPlan($db, $models);
        }

        if ($this->hasFlag($args, 'fresh', 'refresh')) {
            if (Config::$APP_ENV === 'production' && !$this->confirm($this->t('¿BORRAR todas las tablas en PRODUCCIÓN?', 'DROP all tables in PRODUCTION?'), false)) {
                return 1;
            }
            $db->dropAllTables();
            $this->warning($this->t('Tablas eliminadas.', 'Tables dropped.'));
        }

        $count = 0;
        foreach ($models as $item) {
            if ($db->createTable($item['table'], $item['schema'])) {
                $count++;
                if (!$quiet) {
                    $this->success($item['table']);
                }
            } else {
                $this->error($this->t("Falló la tabla {$item['table']} (ver storage/logs)", "Table {$item['table']} failed (see storage/logs)"));
            }
        }

        $this->success($this->t("{$count} tablas sincronizadas.", "{$count} tables synchronized."));
        return 0;
    }

    /**
     * Runs additive migrations once per process when `LILA_AUTO_MIGRATE=true`.
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public static function autoMigrate(): void
    {
        if (self::$autoMigrated) {
            return;
        }
        self::$autoMigrated = true;

        $enabled = filter_var(Config::get('LILA_AUTO_MIGRATE', false), FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return;
        }

        // php -S and PHP-FPM do not keep statics between requests: without this stamp every request would
        // re-inspect every table. Re-run only when models, seed, versions, the DB file or the desktop
        // session (DESKTOP_TOKEN changes on each launch) change.
        $stampFile = Config::storage('cache/auto-migrate.stamp');
        $fingerprint = self::autoMigrateFingerprint();
        if ($fingerprint !== null && is_file($stampFile) && trim((string) @file_get_contents($stampFile)) === $fingerprint) {
            return;
        }

        try {
            if (Config::isDesktop()) {
                \Core\Desktop::backupBeforeMigration();
            }
            $db = new Database();
            if ($db->getConnection() === null) {
                return;
            }
            $migrator = new self();
            foreach ($migrator->discoverModels(true) as $item) {
                $db->createTable($item['table'], $item['schema']);
            }
            if (Config::isDesktop()) {
                \Core\Desktop::autoSeedOnce();
            }
            if ($fingerprint !== null) {
                @mkdir(dirname($stampFile), 0775, true);
                @file_put_contents($stampFile, $fingerprint, LOCK_EX);
            }
        } catch (\Throwable $e) {
            Logger::error('LILA_AUTO_MIGRATE failed: ' . $e->getMessage());
        }
    }

    /**
     * Hash of everything that decides whether LILA_AUTO_MIGRATE has work to do (null: always run).
     *
     * @return string|null
     */
    private static function autoMigrateFingerprint(): ?string
    {
        $dbFile = Config::$DB_TYPE === 'sqlite' ? Config::$DB_FILE : '';
        if ($dbFile === ':memory:') {
            return null;
        }
        $parts = [
            LILAPHP_VERSION,
            Config::$DB_TYPE, Config::$DB_HOST, Config::$DB_NAME, $dbFile,
            // Deleting/replacing the SQLite file must migrate again (ctime = creation time on Windows).
            $dbFile !== '' && is_file($dbFile) ? @fileinode($dbFile) . ':' . (PHP_OS_FAMILY === 'Windows' ? @filectime($dbFile) : '') : 'no-file',
        ];
        $files = glob(Config::$DIR_APP . '/models/*.php') ?: [];
        if (Config::isDesktop()) {
            $files[] = Config::$DIR_PROJECT . '/desktop/seed.php';
            $files[] = Config::$DIR_PROJECT . '/desktop/desktop.json';
            $parts[] = Config::$DESKTOP_TOKEN;
        }
        foreach ($files as $file) {
            $parts[] = $file . '@' . (is_file($file) ? filemtime($file) . ':' . filesize($file) : '-');
        }
        return hash('sha256', implode('|', $parts));
    }

    /**
     * @param bool $quiet
     * @return array<int, array{class: string, table: string, schema: array<string, array<string, mixed>>}>
     */
    private function discoverModels(bool $quiet): array
    {
        $items = [];
        foreach (glob(Config::$DIR_APP . '/models/*.php') ?: [] as $file) {
            $class = 'Models\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            $ref = new \ReflectionClass($class);
            if ($ref->isAbstract() || !$ref->isSubclassOf(\Core\Model::class)) {
                continue;
            }

            $instance = new $class();
            $table = (fn () => $this->table)->call($instance);
            $schema = $class::getSchema();
            if (count($schema) <= 1) {
                if (!$quiet) {
                    $this->warning("{$class}: getSchema() " . $this->t('vacío, se omite.', 'is empty, skipped.'));
                }
                continue;
            }
            $schema += [
                'created_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
                'updated_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
            ];
            if ((fn () => $this->softDelete)->call($instance) && !isset($schema['deleted_at'])) {
                $schema['deleted_at'] = ['type' => 'timestamp', 'nullable' => true];
            }

            $items[] = ['class' => $class, 'table' => $table, 'schema' => $schema];
        }
        return $items;
    }

    /**
     * @param \Core\Database $db
     * @param array<int, array{class: string, table: string, schema: array<string, array<string, mixed>>}> $models
     * @return int
     */
    private function printPlan(Database $db, array $models): int
    {
        if ($models === []) {
            $this->info($this->t('No se encontraron modelos en app/models/.', 'No models found in app/models/.'));
            return 0;
        }

        $pending = 0;
        foreach ($models as $item) {
            $plan = $db->planTable($item['table'], $item['schema']);
            if ($plan['action'] === 'create') {
                $pending++;
                $this->line("  \033[32m+ CREATE TABLE\033[0m {$plan['table']} (" . count($plan['add_columns']) . ' ' . $this->t('columnas', 'columns') . ')');
            } elseif ($plan['action'] === 'alter') {
                $pending++;
                $this->line("  \033[33m~ ALTER TABLE\033[0m {$plan['table']}: + " . implode(', ', $plan['add_columns']));
            } else {
                $this->line("  \033[2m= {$plan['table']} (" . $this->t('sin cambios', 'up to date') . ")\033[0m");
            }
            if ($plan['extra_columns'] !== []) {
                $this->warning("  {$plan['table']}: " . $this->t('columnas extra en DB (no se borran): ', 'extra columns in DB (kept): ') . implode(', ', $plan['extra_columns']));
            }
        }

        $this->line();
        if ($pending === 0) {
            $this->success($this->t('La base de datos está al día.', 'Database is up to date.'));
        } else {
            $this->info($this->t("{$pending} cambio(s) pendiente(s). Ejecutá `migrate` para aplicar.", "{$pending} pending change(s). Run `migrate` to apply."));
        }
        return 0;
    }
}

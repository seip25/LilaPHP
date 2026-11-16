<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Database;

/**
 * `php cli.php migrate [--fresh] [--quiet]`
 *
 * Creates the tables declared by `getSchema()` in app/models/*.php and adds new columns
 * to existing tables (never drops data). `--fresh` drops every table first (asks unless --yes).
 */
class Migrate extends Command
{
    public function run(array $args): int
    {
        $quiet = $this->hasFlag($args, 'quiet');
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');

        if (!$quiet) {
            $this->banner($this->t('Migraciones', 'Migrations'));
        }

        if (in_array(Config::$DB_TYPE, ['mysql', 'pgsql'], true)) {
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

        if ($this->hasFlag($args, 'fresh', 'refresh')) {
            if (Config::$APP_ENV === 'production' && !$this->confirm($this->t('¿BORRAR todas las tablas en PRODUCCIÓN?', 'DROP all tables in PRODUCTION?'), false)) {
                return 1;
            }
            $db->dropAllTables();
            $this->warning($this->t('Tablas eliminadas.', 'Tables dropped.'));
        }

        $count = 0;
        foreach (glob(Config::$DIR_APP . '/models/*.php') ?: [] as $file) {
            $class = 'Models\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            $ref = new \ReflectionClass($class);
            if ($ref->isAbstract() || !$ref->isSubclassOf(\Models\BaseModel::class)) {
                continue;
            }

            $instance = new $class();
            $table = (fn () => $this->table)->call($instance);
            $schema = $class::getSchema();
            if (count($schema) <= 1) {
                $this->warning("{$class}: getSchema() " . $this->t('vacío, se omite.', 'is empty, skipped.'));
                continue;
            }
            $schema += [
                'created_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
                'updated_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
            ];
            if ((fn () => $this->softDelete)->call($instance) && !isset($schema['deleted_at'])) {
                $schema['deleted_at'] = ['type' => 'timestamp', 'nullable' => true];
            }

            if ($db->createTable($table, $schema)) {
                $count++;
                if (!$quiet) {
                    $this->success("{$table}");
                }
            } else {
                $this->error($this->t("Falló la tabla {$table} (ver storage/logs)", "Table {$table} failed (see storage/logs)"));
            }
        }

        $this->success($this->t("{$count} tablas sincronizadas.", "{$count} tables synchronized."));
        return 0;
    }
}

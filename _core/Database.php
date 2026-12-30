<?php

declare(strict_types=1);

namespace Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Ultralight Multi-Driver PDO Database Wrapper (`KISS & Performance First`).
 *
 * Supports SQLite, MySQL, and PostgreSQL with zero external dependencies.
 * Provides singleton connection pooling, prepared statement execution helpers,
 * atomic transactions, schema indexing, and simplified CRUD helpers.
 *
 * @link https://seip25.github.io/LilaPHP/database.html#consultas
 */
class Database
{
    private static ?PDO $instance = null;

    /** @var array<string, array<int, string>> Per-table created_at/updated_at columns (DB::insert stamping). */
    private static array $timestampCols = [];
    private ?PDO $db = null;

    private string $driver;
    private string $host;
    private string $dbName;
    private string $dbUser;
    private string $dbPassword;
    private int $port;
    private string $dbFile;

    /**
     * Initializes database connection parameters from Config.
     *
     * @param string|null $driver sqlite, mysql or pgsql. Default: DB_TYPE.
     * @param string|null $host Server.
     * @param string|null $dbUser User.
     * @param string|null $dbPassword Password.
     * @param string|null $dbName Database name.
     * @param int|null $port Port.
     * @param string|null $dbFile SQLite file, or ':memory:'.
     *
     * @example
     * ```php
     * $db = new Database(dbFile: ':memory:');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#configuracion
     */
    public function __construct(
        ?string $driver = null,
        ?string $host = null,
        ?string $dbUser = null,
        ?string $dbPassword = null,
        ?string $dbName = null,
        ?int $port = null,
        ?string $dbFile = null
    ) {
        $this->driver = $driver ?? Config::$DB_TYPE;
        $this->host = $host ?? Config::$DB_HOST;
        $this->dbUser = $dbUser ?? Config::$DB_USER;
        $this->dbPassword = $dbPassword ?? Config::$DB_PASSWORD;
        $this->dbName = $dbName ?? Config::$DB_NAME;
        $this->port = $port ?? Config::$DB_PORT;
        $this->dbFile = $dbFile ?? Config::$DB_FILE;

        $this->db = $this->connect();
    }

    /**
     * Returns a shared singleton PDO connection instance.
     *
     * @return \PDO|null Shared connection, or null when it could not connect.
     *
     * @link https://seip25.github.io/LilaPHP/database.html#configuracion
     */
    public static function getInstance(): ?PDO
    {
        if (self::$instance === null) {
            $db = new self();
            self::$instance = $db->getConnection();
        }
        return self::$instance;
    }

    /**
     * Returns the active PDO connection instance.
     *
     * @return \PDO|null PDO of this instance.
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public function getConnection(): ?PDO
    {
        return $this->db;
    }

    /**
     * Connects to the database driver with optimal PDO attributes.
     *
     * @return \PDO|null
     */
    private function connect(): ?PDO
    {
        try {
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            if ($this->driver === 'sqlite') {
                $dbFile = Config::absolute($this->dbFile);
                $dir = dirname($dbFile);
                if ($dbFile !== ':memory:' && !is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }

                $pdo = new PDO("sqlite:{$dbFile}", null, null, $options);
                // WAL: readers never block the writer. busy_timeout: wait instead of failing with "database is locked".
                $pdo->exec('PRAGMA journal_mode = WAL;');
                $pdo->exec('PRAGMA synchronous = NORMAL;');
                $pdo->exec('PRAGMA busy_timeout = 5000;');
                $pdo->exec('PRAGMA foreign_keys = ON;');
                $pdo->exec('PRAGMA cache_size = -8000;');
                return $pdo;
            }

            if ($this->driver === 'pgsql') {
                $name = $this->dbName !== '' ? $this->dbName : 'postgres'; // the one that always exists
                $dsn = "pgsql:host={$this->host};port={$this->port};dbname={$name}";
                return new PDO($dsn, $this->dbUser, $this->dbPassword, $options);
            }

            $dsn = empty($this->dbName)
                ? "mysql:host={$this->host};port={$this->port};charset=utf8mb4"
                : "mysql:host={$this->host};dbname={$this->dbName};port={$this->port};charset=utf8mb4";

            return new PDO($dsn, $this->dbUser, $this->dbPassword, $options);
        } catch (PDOException $e) {
            Logger::error('Database connection error: ' . $e->getMessage());
            if (PHP_SAPI === 'cli') {
                return null; // CLI commands report the failure themselves
            }
            throw Config::$DEBUG ? $e : new \RuntimeException('Database connection failed.', 500, $e);
        }
    }

    /**
     * Quotes an identifier for the active driver.
     *
     * @param string $name Identifier.
     * @return string
     */
    private function quote(string $name): string
    {
        $q = $this->driver === 'pgsql' ? '"' : '`';
        return $q . $name . $q;
    }

    /**
     * Creates a database if it does not exist (MySQL/PostgreSQL).
     *
     * @param string $name Identifier.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function createDatabase(string $name): bool
    {
        if ($this->driver === 'sqlite' || !$this->db) {
            return true;
        }
        try {
            $safeName = preg_replace('/[^a-zA-Z0-9_]/', '', $name);
            if ($safeName === '') {
                return false;
            }
            if ($this->driver === 'pgsql') {
                $exists = $this->db->query('SELECT 1 FROM pg_database WHERE datname = ' . $this->db->quote($safeName))->fetchColumn();
                if (!$exists) {
                    $this->db->exec("CREATE DATABASE \"{$safeName}\"");
                }
                return true;
            }
            $this->db->exec("CREATE DATABASE IF NOT EXISTS `{$safeName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Drops all user tables in the database.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function dropAllTables(): bool
    {
        if (!$this->db) {
            return false;
        }
        try {
            if ($this->driver === 'sqlite') {
                $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $t) {
                    $safeT = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$t);
                    if ($safeT !== '') {
                        $this->db->exec("DROP TABLE IF EXISTS `{$safeT}`");
                    }
                }
                return true;
            }

            if ($this->driver === 'pgsql') {
                $tables = $this->db->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $t) {
                    $safeT = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$t);
                    if ($safeT !== '') {
                        $this->db->exec("DROP TABLE IF EXISTS \"{$safeT}\" CASCADE");
                    }
                }
                return true;
            }

            $this->db->exec("SET FOREIGN_KEY_CHECKS = 0;");
            $tables = $this->db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $t) {
                $safeT = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$t);
                if ($safeT !== '') {
                    $this->db->exec("DROP TABLE IF EXISTS `{$safeT}`");
                }
            }
            $this->db->exec("SET FOREIGN_KEY_CHECKS = 1;");
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Creates a table from a schema definition and builds required indexes.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array $schema Columns, as returned by Model::getSchema().
     * @return bool
     *
     * @example
     * ```php
     * (new Database())->createTable('notes', Models\Note::getSchema());
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function createTable(string $table, array $schema): bool
    {
        if (!$this->db) {
            return false;
        }
        unset(self::$timestampCols[$table]);

        try {
            $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            if ($safeTable === '') {
                return false;
            }
            $qTable = $this->quote($safeTable);

            $cols = [];
            $indexes = [];
            $primaryKey = null;

            foreach ($schema as $name => $def) {
                $safeCol = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
                if ($safeCol === '') {
                    continue;
                }

                $type = strtolower($def['type'] ?? 'string');
                $sqlType = match ($type) {
                    'int', 'integer' => $this->driver === 'sqlite' ? 'INTEGER' : 'INT',
                    'bigint' => $this->driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
                    'decimal', 'money' => $this->driver === 'sqlite' ? 'NUMERIC' : 'DECIMAL(' . ($def['precision'] ?? 15) . ',' . ($def['scale'] ?? 2) . ')',
                    'date' => $this->driver === 'sqlite' ? 'TEXT' : 'DATE',
                    'json' => match ($this->driver) {
                        'mysql' => 'JSON',
                        'pgsql' => 'JSONB',
                        default => 'TEXT',
                    },
                    'string', 'varchar' => ($this->driver === 'sqlite' ? 'TEXT' : 'VARCHAR(' . ($def['length'] ?? 255) . ')'),
                    'text' => 'TEXT',
                    'timestamp', 'datetime' => ($this->driver === 'sqlite' ? 'DATETIME' : 'TIMESTAMP'),
                    'float', 'double' => match ($this->driver) {
                        'sqlite' => 'REAL',
                        'pgsql' => 'DOUBLE PRECISION',
                        default => 'DOUBLE',
                    },
                    'bool', 'boolean' => match ($this->driver) {
                        'sqlite' => 'INTEGER',
                        'pgsql' => 'BOOLEAN',
                        default => 'TINYINT(1)',
                    },
                    default => 'TEXT'
                };

                // A primary key can never be NULL: MySQL and PostgreSQL reject the table otherwise.
                $isKey = !empty($def['primaryKey']) || !empty($def['autoIncrement']);
                $nullPart = !$isKey && ($def['nullable'] ?? true) ? 'NULL' : 'NOT NULL';
                $defaultPart = '';
                if (array_key_exists('default', $def)) {
                    if ($def['default'] === 'CURRENT_TIMESTAMP') {
                        $defaultPart = 'DEFAULT CURRENT_TIMESTAMP';
                    } elseif ($def['default'] === null) {
                        $defaultPart = 'DEFAULT NULL';
                    } elseif ($this->driver === 'pgsql' && in_array($type, ['bool', 'boolean'], true)) {
                        $defaultPart = 'DEFAULT ' . ($def['default'] ? 'TRUE' : 'FALSE');
                    } else {
                        $value = is_bool($def['default']) ? (string) (int) $def['default'] : (string) $def['default'];
                        $quoted = $this->db?->quote($value) ?: "'" . str_replace("'", "''", $value) . "'";
                        // MySQL only takes a default for TEXT and JSON written as an expression.
                        $defaultPart = 'DEFAULT ' . ($this->driver === 'mysql' && in_array($sqlType, ['TEXT', 'JSON'], true) ? "({$quoted})" : $quoted);
                    }
                }

                $autoInc = '';
                if (!empty($def['autoIncrement'])) {
                    if ($this->driver === 'sqlite') {
                        $sqlType = 'INTEGER';
                        $autoInc = 'PRIMARY KEY AUTOINCREMENT';
                        $primaryKey = $safeCol;
                    } elseif ($this->driver === 'pgsql') {
                        $autoInc = 'GENERATED BY DEFAULT AS IDENTITY';
                        $primaryKey = $safeCol;
                    } else {
                        $autoInc = 'AUTO_INCREMENT';
                    }
                }

                if (!empty($def['primaryKey']) && $this->driver !== 'sqlite') {
                    $primaryKey = $safeCol;
                }

                $cols[] = trim($this->quote($safeCol) . " {$sqlType} {$nullPart} {$defaultPart} {$autoInc}");

                if (!empty($def['unique'])) {
                    $indexes[] = ['type' => 'UNIQUE', 'column' => $safeCol, 'name' => "uniq_{$safeTable}_{$safeCol}"];
                } elseif (!empty($def['index']) || in_array($safeCol, ['email', 'role', 'status', 'created_at', 'deleted_at', 'user_id', 'product_id'], true)) {
                    $indexes[] = ['type' => 'INDEX', 'column' => $safeCol, 'name' => "idx_{$safeTable}_{$safeCol}"];
                }
            }

            if ($primaryKey && $this->driver !== 'sqlite') {
                $cols[] = 'PRIMARY KEY (' . $this->quote($primaryKey) . ')';
            }

            $colsSql = implode(",\n  ", $cols);
            $engine = $this->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
            $createSql = "CREATE TABLE IF NOT EXISTS {$qTable} (\n  {$colsSql}\n){$engine};";
            $this->db->exec($createSql);
            $this->addMissingColumns($safeTable, $cols);

            foreach ($indexes as $idx) {
                if ($this->driver === 'sqlite' || $this->driver === 'pgsql') {
                    $uniqueKw = $idx['type'] === 'UNIQUE' ? 'UNIQUE' : '';
                    $qIdx = $this->quote($idx['name']);
                    $qCol = $this->quote($idx['column']);
                    $this->db->exec("CREATE {$uniqueKw} INDEX IF NOT EXISTS {$qIdx} ON {$qTable} ({$qCol});");
                } else {
                    $exists = $this->db->query("SHOW INDEX FROM `{$safeTable}` WHERE Key_name = '{$idx['name']}'")->fetch();
                    if (!$exists) {
                        $typeKw = $idx['type'] === 'UNIQUE' ? 'UNIQUE INDEX' : 'INDEX';
                        $this->db->exec("ALTER TABLE `{$safeTable}` ADD {$typeKw} `{$idx['name']}` (`{$idx['column']}`);");
                    }
                }
            }

            return true;
        } catch (\Throwable $e) {
            Logger::error("Table creation failed for `{$table}`: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Checks whether a table exists in the current database.
     *
     * @param string $table Table name (validated as an identifier).
     * @return bool
     *
     * @example
     * ```php
     * (new Database())->tableExists('users');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function tableExists(string $table): bool
    {
        if (!$this->db) {
            return false;
        }
        $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        if ($safeTable === '') {
            return false;
        }
        return match ($this->driver) {
            'sqlite' => (bool) $this->db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $this->db->quote($safeTable) . ' LIMIT 1')->fetchColumn(),
            'pgsql' => (bool) $this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = " . $this->db->quote($safeTable) . ' LIMIT 1')->fetchColumn(),
            default => (bool) $this->db->query('SHOW TABLES LIKE ' . $this->db->quote($safeTable))->fetchColumn(),
        };
    }

    /**
     * Returns lowercase column names currently present on `$table`.
     *
     * @param string $table Table name (validated as an identifier).
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function getColumns(string $table): array
    {
        if (!$this->db || !$this->tableExists($table)) {
            return [];
        }
        $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $cols = match ($this->driver) {
            'sqlite' => array_column($this->db->query('PRAGMA table_info(' . $this->quote($safeTable) . ')')->fetchAll(), 'name'),
            'pgsql' => $this->db->query('SELECT column_name FROM information_schema.columns WHERE table_name = ' . $this->db->quote($safeTable))->fetchAll(PDO::FETCH_COLUMN),
            default => array_column($this->db->query("SHOW COLUMNS FROM `{$safeTable}`")->fetchAll(), 'Field'),
        };
        return array_values(array_map('strtolower', array_map('strval', $cols)));
    }

    /**
     * Computes a non-destructive migration plan for `$table` without executing DDL.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array<string, array<string, mixed>> $schema Columns, as returned by Model::getSchema().
     * @return array{table: string, action: string, add_columns: array<int, string>, extra_columns: array<int, string>}
     *
     * @example
     * ```php
     * $plan = (new Database())->planTable('notes', Models\Note::getSchema());
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#migraciones
     */
    public function planTable(string $table, array $schema): array
    {
        $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table) ?: $table;
        $desired = [];
        foreach (array_keys($schema) as $name) {
            $col = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $name);
            if ($col !== '') {
                $desired[] = strtolower($col);
            }
        }

        if (!$this->tableExists($safeTable)) {
            return [
                'table' => $safeTable,
                'action' => 'create',
                'add_columns' => $desired,
                'extra_columns' => [],
            ];
        }

        $existing = $this->getColumns($safeTable);
        $add = array_values(array_diff($desired, $existing));
        $extra = array_values(array_diff($existing, $desired));

        return [
            'table' => $safeTable,
            'action' => $add !== [] ? 'alter' : 'ok',
            'add_columns' => $add,
            'extra_columns' => $extra,
        ];
    }

    /**
     * Adds columns declared in the model schema that do not exist yet in the table,
     * so `php cli.php migrate` evolves existing databases without data loss.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array<int, string> $columnDefs Column SQL fragments built by createTable()
     */
    private function addMissingColumns(string $table, array $columnDefs): void
    {
        $existing = $this->getColumns($table);
        $qTable = $this->quote($table);

        foreach ($columnDefs as $def) {
            if (!preg_match('/^[`"]?([A-Za-z0-9_]+)[`"]?/', $def, $m) || in_array(strtolower($m[1]), $existing, true)) {
                continue;
            }
            if (str_contains($def, 'AUTO') || str_contains($def, 'IDENTITY') || str_starts_with($def, 'PRIMARY')) {
                continue;
            }
            if ($this->driver === 'sqlite') {
                // SQLite cannot add NOT NULL columns without default, nor non-constant defaults.
                $def = str_replace('DEFAULT CURRENT_TIMESTAMP', '', $def);
                if (str_contains($def, 'NOT NULL') && !str_contains($def, 'DEFAULT')) {
                    $def = str_replace('NOT NULL', 'NULL', $def);
                }
            }
            $this->db->exec("ALTER TABLE {$qTable} ADD COLUMN {$def}");
            Logger::info("Column added: {$table}.{$m[1]}");
        }
    }

    /**
     * Validates and quotes a table/column identifier. Throws on anything that is not
     * `[A-Za-z_][A-Za-z0-9_]*` (optionally `table.column`), so array keys coming from user
     * input can never inject SQL through column names.
     *
     * @param string $name Identifier.
     * @return string The same name, when it is safe to use in SQL (throws otherwise).
     *
     * @example
     * ```php
     * $column = DB::ident($column);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function ident(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name)) {
            throw new \InvalidArgumentException("Invalid SQL identifier `{$name}`.");
        }
        $q = Config::$DB_TYPE === 'pgsql' ? '"' : '`';
        return $q . str_replace('.', "{$q}.{$q}", $name) . $q;
    }

    /**
     * Drops the shared connection (CLI driver switch, tests, desktop shutdown).
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function disconnect(): void
    {
        self::$instance = null;
        self::$timestampCols = [];
    }

    /**
     * Which of created_at/updated_at exist in `$table` (cached per process, cleared by createTable()/disconnect()).
     *
     * @param \PDO $pdo
     * @param string $table Table name (validated as an identifier).
     * @return array<int, string>
     */
    private static function timestampColumns(PDO $pdo, string $table): array
    {
        if (!isset(self::$timestampCols[$table])) {
            $safe = (string) preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            try {
                $cols = match ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                    'sqlite' => array_column($pdo->query('PRAGMA table_info(' . $pdo->quote($safe) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name'),
                    'pgsql' => $pdo->query('SELECT column_name FROM information_schema.columns WHERE table_name = ' . $pdo->quote($safe))->fetchAll(PDO::FETCH_COLUMN),
                    default => array_column($pdo->query("SHOW COLUMNS FROM `{$safe}`")->fetchAll(PDO::FETCH_ASSOC), 'Field'),
                };
                $cols = array_map(static fn ($c): string => strtolower((string) $c), $cols);
            } catch (\Throwable) {
                $cols = [];
            }
            self::$timestampCols[$table] = array_values(array_intersect(['created_at', 'updated_at'], $cols));
        }
        return self::$timestampCols[$table];
    }

    // --------------------------------------------------------------------------
    // Fluent Static Query Helpers (`DB::query`, `DB::fetch`, etc.)
    // --------------------------------------------------------------------------

    /**
     * Execute a prepared SQL query and return the PDOStatement.
     *
     * @param string $sql SQL with ? or :name placeholders. Never concatenate user input.
     * @param array $params Values for the placeholders.
     * @return \PDOStatement Executed statement.
     *
     * @example
     * ```php
     * $stmt = DB::query('SELECT * FROM notes WHERE id > ?', [10]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        $pdo = self::getInstance();
        if (!$pdo) {
            throw new \RuntimeException('Database connection is not available.');
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute(self::normalizeValues($params));
        return $stmt;
    }

    /**
     * Fetch a single row as an associative array.
     *
     * @param string $sql SQL with ? or :name placeholders. Never concatenate user input.
     * @param array $params Values for the placeholders.
     * @return array|null First row, or null.
     *
     * @example
     * ```php
     * $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function fetch(string $sql, array $params = []): ?array
    {
        $stmt = self::query($sql, $params);
        $result = $stmt->fetch();
        return $result !== false ? $result : null;
    }

    /**
     * Fetch all matching rows as an array of associative arrays.
     *
     * @param string $sql SQL with ? or :name placeholders. Never concatenate user input.
     * @param array $params Values for the placeholders.
     * @return array<int, array<string, mixed>> All the rows.
     *
     * @example
     * ```php
     * $notes = DB::fetchAll('SELECT * FROM notes WHERE user_id = ? ORDER BY id DESC', [Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::query($sql, $params);
        return $stmt->fetchAll();
    }

    /**
     * Fetch a single column value (scalar).
     *
     * @param string $sql SQL with ? or :name placeholders. Never concatenate user input.
     * @param array $params Values for the placeholders.
     * @param int $column Column index.
     * @return mixed Value of the first row.
     *
     * @example
     * ```php
     * $total = DB::fetchColumn('SELECT SUM(total) FROM sales');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function fetchColumn(string $sql, array $params = [], int $column = 0): mixed
    {
        $stmt = self::query($sql, $params);
        return $stmt->fetchColumn($column);
    }

    /**
     * Returns total matching rows count for a table.
     *
     * @param string $table Table name (validated as an identifier).
     * @param string $where Condition with placeholders, without the word WHERE.
     * @param array $params Values for the placeholders.
     * @return int
     *
     * @example
     * ```php
     * DB::count('notes', 'user_id = ?', [Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function count(string $table, string $where = '', array $params = []): int
    {
        $whereSql = $where !== '' ? " WHERE {$where}" : '';
        $sql = 'SELECT COUNT(*) FROM ' . self::ident($table) . $whereSql;
        return (int) self::fetchColumn($sql, $params);
    }

    /**
     * Checks if at least one matching record exists.
     *
     * @param string $table Table name (validated as an identifier).
     * @param string $where Condition with placeholders, without the word WHERE.
     * @param array $params Values for the placeholders.
     * @return bool
     *
     * @example
     * ```php
     * DB::exists('users', 'email = ?', [$email]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function exists(string $table, string $where = '', array $params = []): bool
    {
        return self::count($table, $where, $params) > 0;
    }

    /**
     * Insert a record into a table and return the last inserted ID.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array $data Column => value.
     * @return string|int Id of the new row.
     *
     * @example
     * ```php
     * $id = DB::insert('notes', ['title' => 'Hola', 'user_id' => Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function insert(string $table, array $data): int|string
    {
        $pdo = self::getInstance();
        if (!$pdo) {
            throw new \RuntimeException('Database connection is not available.');
        }

        if ($data === []) {
            throw new \InvalidArgumentException('DB::insert() requires at least one column.');
        }
        // Stamp created_at/updated_at in APP_TIMEZONE when the table has them: the column default
        // (SQLite CURRENT_TIMESTAMP) is UTC and mixed with local updated_at/deleted_at in the same row.
        if (!array_key_exists('created_at', $data) || !array_key_exists('updated_at', $data)) {
            $now = null;
            foreach (self::timestampColumns($pdo, $table) as $col) {
                if (!array_key_exists($col, $data)) {
                    $data[$col] = $now ??= date('Y-m-d H:i:s');
                }
            }
        }
        $keys = array_map('strval', array_keys($data));
        $fields = implode(', ', array_map([self::class, 'ident'], $keys));
        $placeholders = implode(', ', array_map(static fn (string $k): string => ':' . $k, $keys));

        $sql = 'INSERT INTO ' . self::ident($table) . " ({$fields}) VALUES ({$placeholders})";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(self::normalizeValues($data));

        return $pdo->lastInsertId();
    }

    /**
     * Inserts a record or updates it on unique/primary key duplicate.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array $data Column => value.
     * @param array<int, string> $updateFields Columns to update when the row exists (default: all of $data).
     * @param array<int, string> $conflictColumns Target key(s) for SQLite/PostgreSQL ON CONFLICT (defaults to `['id']` or first key)
     * @return string|int
     *
     * @example
     * ```php
     * DB::upsert('settings', ['key' => 'tema', 'value' => 'dark'], ['value'], ['key']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function upsert(string $table, array $data, array $updateFields = [], array $conflictColumns = []): int|string
    {
        $pdo = self::getInstance();
        if (!$pdo) {
            throw new \RuntimeException('Database connection is not available.');
        }

        if ($data === []) {
            throw new \InvalidArgumentException('DB::upsert() requires at least one column.');
        }

        $keys = array_map('strval', array_keys($data));
        $fields = implode(', ', array_map([self::class, 'ident'], $keys));
        $placeholders = implode(', ', array_map(static fn (string $k): string => ':' . $k, $keys));
        $targetUpdates = $updateFields !== [] ? $updateFields : $keys;
        $safeTable = self::ident($table);

        if (Config::$DB_TYPE === 'sqlite' || Config::$DB_TYPE === 'pgsql') {
            $conflictCols = $conflictColumns !== []
                ? $conflictColumns
                : (array_key_exists('id', $data) ? ['id'] : [$keys[0]]);
            $conflictSql = implode(', ', array_map([self::class, 'ident'], $conflictCols));
            $updates = implode(', ', array_map(static fn (string $k): string => self::ident($k) . ' = excluded.' . self::ident($k), $targetUpdates));
            $sql = "INSERT INTO {$safeTable} ({$fields}) VALUES ({$placeholders}) ON CONFLICT ({$conflictSql}) DO UPDATE SET {$updates}";
        } else {
            $updates = implode(', ', array_map(static fn (string $k): string => self::ident($k) . ' = VALUES(' . self::ident($k) . ')', $targetUpdates));
            $sql = "INSERT INTO {$safeTable} ({$fields}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE {$updates}";
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute(self::normalizeValues($data));

        return $pdo->lastInsertId() ?: $stmt->rowCount();
    }

    /**
     * Update records in a table matching a WHERE clause.
     *
     * @param string $table Table name (validated as an identifier).
     * @param array $data Column => value.
     * @param string $where Condition with placeholders, without the word WHERE.
     * @param array $whereParams Values for the condition.
     * @return int Affected rows.
     *
     * @example
     * ```php
     * DB::update('notes', ['title' => 'Nuevo'], 'id = ?', [$id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $pdo = self::getInstance();
        if (!$pdo) {
            throw new \RuntimeException('Database connection is not available.');
        }

        $setParts = [];
        $params = [];
        $positional = array_is_list($whereParams) && $whereParams !== [];
        foreach ($data as $key => $val) {
            $key = (string) $key;
            if ($positional) {
                $setParts[] = self::ident($key) . ' = ?';
                $params[] = $val;
            } else {
                $setParts[] = self::ident($key) . ' = :set_' . $key;
                $params['set_' . $key] = $val;
            }
        }

        $sql = 'UPDATE ' . self::ident($table) . ' SET ' . implode(', ', $setParts) . " WHERE {$where}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(self::normalizeValues($positional ? array_merge($params, $whereParams) : array_merge($params, $whereParams)));

        return $stmt->rowCount();
    }

    /**
     * Delete records from a table matching a WHERE clause.
     *
     * @param string $table Table name (validated as an identifier).
     * @param string $where Condition with placeholders, without the word WHERE.
     * @param array $whereParams Values for the condition.
     * @return int Affected rows.
     *
     * @example
     * ```php
     * DB::delete('notes', 'id = ? AND user_id = ?', [$id, Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function delete(string $table, string $where, array $whereParams = []): int
    {
        $sql = 'DELETE FROM ' . self::ident($table) . " WHERE {$where}";
        $stmt = self::query($sql, $whereParams);
        return $stmt->rowCount();
    }

    /**
     * Execute a callback inside an atomic database transaction.
     *
     * @param callable $callback Everything inside is saved, or nothing when it throws.
     * @return mixed What the callback returns.
     *
     * @example
     * ```php
     * DB::transaction(function () use ($order, $items) {
     *     $id = DB::insert('orders', $order);
     *     foreach ($items as $item) { DB::insert('order_items', ['order_id' => $id] + $item); }
     * });
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::getInstance();
        if (!$pdo) {
            throw new \RuntimeException('Database connection is not available.');
        }

        if ($pdo->inTransaction()) {
            return $callback($pdo); // nested call: join the outer transaction
        }

        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (HaltResponse $halt) {
            // A response was sent from inside the callback (redirect, json): the work succeeded.
            $pdo->commit();
            throw $halt;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * PDO cannot bind PHP booleans/arrays reliably across drivers: cast them.
     *
     * @param array<int|string, mixed> $values
     * @return array<int|string, mixed>
     */
    private static function normalizeValues(array $values): array
    {
        foreach ($values as $k => $v) {
            if (is_bool($v)) {
                $values[$k] = $v ? 1 : 0;
            } elseif (is_array($v) || (is_object($v) && !method_exists($v, '__toString'))) {
                $values[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif ($v instanceof \DateTimeInterface) {
                $values[$k] = $v->format('Y-m-d H:i:s');
            }
        }
        return $values;
    }

    /**
     * Return the last inserted row ID.
     *
     * @return string|false
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    public static function lastInsertId(): string|false
    {
        return self::getInstance()?->lastInsertId() ?? false;
    }
}

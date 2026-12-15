<?php

declare(strict_types=1);

namespace Core;

use JsonSerializable;
use ReflectionClass;
use ReflectionProperty;

/**
 * Abstract Base Model for LilaPHP entities.
 *
 * Provides automated CRUD database interaction, schema introspection for migrations,
 * JSON serialization, and integrated validation (`Core\Validate`).
 */
abstract class Model implements JsonSerializable
{
    protected string $table = '';
    protected string $primaryKey = 'id';
    protected array $rules = [];
    protected array $attributes = [];
    protected bool $softDelete = true;

    /**
     * Initializes model instance with optional attribute data.
     *
     * @param array<string, mixed> $data
     */
    public function __construct(array $data = [])
    {
        if ($this->table === '') {
            $ref = new ReflectionClass($this);
            $this->table = strtolower($ref->getShortName()) . 's';
        }

        $this->fill($data);
    }

    /**
     * Populates model attributes from an array.
     *
     * @param array<string, mixed> $data
     */
    public function fill(array $data): self
    {
        foreach ($data as $key => $value) {
            $this->attributes[$key] = $value;
            if (property_exists($this, $key)) {
                $this->$key = $value;
            }
        }

        return $this;
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? ($this->$name ?? null);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
        if (property_exists($this, $name)) {
            $this->$name = $value;
        }
    }

    /**
     * Converts the model attributes into an associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->attributes;
        $ref = new ReflectionClass($this);
        foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED) as $prop) {
            $name = $prop->getName();
            if ($name !== 'table' && $name !== 'primaryKey' && $name !== 'rules' && $name !== 'attributes' && $name !== 'softDelete') {
                $data[$name] = $prop->getValue($this);
            }
        }
        return $data;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Validates current model attributes against defined rules.
     *
     * @return array<string, array<int, string>>
     */
    public function validate(): array
    {
        return Validate::check($this->toArray(), $this->rules);
    }

    /**
     * Validates and halts execution with JSON 422 error if rules fail.
     */
    public function assertValid(): void
    {
        $errors = $this->validate();
        if (!empty($errors)) {
            Response::error('Model validation failure', 422, $errors);
        }
    }

    /**
     * Extracts trailing clauses (GROUP BY, ORDER BY, LIMIT) from a WHERE string.
     *
     * @return array{0: string, 1: string}
     */
    protected static function extractClauses(string $where): array
    {
        $clauses = '';
        if (preg_match('/^(.*?)(?:\s+((?:GROUP BY|ORDER BY|LIMIT)\s+.*))$/is', $where, $matches)) {
            $where = $matches[1];
            $clauses = ' ' . $matches[2];
        }
        return [trim($where) ?: '1=1', $clauses];
    }

    /**
     * Finds a record by its primary key ID.
     */
    public static function find(int|string $id, bool $withTrashed = false): ?static
    {
        $instance = new static();
        $qTable = Database::ident($instance->table);
        $qPk = Database::ident($instance->primaryKey);
        $whereClause = "{$qPk} = ?";
        if ($instance->softDelete && !$withTrashed) {
            $whereClause .= ' AND ' . Database::ident('deleted_at') . ' IS NULL';
        }
        $sql = "SELECT * FROM {$qTable} WHERE {$whereClause} LIMIT 1";
        $row = Database::fetch($sql, [$id]);

        return $row !== null ? (new static($row)) : null;
    }

    /**
     * Retrieves all records from the model's table matching optional conditions.
     *
     * @param array<int, mixed> $params
     * @return static[]
     */
    public static function all(string $where = '1=1', array $params = [], bool $withTrashed = false, ?int $limit = null): array
    {
        $instance = new static();
        $qTable = Database::ident($instance->table);
        [$whereCore, $trailingClauses] = static::extractClauses($where);

        $whereClause = "({$whereCore})";
        if ($instance->softDelete && !$withTrashed) {
            $whereClause .= ' AND ' . Database::ident('deleted_at') . ' IS NULL';
        }
        $sql = "SELECT * FROM {$qTable} WHERE {$whereClause}{$trailingClauses}";
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(0, $limit);
        }
        $rows = Database::fetchAll($sql, $params);

        return array_map(static fn (array $row): static => new static($row), $rows);
    }

    /**
     * Retrieves all records including soft-deleted ones.
     *
     * @param array<int, mixed> $params
     * @return static[]
     */
    public static function withTrashed(string $where = '1=1', array $params = []): array
    {
        return static::all($where, $params, true);
    }

    /**
     * Retrieves only soft-deleted records.
     *
     * @param array<int, mixed> $params
     * @return static[]
     */
    public static function onlyTrashed(string $where = '1=1', array $params = []): array
    {
        $instance = new static();
        $qTable = Database::ident($instance->table);
        [$whereCore, $trailingClauses] = static::extractClauses($where);

        $whereClause = "({$whereCore}) AND " . Database::ident('deleted_at') . ' IS NOT NULL';
        $sql = "SELECT * FROM {$qTable} WHERE {$whereClause}{$trailingClauses}";
        $rows = Database::fetchAll($sql, $params);

        return array_map(static fn (array $row): static => new static($row), $rows);
    }

    /**
     * Saves (inserts or updates) the current model instance in the database.
     */
    public function save(): bool
    {
        $data = $this->toArray();
        unset($data['table'], $data['primaryKey'], $data['rules'], $data['attributes'], $data['softDelete']);

        foreach (['created_at', 'updated_at', 'deleted_at'] as $tsField) {
            if (array_key_exists($tsField, $data) && $data[$tsField] === null) {
                unset($data[$tsField]);
            }
        }

        // Only persist columns declared in the schema (prevents mass-assignment / SQL injection via keys).
        $columns = array_keys(static::getSchema());
        if (count($columns) > 1) {
            $columns = array_merge($columns, ['created_at', 'updated_at', 'deleted_at']);
            $data = array_intersect_key($data, array_flip($columns));
        }

        $pk = $this->primaryKey;
        $id = $data[$pk] ?? null;

        if ($id !== null && self::find($id, true) !== null) {
            unset($data[$pk], $data['created_at']);
            if (in_array('updated_at', $columns, true)) {
                $data['updated_at'] = date('Y-m-d H:i:s');
            }
            $updated = Database::update($this->table, $data, Database::ident($pk) . ' = ?', [$id]);
            return $updated >= 0;
        }

        // Stamp timestamps in PHP (APP_TIMEZONE) like updates/soft-deletes do: SQLite's DEFAULT CURRENT_TIMESTAMP
        // is always UTC, which mixed UTC created_at with local updated_at/deleted_at in the same row.
        if (in_array('created_at', $columns, true)) {
            $now = date('Y-m-d H:i:s');
            $data['created_at'] ??= $now;
            $data['updated_at'] ??= $now;
        }

        $insertedId = Database::insert($this->table, $data);
        if ($insertedId !== false && $insertedId !== '0') {
            $this->$pk = $insertedId;
            $this->attributes[$pk] = $insertedId;
            return true;
        }

        return $insertedId !== false;
    }

    /**
     * Paginates records from database with automatic URL query filtering & optional caching.
     *
     * @param array<string, mixed> $customFilters
     * @return array{data: static[], meta: array<string, mixed>}
     */
    public static function paginate(array $customFilters = [], int $cacheTtl = 0, bool $withTrashed = false): array
    {
        $instance = new static();
        $table = $instance->table;
        $pk = $instance->primaryKey;

        $page = max(1, (int) (Request::input('page', 1)));
        $perPage = min(100, max(1, (int) (Request::input('per_page', 15))));
        $offset = ($page - 1) * $perPage;

        $rawSort = (string) Request::input('sort', $pk);
        $sort = preg_replace('/[^a-zA-Z0-9_]/', '', $rawSort);
        $sortable = array_keys(static::getSchema());
        if ($sort === '' || (count($sortable) > 1 && !in_array($sort, $sortable, true))) {
            $sort = $pk;
        }
        $order = strtoupper((string) Request::input('order', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        $where = ['1=1'];
        $params = [];

        if ($instance->softDelete && !$withTrashed) {
            $where[] = Database::ident('deleted_at') . ' IS NULL';
        }

        $startDate = Request::input('start_date', Request::input('created_at_from'));
        $endDate = Request::input('end_date', Request::input('created_at_to'));

        if (!empty($startDate)) {
            $where[] = Database::ident('created_at') . ' >= ?';
            $params[] = $startDate . (strlen((string) $startDate) === 10 ? ' 00:00:00' : '');
        }

        if (!empty($endDate)) {
            $where[] = Database::ident('created_at') . ' <= ?';
            $params[] = $endDate . (strlen((string) $endDate) === 10 ? ' 23:59:59' : '');
        }

        foreach ($customFilters as $col => $val) {
            if (is_array($val) && !empty($val)) {
                $cleanCol = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $col);
                $placeholders = implode(', ', array_fill(0, count($val), '?'));
                $where[] = Database::ident($cleanCol) . " IN ({$placeholders})";
                foreach ($val as $v) {
                    $params[] = $v;
                }
            } elseif ($val !== null && $val !== '' && !is_array($val)) {
                $cleanCol = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $col);
                $where[] = Database::ident($cleanCol) . ' = ?';
                $params[] = $val;
            }
        }

        $whereClause = implode(' AND ', $where);
        $cacheKey = "paginate:{$table}:" . md5($whereClause . json_encode($params) . "{$sort}:{$order}:{$page}:{$perPage}");

        $qTable = Database::ident($table);
        $qSort = Database::ident($sort);
        $executor = static function () use ($qTable, $whereClause, $params, $qSort, $order, $perPage, $offset, $page): array {
            $countSql = "SELECT COUNT(*) as total FROM {$qTable} WHERE {$whereClause}";
            $countRow = Database::fetch($countSql, $params);
            $total = (int) ($countRow['total'] ?? 0);

            $dataSql = "SELECT * FROM {$qTable} WHERE {$whereClause} ORDER BY {$qSort} {$order} LIMIT {$perPage} OFFSET {$offset}";
            $rows = Database::fetchAll($dataSql, $params);

            return [
                'data' => $rows,
                'meta' => [
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => (int) ceil($total / $perPage),
                ],
            ];
        };

        $raw = $cacheTtl > 0 ? Cache::remember($cacheKey, $cacheTtl, $executor) : $executor();
        $raw['data'] = array_map(static fn (array $row): static => new static($row), $raw['data']);
        return $raw;
    }

    /**
     * Deletes the current record (soft delete by default, hard delete if $force is true).
     */
    public function delete(bool $force = false): bool
    {
        $pk = $this->primaryKey;
        $id = $this->$pk ?? ($this->attributes[$pk] ?? null);
        if ($id === null) {
            return false;
        }

        $qPk = Database::ident($pk);
        if ($this->softDelete && !$force) {
            $now = date('Y-m-d H:i:s');
            $this->deleted_at = $now;
            $this->attributes['deleted_at'] = $now;
            return Database::update($this->table, ['deleted_at' => $now], "{$qPk} = ?", [$id]) >= 0;
        }

        return Database::delete($this->table, "{$qPk} = ?", [$id]) > 0;
    }

    public function forceDelete(): bool
    {
        return $this->delete(true);
    }

    public function restore(): bool
    {
        if (!$this->softDelete) {
            return false;
        }
        $pk = $this->primaryKey;
        $id = $this->$pk ?? ($this->attributes[$pk] ?? null);
        if ($id === null) {
            return false;
        }

        $this->deleted_at = null;
        $this->attributes['deleted_at'] = null;
        return Database::update($this->table, ['deleted_at' => null], Database::ident($pk) . ' = ?', [$id]) >= 0;
    }

    /**
     * Returns the table schema definition for database migration commands.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getSchema(): array
    {
        return [
            'id' => [
                'type' => 'int',
                'unsigned' => true,
                'nullable' => false,
                'autoIncrement' => true,
                'primaryKey' => true,
            ],
        ];
    }
}

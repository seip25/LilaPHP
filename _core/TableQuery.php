<?php

declare(strict_types=1);

namespace Core;

/**
 * Safe URL-driven search, filters, sorting and pagination for tables and APIs.
 *
 *   $tq = TableQuery::fromRequest([
 *       'searchable' => ['name', 'email'],
 *       'sortable'   => ['id', 'name', 'created_at'],
 *       'filters'    => ['status' => 'status', 'from' => ['column' => 'created_at', 'op' => '>=']],
 *   ]);
 *   $result = $tq->paginate('users');   // ['data' => [...], 'meta' => [...]]
 *   $rows   = $tq->all('users');        // for CSV exports
 */
class TableQuery
{
    private const ALLOWED_OPS = ['=', '!=', '<', '<=', '>', '>=', 'LIKE'];

    public string $q = '';
    public string $sort = 'id';
    public string $dir = 'desc';
    public int $page = 1;
    public int $perPage = 20;
    /** @var array<string, string> */
    public array $activeFilters = [];

    /** @var array<int, string> */
    private array $searchable = [];
    /** @var array<int, string> */
    private array $sortable = [];
    /** @var array<string, array{column: string, op: string}> */
    private array $filterDefs = [];
    private bool $softDelete = false;

    private function __construct()
    {
    }

    /**
     * Parses query parameters using explicit whitelists (`searchable`, `sortable`, `filters`).
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed>|null $query
     */
    public static function fromRequest(array $options = [], ?array $query = null): self
    {
        $query ??= $_GET;
        $instance = new self();

        $instance->searchable = array_values(array_map('strval', (array) ($options['searchable'] ?? [])));
        $instance->sortable = array_values(array_map('strval', (array) ($options['sortable'] ?? [])));
        $instance->softDelete = (bool) ($options['softDelete'] ?? false);

        $defaultSort = (string) ($options['defaultSort'] ?? ($instance->sortable[0] ?? 'id'));
        $defaultDir = strtolower((string) ($options['defaultDir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $q = trim((string) ($query['q'] ?? ''));
        $instance->q = str_replace("\0", '', $q);

        $requestedSort = (string) ($query['sort'] ?? '');
        $instance->sort = ($requestedSort !== '' && in_array($requestedSort, $instance->sortable, true))
            ? $requestedSort
            : $defaultSort;

        $requestedDir = strtolower((string) ($query['dir'] ?? ''));
        $instance->dir = in_array($requestedDir, ['asc', 'desc'], true) ? $requestedDir : $defaultDir;

        $defaultPerPage = max(1, (int) ($options['perPage'] ?? 20));
        $maxPerPage = max($defaultPerPage, (int) ($options['maxPerPage'] ?? 100));
        $perPage = isset($query['per_page']) ? (int) $query['per_page'] : $defaultPerPage;
        $instance->perPage = max(1, min($maxPerPage, $perPage));

        $instance->page = max(1, (int) ($query['page'] ?? 1));

        foreach ((array) ($options['filters'] ?? []) as $param => $def) {
            $paramName = (string) $param;
            if (is_string($def)) {
                $col = $def;
                $op = '=';
            } elseif (is_array($def) && isset($def['column'])) {
                $col = (string) $def['column'];
                $op = strtoupper((string) ($def['op'] ?? '='));
            } else {
                continue;
            }
            if (!in_array($op, self::ALLOWED_OPS, true)) {
                $op = '=';
            }
            $instance->filterDefs[$paramName] = ['column' => $col, 'op' => $op];

            if (isset($query[$paramName]) && is_scalar($query[$paramName])) {
                $val = trim(str_replace("\0", '', (string) $query[$paramName]));
                if ($val !== '') {
                    $instance->activeFilters[$paramName] = $val;
                }
            }
        }

        return $instance;
    }

    /**
     * Executes a paginated query and returns `['data' => [...], 'meta' => [...]]`.
     *
     * @param string|array<int, string> $columns
     * @param array<int, mixed> $baseParams
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function paginate(string $table, string|array $columns = '*', ?string $baseWhere = null, array $baseParams = [], ?Database $db = null): array
    {
        $safeTable = Database::ident($table);
        $selectCols = $this->compileColumns($columns);
        [$whereSql, $params] = $this->buildWhere($baseWhere, $baseParams);
        $orderSql = $this->buildOrderBy();

        $total = (int) $this->fetchColumn($db, "SELECT COUNT(*) FROM {$safeTable} {$whereSql}", $params);
        $lastPage = max(1, (int) ceil($total / $this->perPage));
        $page = min($this->page, $lastPage);
        $offset = ($page - 1) * $this->perPage;

        $rows = $this->fetchAll(
            $db,
            "SELECT {$selectCols} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT ? OFFSET ?",
            array_merge($params, [$this->perPage, $offset])
        );

        return [
            'data' => $rows,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $this->perPage,
                'last_page' => $lastPage,
                'q' => $this->q,
                'sort' => $this->sort,
                'dir' => $this->dir,
                'filters' => $this->activeFilters,
            ],
        ];
    }

    /**
     * Returns all matching rows without pagination (useful for CSV exports).
     *
     * @param string|array<int, string> $columns
     * @param array<int, mixed> $baseParams
     * @return array<int, array<string, mixed>>
     */
    public function all(string $table, string|array $columns = '*', ?string $baseWhere = null, array $baseParams = [], int $limit = 10000, ?Database $db = null): array
    {
        $safeTable = Database::ident($table);
        $selectCols = $this->compileColumns($columns);
        [$whereSql, $params] = $this->buildWhere($baseWhere, $baseParams);
        $orderSql = $this->buildOrderBy();
        $limit = max(1, $limit);

        return $this->fetchAll(
            $db,
            "SELECT {$selectCols} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT ?",
            array_merge($params, [$limit])
        );
    }

    /**
     * @param array<int, mixed> $baseParams
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function buildWhere(?string $baseWhere, array $baseParams): array
    {
        $clauses = [];
        $params = [];

        if ($baseWhere !== null && trim($baseWhere) !== '') {
            $clauses[] = '(' . $baseWhere . ')';
            $params = array_values($baseParams);
        }

        if ($this->softDelete) {
            $clauses[] = Database::ident('deleted_at') . ' IS NULL';
        }

        if ($this->q !== '' && $this->searchable !== []) {
            $pattern = '%' . self::escapeLike($this->q) . '%';
            $parts = [];
            foreach ($this->searchable as $col) {
                $parts[] = Database::ident($col) . " LIKE ? ESCAPE '\\'";
                $params[] = $pattern;
            }
            $clauses[] = '(' . implode(' OR ', $parts) . ')';
        }

        foreach ($this->activeFilters as $param => $value) {
            $def = $this->filterDefs[$param] ?? null;
            if ($def === null) {
                continue;
            }
            $ident = Database::ident($def['column']);
            if ($def['op'] === 'LIKE') {
                $clauses[] = "{$ident} LIKE ? ESCAPE '\\'";
                $params[] = '%' . self::escapeLike($value) . '%';
            } else {
                $clauses[] = "{$ident} {$def['op']} ?";
                $params[] = $value;
            }
        }

        $whereSql = $clauses !== [] ? 'WHERE ' . implode(' AND ', $clauses) : '';
        return [$whereSql, $params];
    }

    private function buildOrderBy(): string
    {
        $col = Database::ident($this->sort);
        $dir = strtoupper($this->dir) === 'ASC' ? 'ASC' : 'DESC';
        return "ORDER BY {$col} {$dir}";
    }

    /**
     * @param string|array<int, string> $columns
     */
    private function compileColumns(string|array $columns): string
    {
        if (is_string($columns)) {
            $trimmed = trim($columns);
            if ($trimmed === '' || $trimmed === '*') {
                return '*';
            }
            $columns = array_map('trim', explode(',', $trimmed));
        }

        $safe = [];
        foreach ($columns as $col) {
            $col = trim((string) $col);
            if ($col === '*') {
                return '*';
            }
            if ($col !== '') {
                $safe[] = Database::ident($col);
            }
        }
        return $safe !== [] ? implode(', ', $safe) : '*';
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function fetchAll(?Database $db, string $sql, array $params): array
    {
        if ($db === null) {
            return Database::fetchAll($sql, $params);
        }
        $pdo = $db->getConnection();
        if ($pdo === null) {
            return [];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<int, mixed> $params
     */
    private function fetchColumn(?Database $db, string $sql, array $params): mixed
    {
        if ($db === null) {
            return Database::fetchColumn($sql, $params);
        }
        $pdo = $db->getConnection();
        if ($pdo === null) {
            return 0;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}

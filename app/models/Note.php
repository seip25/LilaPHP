<?php

declare(strict_types=1);

namespace Models;

/**
 * Example model used by the panel demo (app/pages/panel/notas).
 * `php cli.php migrate` creates/updates the table from getSchema().
 */
class Note extends BaseModel
{
    protected string $table = 'notes';

    protected array $rules = [
        'title' => 'required|max_length:120',
        'body' => 'max_length:5000',
    ];

    public static function getSchema(): array
    {
        return [
            'id' => ['type' => 'int', 'autoIncrement' => true, 'primaryKey' => true, 'nullable' => false],
            'user_id' => ['type' => 'int', 'nullable' => false, 'index' => true],
            'title' => ['type' => 'string', 'length' => 120, 'nullable' => false],
            'body' => ['type' => 'text', 'nullable' => true],
            'done' => ['type' => 'bool', 'nullable' => false, 'default' => 0],
            'created_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
            'updated_at' => ['type' => 'timestamp', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
            'deleted_at' => ['type' => 'timestamp', 'nullable' => true],
        ];
    }

    /**
     * Notes of a user, newest first.
     *
     * @return array<int, static>
     */
    public static function ofUser(int|string $userId): array
    {
        return static::all('user_id = ? ORDER BY id DESC', [$userId]);
    }
}

<?php

declare(strict_types=1);

/**
 * Demo REST resource (static data, no database needed).
 *
 *   GET    /api/users       list
 *   GET    /api/users/2     one (trailing segment → param('id'))
 *   POST   /api/users       validate + create
 *   DELETE /api/users/2     delete
 *
 * Any other verb gets an automatic 405 with the `Allow` header.
 */

use Core\Request;
use Core\Response;
use Core\Validate;

$users = [
    ['id' => 1, 'name' => 'Alice Johnson', 'email' => 'alice@example.com', 'role' => 'admin'],
    ['id' => 2, 'name' => 'Bob Smith', 'email' => 'bob@example.com', 'role' => 'user'],
    ['id' => 3, 'name' => 'Carol Danvers', 'email' => 'carol@example.com', 'role' => 'user'],
];

Request::GET(['cache' => 30], function () use ($users) {
    $id = param('id');
    if ($id === null) {
        return ['status' => 'success', 'count' => count($users), 'data' => $users];
    }
    foreach ($users as $user) {
        if ((string) $user['id'] === $id) {
            return ['status' => 'success', 'data' => $user];
        }
    }
    Response::error("User `{$id}` not found", 404);
});

Request::POST(function () use ($users) {
    $body = Validate::assert(input(), [
        'name' => 'required|min_length:2',
        'email' => 'required|email',
        'role' => 'in:admin,user',
    ]);

    Response::json(['status' => 'success', 'data' => ['id' => count($users) + 1] + $body + ['role' => 'user']], 201);
});

Request::DELETE(function () {
    $id = param('id') ?? Response::error('User id is required', 400);
    return ['status' => 'success', 'message' => "User `{$id}` deleted"];
});

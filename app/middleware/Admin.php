<?php

declare(strict_types=1);

namespace Middleware;

/**
 * Requires a logged-in user with role `admin`.
 */
class Admin
{
    public static function handle(): bool
    {
        \Core\Auth::require('/login');
        return (\Core\Auth::user()['role'] ?? '') === 'admin';
    }
}

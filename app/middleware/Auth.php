<?php

declare(strict_types=1);

namespace Middleware;

/**
 * Requires a logged-in user.
 *
 *   page(['middleware' => [Middleware\Auth::class]]);         // pages → redirect to /login
 *   Request::GET([Middleware\Auth::class], fn () => [...]);   // API → 401 JSON
 */
class Auth
{
    public static function handle(): bool
    {
        \Core\Auth::require('/login');
        return true;
    }
}

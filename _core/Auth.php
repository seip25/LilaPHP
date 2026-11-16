<?php

declare(strict_types=1);

namespace Core;

/**
 * Session authentication for the `users` table (or any table with email + password).
 *
 *   if (Auth::attempt($email, $password)) redirect('/panel');
 *   Auth::user();   // current user array (without password) or null
 *   Auth::id();
 *   Auth::logout();
 *
 * Protect pages with `page(['middleware' => [Middleware\Auth::class]])`.
 * Brute force protection: 5 failed attempts per email+IP lock the login for 60 seconds.
 */
class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function reset(): void
    {
        self::$user = null;
        self::$loaded = false;
    }

    /**
     * Verifies credentials and logs the user in.
     */
    public static function attempt(string $email, string $password, string $table = 'users', int $maxAttempts = 5, int $lockSeconds = 60): bool
    {
        $email = strtolower(trim($email));
        $throttleKey = 'login:' . sha1($email . '|' . Request::ip());

        if ((int) Cache::get($throttleKey, 0) >= $maxAttempts) {
            throw new HttpException(429, Config::$APP_LANG === 'en'
                ? "Too many attempts. Try again in {$lockSeconds} seconds."
                : "Demasiados intentos. Probá de nuevo en {$lockSeconds} segundos.");
        }

        $row = Database::fetch('SELECT * FROM ' . Database::ident($table) . ' WHERE LOWER(email) = ? LIMIT 1', [$email]);
        $hash = (string) ($row['password'] ?? '');

        // Always run password_verify to keep timing similar for unknown emails.
        $valid = password_verify($password, $hash !== '' ? $hash : '$2y$10$usesomesillystringforsalt$1234567890123456789012345');

        if ($row === null || !$valid || !empty($row['deleted_at'])) {
            Cache::increment($throttleKey, $lockSeconds);
            return false;
        }

        Cache::delete($throttleKey);

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Database::update($table, ['password' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$row['id']]);
        }

        self::login($row);
        return true;
    }

    /**
     * Logs a user in (regenerates the session id to prevent fixation).
     *
     * @param array<string, mixed> $user
     */
    public static function login(array $user): void
    {
        unset($user['password']);
        Session::regenerate();
        Session::set('_auth_id', $user['id'] ?? null);
        Session::set('_auth_user', $user);
        Session::set('_session_changed', true);
        Response::header('X-Bluebird-Session', 'changed');
        self::$user = $user;
        self::$loaded = true;
    }

    public static function logout(): void
    {
        Session::forget('_auth_id');
        Session::forget('_auth_user');
        Session::regenerate();
        Session::set('_session_changed', true);
        Response::header('X-Bluebird-Session', 'changed');
        self::$user = null;
        self::$loaded = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            if (Session::hasCookie()) {
                $user = Session::get('_auth_user');
                self::$user = is_array($user) ? $user : null;
            }
        }
        return self::$user;
    }

    public static function id(): int|string|null
    {
        return self::user()['id'] ?? null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /**
     * Refreshes the cached user data in the session (after editing the profile).
     *
     * @param array<string, mixed> $fields
     */
    public static function refresh(array $fields): void
    {
        $user = array_merge(self::user() ?? [], $fields);
        unset($user['password']);
        Session::set('_auth_user', $user);
        self::$user = $user;
    }

    /**
     * Ends the request with 401 (API) or a redirect to the login page (HTML).
     */
    public static function require(string $loginUrl = '/login'): void
    {
        if (self::check()) {
            return;
        }
        // APIs and non-Bluebird JSON clients get 401; pages (also Bluebird actions) go to the login.
        if (Dispatcher::$context === 'routes' || (Request::wantsJson() && !Request::isBluebird())) {
            Response::error('Unauthorized', 401);
        }
        if (Request::isSafeMethod() && !Request::isPrefetch()) {
            Session::set('_intended', Request::uri());
        }
        Response::redirect($loginUrl, 302, Config::$APP_LANG === 'en' ? 'Please sign in.' : 'Iniciá sesión para continuar.', 'info');
    }

    /**
     * URL the user wanted before being sent to the login page.
     */
    public static function intended(string $default = '/'): string
    {
        $url = Session::pull('_intended', $default);
        return is_string($url) ? $url : $default;
    }
}

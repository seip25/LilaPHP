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
    /** @var array<string, array<int, string>> App-level role → permissions map. */
    private static array $permissions = [];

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
    /**
     * Columns never kept in the session nor exposed by Auth::user() (and so never in window.__LILA__.user).
     * Read them from the database when needed (login 2FA step, profile).
     */
    public const SENSITIVE = ['password', 'totp_secret', 'recovery_codes', 'remember_token', 'reset_token', 'api_token', 'token'];

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function withoutSecrets(array $user): array
    {
        return array_diff_key($user, array_flip(self::SENSITIVE));
    }

    public static function login(array $user): void
    {
        $user = self::withoutSecrets($user);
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
                self::$user = is_array($user) ? self::withoutSecrets($user) : null; // also cleans pre-2.3.4 sessions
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
        $user = self::withoutSecrets(array_merge(self::user() ?? [], $fields));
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

    /**
     * Current authenticated user's role, or null when not signed in.
     */
    public static function role(): ?string
    {
        $user = self::user();
        return isset($user['role']) && $user['role'] !== '' ? (string) $user['role'] : null;
    }

    /**
     * True when the current user has one of the given roles (case-insensitive).
     *
     * @param string|array<int, string> $roles
     */
    public static function hasRole(string|array $roles): bool
    {
        $current = self::role();
        if ($current === null) {
            return false;
        }
        $allowed = array_map(static fn ($r): string => strtolower((string) $r), (array) $roles);
        return in_array(strtolower($current), $allowed, true);
    }

    /**
     * Registers permissions per role, e.g.:
     *   Auth::definePermissions(['admin' => ['*'], 'accountant' => ['entries.*', 'reports.view']]);
     *
     * @param array<string, array<int, string>> $map
     */
    public static function definePermissions(array $map): void
    {
        foreach ($map as $role => $perms) {
            self::$permissions[strtolower((string) $role)] = array_values(array_map('strval', $perms));
        }
    }

    /**
     * True when the current user holds the given permission (supports `*` and `prefix.*` wildcards).
     */
    public static function can(string $permission): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }

        $granted = [];
        $role = self::role();
        if ($role !== null && isset(self::$permissions[strtolower($role)])) {
            $granted = self::$permissions[strtolower($role)];
        }

        if (isset($user['permissions'])) {
            $userPerms = is_string($user['permissions'])
                ? (json_decode($user['permissions'], true) ?: [])
                : (array) $user['permissions'];
            $granted = array_merge($granted, array_map('strval', $userPerms));
        }

        foreach ($granted as $pattern) {
            if ($pattern === '*' || $pattern === $permission) {
                return true;
            }
            if (str_ends_with($pattern, '.*') && str_starts_with($permission, substr($pattern, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Requires authentication and one of the allowed roles (403 otherwise).
     *
     * @param string|array<int, string> $roles
     */
    public static function requireRole(string|array $roles, string $loginUrl = '/login'): void
    {
        self::require($loginUrl);
        if (!self::hasRole($roles)) {
            self::denyAccess();
        }
    }

    /**
     * Requires authentication and a specific permission (403 otherwise).
     */
    public static function requirePermission(string $permission, string $loginUrl = '/login'): void
    {
        self::require($loginUrl);
        if (!self::can($permission)) {
            self::denyAccess();
        }
    }

    private static function denyAccess(): never
    {
        $msg = Config::$APP_LANG === 'en' ? 'Forbidden' : 'No tenés permisos para acceder.';
        if (Dispatcher::$context === 'routes' || (Request::wantsJson() && !Request::isBluebird())) {
            Response::error($msg, 403);
        }
        View::error(403, $msg);
    }
}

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
 *
 * @link https://seip25.github.io/LilaPHP/security.html#login
 */
class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;
    /** @var array<string, array<int, string>> App-level role → permissions map. */
    private static array $permissions = [];

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function reset(): void
    {
        self::$user = null;
        self::$loaded = false;
    }

    /**
     * Verifies credentials and logs the user in.
     *
     * Failed attempts are limited three ways: per email and IP ($maxAttempts), per IP (ten times that) and per account
     * from every IP together (LOGIN_ACCOUNT_LIMIT, 20 in 15 minutes), which stops an attack spread over many addresses.
     * An IP that already signed in to the account is exempt from the last one, so an attacker cannot lock the owner out.
     *
     * @param string $email E-mail as typed by the user.
     * @param string $password Plain password.
     * @param string $table Users table.
     * @param int $maxAttempts Failed attempts allowed before locking.
     * @param int $lockSeconds Length of the lock, in seconds.
     * @return bool true when the credentials are valid (the user is now signed in).
     *
     * @example
     * ```php
     * if (!Auth::attempt($data['email'], $data['password'])) {
     *     fail('Email o contraseña incorrectos.');
     * }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function attempt(string $email, string $password, string $table = 'users', int $maxAttempts = 5, int $lockSeconds = 60): bool
    {
        $email = strtolower(trim($email));
        $throttleKey = 'login:' . sha1($email . '|' . Request::ip());
        $ipKey = 'login-ip:' . sha1(Request::ip()); // one IP trying many emails; generous because offices share an IP
        $accountKey = 'login-account:' . sha1($table . '|' . $email);
        $knownKey = 'login-known:' . sha1($table . '|' . $email . '|' . Request::ip());
        $accountLimit = (int) Config::get('LOGIN_ACCOUNT_LIMIT', 20);

        // Counted before checking the password: requests sent all at once cannot slip in under the limit.
        $wait = 0;
        if (Cache::increment($throttleKey, $lockSeconds) > $maxAttempts || (int) Cache::get($ipKey, 0) >= $maxAttempts * 10) {
            $wait = $lockSeconds;
        } elseif ($accountLimit > 0 && Cache::get($knownKey) === null && ($count = Cache::increment($accountKey, 900)) > $accountLimit) {
            $wait = 900;
            if ($count === $accountLimit + 1) {
                Logger::warning('Login locked 15 minutes for an account: too many failed attempts from several addresses.', ['account' => substr($accountKey, -12)]);
            }
        }
        if ($wait > 0) {
            $time = $wait < 120 ? "{$wait} " . (Config::$APP_LANG === 'en' ? 'seconds' : 'segundos') : intdiv($wait, 60) . (Config::$APP_LANG === 'en' ? ' minutes' : ' minutos');
            throw new HttpException(429, Config::$APP_LANG === 'en'
                ? "Too many attempts. Try again in {$time}."
                : "Demasiados intentos. Probá de nuevo en {$time}.");
        }

        $row = Database::fetch('SELECT * FROM ' . Database::ident($table) . ' WHERE LOWER(email) = ? LIMIT 1', [$email]);
        $hash = (string) ($row['password'] ?? '');

        // Unknown emails run the same work as real ones; otherwise the response time tells which emails exist.
        $decoy = sprintf('$2y$%02d$', PASSWORD_BCRYPT_DEFAULT_COST) . str_repeat('lilaPHP0', 6) . 'decoy';
        $valid = password_verify($password, $hash !== '' ? $hash : $decoy) && $hash !== '';

        if ($row === null || !$valid || !empty($row['deleted_at'])) {
            Cache::increment($ipKey, $lockSeconds);
            return false;
        }

        Cache::delete($throttleKey);
        Cache::delete($accountKey);
        Cache::set($knownKey, 1, 2592000);

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $row['password'] = password_hash($password, PASSWORD_DEFAULT);
            Database::update($table, ['password' => $row['password']], 'id = ?', [$row['id']]);
        }

        self::login($row, $table);
        return true;
    }

    /** Mark of the password the session was opened with: when it changes, the other sessions of the user close. */
    private static function passwordStamp(array $row): ?string
    {
        return empty($row['password']) ? null : substr(hash_hmac('sha256', 'session|' . $row['password'], Config::$APP_KEY), 0, 32);
    }

    /** Removes everything login() saved. */
    private static function forgetSession(): void
    {
        foreach (['_auth_id', '_auth_user', '_auth_table', '_auth_checked', '_auth_pw'] as $key) {
            Session::forget($key);
        }
    }

    /** Seconds between checks that the signed-in user still exists (see user()). */
    private const RECHECK_SECONDS = 60;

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

    /**
     * Logs a user in (regenerates the session id to prevent fixation).
     *
     * @param array<string, mixed> $user Row of the user. Passwords, 2FA secrets and tokens are not stored in the session.
     * @param string|null $table When given, the session follows the row: once a minute it picks up role changes and
     *                           signs out users that were deleted.
     *
     * @example
     * ```php
     * Auth::login($user, 'users');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function login(array $user, ?string $table = null): void
    {
        $stamp = self::passwordStamp($user);
        $user = self::withoutSecrets($user);
        Session::regenerate();
        Session::set('_auth_pw', $stamp);
        Session::set('_auth_id', $user['id'] ?? null);
        Session::set('_auth_user', $user);
        Session::set('_auth_table', $table);
        Session::set('_auth_checked', time());
        Session::set('_session_changed', true);
        Response::header('X-Bluebird-Session', 'changed');
        self::$user = $user;
        self::$loaded = true;
    }

    /**
     * Signs the user out and renews the session id.
     *
     * @example
     * ```php
     * Auth::logout();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function logout(): void
    {
        self::forgetSession();
        Session::regenerate();
        Session::set('_session_changed', true);
        Response::header('X-Bluebird-Session', 'changed');
        self::$user = null;
        self::$loaded = true;
    }

    /**
     * @return array<string, mixed>|null
     *
     * @example
     * ```php
     * $name = Auth::user()['name'] ?? 'Invitado';
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            if (Session::hasCookie()) {
                $user = Session::get('_auth_user');
                self::$user = is_array($user) ? self::recheck(self::withoutSecrets($user)) : null; // also cleans pre-2.3.4 sessions
            }
        }
        return self::$user;
    }

    /**
     * Without this, a deleted or demoted user would keep the old access until the session expires.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private static function recheck(array $user): ?array
    {
        $table = Session::get('_auth_table');
        if (!is_string($table) || !isset($user['id']) || time() - (int) Session::get('_auth_checked', 0) < self::RECHECK_SECONDS) {
            return $user;
        }
        try {
            $row = Database::fetch('SELECT * FROM ' . Database::ident($table) . ' WHERE id = ? LIMIT 1', [$user['id']]);
        } catch (\Throwable $e) {
            Logger::warning('Auth recheck skipped: ' . $e->getMessage());
            return $user; // a database hiccup must not sign everyone out
        }
        $stamp = Session::get('_auth_pw');
        $changed = is_string($stamp) && isset($row['password']) && !hash_equals($stamp, (string) self::passwordStamp($row));
        if ($row === null || !empty($row['deleted_at']) || $changed) {
            self::forgetSession();
            return null;
        }
        $user = array_merge($user, self::withoutSecrets($row));
        Session::set('_auth_user', $user);
        Session::set('_auth_checked', time());
        return $user;
    }

    /**
     * Id of the signed-in user, or null.
     *
     * @return string|int|null
     *
     * @example
     * ```php
     * DB::fetchAll('SELECT * FROM notes WHERE user_id = ?', [Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function id(): int|string|null
    {
        return self::user()['id'] ?? null;
    }

    /**
     * True when somebody is signed in.
     *
     * @return bool
     *
     * @example
     * ```php
     * if (Auth::check()) { redirect('/panel'); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function check(): bool
    {
        return self::user() !== null;
    }

    /**
     * Refreshes the cached user data in the session (after editing the profile).
     *
     * @param array<string, mixed> $fields Columns to change in the session copy of the user.
     *
     * @example
     * ```php
     * Auth::refresh(['name' => $data['name']]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function refresh(array $fields): void
    {
        if (isset($fields['password'])) {
            Session::set('_auth_pw', self::passwordStamp($fields));
        }
        $user = self::withoutSecrets(array_merge(self::user() ?? [], $fields));
        Session::set('_auth_user', $user);
        self::$user = $user;
    }

    /**
     * Ends the request with 401 (API) or a redirect to the login page (HTML).
     *
     * @param string $loginUrl Where to send a visitor who has not signed in.
     *
     * @example
     * ```php
     * Auth::require('/login');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#middleware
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
     *
     * @param string $default Used when the visitor was not sent to login from another page.
     * @return string
     *
     * @example
     * ```php
     * redirect(Auth::intended('/panel'), '¡Bienvenido!');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#login
     */
    public static function intended(string $default = '/'): string
    {
        $url = Session::pull('_intended', $default);
        return is_string($url) ? $url : $default;
    }

    /**
     * Current authenticated user's role, or null when not signed in.
     *
     * @return string|null
     *
     * @example
     * ```php
     * Auth::role(); // 'admin'
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
     */
    public static function role(): ?string
    {
        $user = self::user();
        return isset($user['role']) && $user['role'] !== '' ? (string) $user['role'] : null;
    }

    /**
     * True when the current user has one of the given roles (case-insensitive).
     *
     * @param string|array<int, string> $roles One role or a list (any of them is enough).
     * @return bool
     *
     * @example
     * ```php
     * Auth::hasRole(['admin', 'editor']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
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
     * @param array<string, array<int, string>> $map Permissions of each role. `*` allows everything and `prefix.*` a whole group.
     *
     * @example
     * ```php
     * Auth::definePermissions(['admin' => ['*'], 'ventas' => ['invoices.*', 'clients.view']]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
     */
    public static function definePermissions(array $map): void
    {
        foreach ($map as $role => $perms) {
            self::$permissions[strtolower((string) $role)] = array_values(array_map('strval', $perms));
        }
    }

    /**
     * True when the current user holds the given permission (supports `*` and `prefix.*` wildcards).
     *
     * @param string $permission Permission name, e.g. 'invoices.edit'.
     * @return bool
     *
     * @example
     * ```php
     * if (Auth::can('invoices.edit')) { echo 'puede editar'; }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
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
     * @param string|array<int, string> $roles One role or a list (any of them is enough).
     * @param string $loginUrl Where to send a visitor who has not signed in.
     *
     * @example
     * ```php
     * Auth::requireRole('admin');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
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
     *
     * @param string $permission Permission name, e.g. 'invoices.edit'.
     * @param string $loginUrl Where to send a visitor who has not signed in.
     *
     * @example
     * ```php
     * Auth::requirePermission('invoices.edit');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#roles-permisos
     */
    public static function requirePermission(string $permission, string $loginUrl = '/login'): void
    {
        self::require($loginUrl);
        if (!self::can($permission)) {
            self::denyAccess();
        }
    }

    /**
     * Answers 403 (JSON or error page).
     *
     * @return never
     */
    private static function denyAccess(): never
    {
        $msg = Config::$APP_LANG === 'en' ? 'Forbidden' : 'No tenés permisos para acceder.';
        if (Dispatcher::$context === 'routes' || (Request::wantsJson() && !Request::isBluebird())) {
            Response::error($msg, 403);
        }
        View::error(403, $msg);
    }
}

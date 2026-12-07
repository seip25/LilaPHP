<?php

declare(strict_types=1);

namespace Core;

/**
 * Native PHP session wrapper with per-app isolation, flash messages and old input.
 *
 * - Sessions are stored in `storage/sessions/` (not the shared system folder), so each
 *   project on the same VPS has its own garbage collection and files.
 * - The cookie name is unique per project, so several apps on `localhost:3000`,
 *   `localhost:3001`... never overwrite each other's session (cookies ignore ports).
 * - Lazy: a session is only started when something reads or writes it.
 */
class Session
{
    /** @var array{errors: array<string, mixed>, old: array<string, mixed>}|null */
    private static ?array $previous = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
            return;
        }

        $dir = Config::storage('sessions');
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }

        session_name(self::cookieName());
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => Request::isSecure() || str_starts_with(Config::$APP_URL, 'https://'),
            'cookie_path' => '/',
            'use_strict_mode' => true,
            'use_only_cookies' => true,
            'gc_maxlifetime' => (int) Config::get('SESSION_LIFETIME', 7200),
        ]);
    }

    /**
     * Unique cookie name for this project.
     */
    public static function cookieName(): string
    {
        $custom = (string) Config::get('SESSION_NAME', '');
        if ($custom !== '') {
            return $custom;
        }
        return 'lila_' . substr(md5(Config::$DIR_PROJECT . Config::$APP_NAME), 0, 10);
    }

    /**
     * True when the browser sent this app's session cookie.
     */
    public static function hasCookie(): bool
    {
        return isset($_COOKIE[self::cookieName()]);
    }

    public static function id(): string
    {
        self::start();
        return (string) session_id();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::start();
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::start();
        $_SESSION[$key] = $value;
    }

    public static function has(string $key): bool
    {
        self::start();
        return isset($_SESSION[$key]);
    }

    public static function forget(string $key): void
    {
        self::start();
        unset($_SESSION[$key]);
    }

    /**
     * Reads and removes a value.
     */
    public static function pull(string $key, mixed $default = null): mixed
    {
        self::start();
        $value = $_SESSION[$key] ?? $default;
        unset($_SESSION[$key]);
        return $value;
    }

    /**
     * Regenerates the session id (call after login to prevent session fixation).
     */
    public static function regenerate(): void
    {
        self::start();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /**
     * Destroys the session (logout).
     */
    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $p['path'],
                'domain' => $p['domain'],
                'secure' => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }

    /**
     * Writes and closes the session (App calls this at the end of every request).
     */
    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    // ------------------------------------------------------------------
    // Flash messages (shown as toasts by bluebird-client.js)
    // ------------------------------------------------------------------

    /**
     * Queues a toast for the next rendered page: success | error | warning | info.
     */
    public static function flash(string $type, string $message, ?string $title = null): void
    {
        self::start();
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message, 'title' => $title];
    }

    /**
     * Returns and clears queued flash messages.
     *
     * @return array<int, array{type:string, message:string, title:?string}>
     */
    public static function takeFlash(): array
    {
        if (!self::hasCookie() && session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }
        $flash = self::pull('_flash', []);
        return is_array($flash) ? $flash : [];
    }

    // ------------------------------------------------------------------
    // Validation errors & old input (no-JavaScript form fallback)
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $errors
     * @param array<string, mixed> $old
     */
    public static function flashInput(array $errors, array $old): void
    {
        unset($old['password'], $old['password_confirmation'], $old['_csrf']);
        self::set('_errors', $errors);
        self::set('_old', $old);
    }

    /**
     * Errors/old input from the previous request (consumed once per request).
     *
     * @return array{errors: array<string, mixed>, old: array<string, mixed>}
     */
    public static function previousInput(): array
    {
        if (self::$previous !== null) {
            return self::$previous;
        }
        if (!self::hasCookie()) {
            return self::$previous = ['errors' => [], 'old' => []];
        }
        return self::$previous = [
            'errors' => (array) self::pull('_errors', []),
            'old' => (array) self::pull('_old', []),
        ];
    }

    /**
     * Clears per-request state (worker mode).
     */
    public static function reset(): void
    {
        self::$previous = null;
    }
}

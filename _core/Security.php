<?php

declare(strict_types=1);

namespace Core;

/**
 * Security helpers: headers, CSRF, rate limiting, API keys, encryption, passwords.
 */
class Security
{
    private static ?string $cspNonce = null;

    public static function reset(): void
    {
        self::$cspNonce = null;
    }

    /**
     * Per-request CSP nonce (compatible with Bluebird's `getPageNonce()`).
     */
    public static function cspNonce(): string
    {
        return self::$cspNonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Sends a Content-Security-Policy header using the current request nonce.
     */
    public static function applyCsp(?string $policy = null): void
    {
        if (headers_sent()) {
            return;
        }
        $nonce = self::cspNonce();
        $policy ??= "default-src 'self'; script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'self'";
        header('Content-Security-Policy: ' . $policy);
    }

    /**
     * Defensive headers sent with every dynamic response.
     */
    public static function applyGeneralSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('X-Powered-By: LilaPHP');

        if (!Config::$DEBUG && Request::isSecure()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    /** @deprecated Use Session::start(). */
    public static function ensureSecureSession(): void
    {
        Session::start();
    }

    /**
     * Returns (or creates) the CSRF token of the current session.
     */
    public static function getCsrfToken(): string
    {
        $token = Session::get('_csrf_token');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            Session::set('_csrf_token', $token);
        }
        return $token;
    }

    /**
     * Validates the CSRF token from the argument, `X-CSRF-Token` header or `_csrf` field.
     */
    public static function validateCsrfToken(?string $token = null): bool
    {
        if (!Session::hasCookie() && session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $expected = Session::get('_csrf_token', '');
        if (!is_string($expected) || $expected === '') {
            return false;
        }

        $token ??= (string) ($_SERVER['HTTP_X_CSRF_TOKEN']
            ?? $_SERVER['HTTP_X_XSRF_TOKEN']
            ?? $_POST['_csrf']
            ?? $_POST['_csrf_token']
            ?? Request::json()['_csrf']
            ?? '');

        return hash_equals($expected, $token);
    }

    /**
     * Decides whether an unsafe request to a route file must carry a CSRF token.
     *
     * Browser requests authenticated by the session cookie need it. Stateless API clients
     * (Bearer token, API key, no session cookie) do not.
     */
    public static function requestNeedsCsrf(): bool
    {
        if (Request::bearerToken() !== null || isset($_SERVER['HTTP_X_API_KEY'])) {
            return false;
        }
        return Session::hasCookie();
    }

    /**
     * Trims strings and strips null bytes recursively.
     */
    public static function sanitize(array &$data): void
    {
        array_walk_recursive($data, static function (&$value): void {
            if (is_string($value)) {
                $value = trim(str_replace(chr(0), '', $value));
            }
        });
    }

    /**
     * Fixed-window rate limiter keyed by client IP (+ optional bucket name).
     */
    public static function rateLimit(int $maxRequests = 60, int $windowSeconds = 60, string $bucket = 'global'): bool
    {
        if ($maxRequests <= 0) {
            return true;
        }

        $window = intdiv(time(), max(1, $windowSeconds));
        $key = 'rate:' . $bucket . ':' . Request::ip() . ':' . $window;
        $count = Cache::increment($key, $windowSeconds + 1);
        $remaining = max(0, $maxRequests - $count);
        $reset = $windowSeconds - (time() % max(1, $windowSeconds));

        if (!headers_sent()) {
            header("X-RateLimit-Limit: {$maxRequests}");
            header("X-RateLimit-Remaining: {$remaining}");
        }

        if ($count > $maxRequests) {
            if (!headers_sent()) {
                header("Retry-After: {$reset}");
            }
            return false;
        }
        return true;
    }

    /**
     * Validates the `X-API-Key` header. Fails closed: if no key is configured, access is denied.
     */
    public static function verifyApiKey(?string $expectedKey = null): bool
    {
        $expected = $expectedKey ?? Config::$API_KEY;
        if ($expected === '') {
            return false;
        }
        $provided = (string) ($_SERVER['HTTP_X_API_KEY'] ?? Request::bearerToken() ?? '');
        return $provided !== '' && hash_equals($expected, $provided);
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * AES-256-GCM encryption with APP_KEY.
     */
    public static function encrypt(string $plaintext): string
    {
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $encoded): string|false
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            return false;
        }
        return openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    }

    /**
     * Binary key derived from APP_KEY. Refuses to work with an empty or weak key.
     */
    public static function key(): string
    {
        $key = Config::$APP_KEY;
        if (strlen($key) < 32) {
            throw new \RuntimeException('APP_KEY is missing or too short. Run: php cli.php key:generate');
        }
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                $key = $decoded;
            }
        }
        return hash('sha256', $key, true);
    }

    /**
     * Creates a signed, expiring token (HMAC-SHA256 using APP_KEY) for password resets, email verification, etc.
     *
     * @param array<string, mixed> $payload
     */
    public static function signToken(array $payload, int $ttlSeconds = 3600): string
    {
        $payload['exp'] = time() + max(1, $ttlSeconds);
        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, self::key(), true)), '+/', '-_'), '=');
        return $encoded . '.' . $sig;
    }

    /**
     * Verifies a token created by `signToken()` and returns its payload or null if invalid/expired.
     *
     * @return array<string, mixed>|null
     */
    public static function verifyToken(string $token): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $sig] = $parts;
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, self::key(), true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['exp']) || (int) $data['exp'] < time()) {
            return null;
        }
        return $data;
    }

    /**
     * Desktop sidecar guard: only the shell that started the server (knowing DESKTOP_TOKEN)
     * may talk to it, and only through a loopback Host (blocks DNS rebinding).
     */
    public static function guardDesktop(): void
    {
        if (!Config::isDesktop()) {
            return;
        }

        $host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true)) {
            Response::text('Forbidden host', 403);
        }

        $token = Config::$DESKTOP_TOKEN;
        if ($token === '') {
            return;
        }

        $cookie = (string) ($_COOKIE['lila_desktop'] ?? '');
        if ($cookie !== '' && hash_equals($token, $cookie)) {
            return;
        }

        $given = (string) ($_GET['_desktop_token'] ?? $_SERVER['HTTP_X_DESKTOP_TOKEN'] ?? '');
        if ($given !== '' && hash_equals($token, $given)) {
            setcookie('lila_desktop', $token, ['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
            if (isset($_GET['_desktop_token'])) {
                $query = $_GET;
                unset($query['_desktop_token']);
                Response::redirect(Request::path() . ($query ? '?' . http_build_query($query) : ''));
            }
            return;
        }

        Response::text('Unauthorized', 401);
    }
}

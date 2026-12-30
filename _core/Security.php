<?php

declare(strict_types=1);

namespace Core;

/**
 * Security helpers: headers, CSRF, rate limiting, API keys, encryption, passwords.
 *
 * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
 */
class Security
{
    private static ?string $cspNonce = null;

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
     */
    public static function reset(): void
    {
        self::$cspNonce = null;
    }

    /**
     * Per-request CSP nonce (compatible with Bluebird's `getPageNonce()`).
     *
     * @return string
     *
     * @example
     * ```php
     * <script nonce="<?= Security::cspNonce() ?>">...</script>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
     */
    public static function cspNonce(): string
    {
        return self::$cspNonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Sends a Content-Security-Policy header using the current request nonce.
     *
     * @param string|null $policy Whole policy. Default: a strict one with the nonce of the request.
     *
     * @example
     * ```php
     * Security::applyCsp();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
     */
    public static function applyCsp(?string $policy = null): void
    {
        if (headers_sent()) {
            return;
        }
        $nonce = self::cspNonce();
        $ws = Config::isDev() ? ' ' . Ws::url() : ''; // in production /ws is on the same site
        $theme = View::colorModeHash();
        [$css, $font] = filter_var(Config::get('UI_FONT_CDN', true), FILTER_VALIDATE_BOOL) ? [' https://fonts.googleapis.com', ' https://fonts.gstatic.com'] : ['', ''];
        $policy ??= "default-src 'self'; script-src 'self' 'nonce-{$nonce}' {$theme} 'unsafe-eval'; style-src 'self' 'unsafe-inline'{$css}; img-src 'self' data: blob:; font-src 'self' data:{$font}; connect-src 'self'{$ws}; frame-ancestors 'self'";
        header('Content-Security-Policy: ' . $policy);
    }

    /**
     * Defensive headers sent with every dynamic response.
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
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

    /**
     * @deprecated Use Session::start().
     *
     * @link https://seip25.github.io/LilaPHP/security.html#sesiones
     */
    public static function ensureSecureSession(): void
    {
        Session::start();
    }

    /**
     * CSRF token of a visitor without a session: a signature of a random cookie, so nothing is written to disk.
     * Another site can neither read the cookie nor sign one.
     *
     * @param bool $create Send the cookie when the visitor has none.
     * @return string|null null without the cookie, or without an APP_KEY to sign it.
     */
    private static function visitorToken(bool $create = false): ?string
    {
        if (strlen(Config::$APP_KEY) < 32) {
            return null;
        }
        $name = Session::cookieName() . '_v';
        $id = $_COOKIE[$name] ?? null;
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            if (!$create || (headers_sent() && PHP_SAPI !== 'cli')) {
                return null;
            }
            $id = $_COOKIE[$name] = bin2hex(random_bytes(16)); // the same one for the rest of this request
            if (!headers_sent()) {
                setcookie($name, $id, Session::cookieOptions());
            }
        }
        return hash_hmac('sha256', 'csrf|' . $id, Config::$APP_KEY);
    }

    /**
     * Returns (or creates) the CSRF token of the visitor. It lives in the session when there is one; otherwise it does
     * not open it. A session opened later keeps the same token, so the forms already on screen still work.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/security.html#csrf
     */
    public static function getCsrfToken(): string
    {
        if (!Session::exists() && ($token = self::visitorToken(true)) !== null) {
            if (!headers_sent() && preg_grep('/^cache-control:/i', headers_list()) === []) {
                header('Cache-Control: no-cache, private'); // the token belongs to one visitor
            }
            return $token;
        }
        $token = Session::get('_csrf_token');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = self::visitorToken() ?? bin2hex(random_bytes(32));
            Session::set('_csrf_token', $token);
        }
        return $token;
    }

    /**
     * Validates the CSRF token from the argument, `X-CSRF-Token` header or `_csrf` field.
     *
     * @param string|null $token Token to check. Default: the one of the request.
     * @return bool
     *
     * @example
     * ```php
     * if (!Security::validateCsrfToken()) { abort(419); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#csrf
     */
    public static function validateCsrfToken(?string $token = null): bool
    {
        $expected = Session::get('_csrf_token', '');
        if (!is_string($expected) || $expected === '') {
            $expected = self::visitorToken() ?? '';
        }
        if ($expected === '') {
            return false;
        }

        $token ??= $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? $_SERVER['HTTP_X_XSRF_TOKEN']
            ?? $_POST['_csrf']
            ?? $_POST['_csrf_token']
            ?? Request::json()['_csrf']
            ?? null;

        return is_string($token) && hash_equals($expected, $token); // `_csrf[]=x` arrives as an array
    }

    /**
     * Decides whether an unsafe request to a route file must carry a CSRF token.
     *
     * Browsers need it: they carry the session cookie or the one of the CSRF token. Stateless API clients
     * (Bearer token, API key, none of those cookies) do not.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/security.html#csrf
     */
    public static function requestNeedsCsrf(): bool
    {
        if (Request::bearerToken() !== null || isset($_SERVER['HTTP_X_API_KEY'])) {
            return false;
        }
        return Session::hasCookie() || self::visitorToken() !== null;
    }

    /**
     * Trims strings and strips null bytes recursively.
     *
     * @param array $data Array to clean (modified in place).
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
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
     * Fixed-window rate limiter, per client IP or per whatever you pass in $by (user, email, API key).
     *
     * @param int $maxRequests Requests allowed per window.
     * @param int $windowSeconds Length of the window.
     * @param string $bucket Name of the counter, to have separate limits.
     * @param string|int|null $by Who is counted. Default: the IP of the visitor.
     * @return bool false when the limit was passed.
     *
     * @example
     * ```php
     * if (!Security::rateLimit(5, 60, 'contacto')) { abort(429, 'Probá en un minuto.'); }
     * if (!Security::rateLimit(100, 3600, 'exportar', Auth::id())) { abort(429); }   // por usuario
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#rate-limit
     */
    public static function rateLimit(int $maxRequests = 60, int $windowSeconds = 60, string $bucket = 'global', string|int|null $by = null): bool
    {
        if ($maxRequests <= 0) {
            return true;
        }

        $window = intdiv(time(), max(1, $windowSeconds));
        $who = $by === null || $by === '' ? Request::ip() : 'by-' . sha1(strtolower(trim((string) $by)));
        $key = 'rate:' . $bucket . ':' . $who . ':' . $window;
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
     * True when the request comes from this site: compares Origin (or Referer) with the host and CORS_ALLOWED_ORIGINS.
     *
     * Pages already check the CSRF token; use it in routes with `csrf => false` that only your own site should call.
     * Programs that are not browsers send no Origin: they pass, because they do not carry the cookies of a visitor.
     *
     * @param array<int, string> $allowed Other origins to accept, like `https://panel.ejemplo.com`.
     * @return bool
     *
     * @example
     * ```php
     * Request::POST(['csrf' => false], fn () => Security::verifyOrigin(), fn () => ['ok' => true]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#origen
     */
    public static function verifyOrigin(array $allowed = []): bool
    {
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin') {
            return true; // written by the browser, a page cannot fake it
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' && !empty($_SERVER['HTTP_REFERER'])) {
            $origin = (string) $_SERVER['HTTP_REFERER'];
        }
        return $origin === '' || self::originAllowed($origin, (string) ($_SERVER['HTTP_HOST'] ?? ''), $allowed);
    }

    /**
     * Compares one origin with the host of the request, APP_URL and the allowed list.
     *
     * @param string $origin Value of the Origin header, or a URL.
     * @param string $host Host header of the request.
     * @param array<int, string> $allowed Other origins to accept.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/security.html#origen
     */
    public static function originAllowed(string $origin, string $host, array $allowed = []): bool
    {
        $normal = static function (string $url): string {
            $p = parse_url(strtolower(trim($url)));
            if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
                return '';
            }
            $port = $p['port'] ?? null;
            $default = $p['scheme'] === 'https' ? 443 : 80;
            return $p['scheme'] . '://' . $p['host'] . ($port === null || $port === $default ? '' : ":{$port}");
        };
        $from = $normal($origin);
        if ($from === '') {
            return false; // `null`: sandboxed frames and local files
        }
        $list = array_merge($allowed, explode(',', Config::$CORS_ALLOWED_ORIGINS), [Config::$APP_URL]);
        // Behind a proxy the app may not know if the visitor used https: the host decides.
        array_push($list, "http://{$host}", "https://{$host}");
        return in_array($from, array_filter(array_map($normal, $list)), true);
    }

    /**
     * Signs the body of a webhook that you send: `t=<time>,v1=<hmac>` for the `X-Webhook-Signature` header.
     *
     * @param string $body Exact text that will be sent.
     * @param string $secret Secret shared with whoever receives it.
     * @return string
     *
     * @example
     * ```php
     * $body = json_encode(['evento' => 'pago', 'id' => 7]);
     * Http::post($url, $body, ['Content-Type: application/json', 'X-Webhook-Signature: ' . Security::signWebhook($body, $secreto)]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#webhooks
     */
    public static function signWebhook(string $body, string $secret): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Webhook secret is empty.');
        }
        $time = time();
        return "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $secret);
    }

    /**
     * Checks the signature of a webhook that you receive. Understands `t=...,v1=...` (Stripe and signWebhook()) and
     * `sha256=...` (GitHub, Meta).
     *
     * A sender may repeat a webhook: save its id and ignore the ones you already processed.
     *
     * @param string $secret Secret of the webhook. Empty: always false.
     * @param string|null $signature Signature. Default: X-Webhook-Signature, Stripe-Signature or X-Hub-Signature-256.
     * @param string|null $body Raw body. Default: the one of this request.
     * @param int $tolerance Seconds that a dated signature stays valid.
     * @return bool
     *
     * @example
     * ```php
     * // app/routes/api/webhook.php
     * Request::POST(['csrf' => false], fn () => Security::verifyWebhook(env('STRIPE_WEBHOOK_SECRET')), function () {
     *     $evento = Request::json();
     *     return ['ok' => true];
     * });
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#webhooks
     */
    public static function verifyWebhook(string $secret, ?string $signature = null, ?string $body = null, int $tolerance = 300): bool
    {
        $signature ??= (string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        $body ??= (string) file_get_contents('php://input');
        if ($secret === '' || $signature === '') {
            return false;
        }
        if (str_starts_with($signature, 'sha256=')) {
            return hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), strtolower($signature));
        }
        $time = '';
        $hashes = [];
        foreach (explode(',', $signature) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $time = $value;
            } elseif ($name === 'v1') {
                $hashes[] = $value;
            }
        }
        if (!ctype_digit($time) || abs(time() - (int) $time) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$time}.{$body}", $secret);
        foreach ($hashes as $hash) {
            if (hash_equals($expected, $hash)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validates the `X-API-Key` header. Fails closed: if no key is configured, access is denied.
     *
     * @param string|null $expectedKey Default: API_KEY of .env.
     * @return bool
     *
     * @example
     * ```php
     * Security::verifyApiKey() || abort(401);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#api-keys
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

    /**
     * Hash of a password, ready to be saved.
     *
     * @param string $password Plain password.
     * @return string
     *
     * @example
     * ```php
     * DB::insert('users', ['email' => $email, 'password' => Security::hashPassword($password)]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
     */
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /**
     * Compares a password with its hash.
     *
     * @param string $password Plain password.
     * @param string $hash Saved hash.
     * @return bool
     *
     * @example
     * ```php
     * Security::verifyPassword($password, $user['password']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
     */
    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * AES-256-GCM encryption with APP_KEY.
     *
     * @param string $plaintext Text to protect.
     * @return string
     *
     * @example
     * ```php
     * DB::update('users', ['token' => Security::encrypt($token)], 'id = ?', [$id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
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

    /**
     * Opposite of encrypt().
     *
     * @param string $encoded Result of encrypt().
     * @return string|false The text, or false when it was altered or APP_KEY changed.
     *
     * @example
     * ```php
     * $token = Security::decrypt($user['token']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
     */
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
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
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
     * @param array<string, mixed> $payload Data to carry (readable by anyone, but not editable).
     * @param int $ttlSeconds Lifetime.
     * @return string
     *
     * @example
     * ```php
     * $url = url('/confirmar', ['t' => Security::signToken(['uid' => $id], 3600)]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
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
     * @param string $token Result of signToken().
     * @return array<string, mixed>|null The payload, or null when it is invalid or expired.
     *
     * @example
     * ```php
     * $claims = Security::verifyToken((string) input('t')) ?? abort(403);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#cifrado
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
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#seguridad-local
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

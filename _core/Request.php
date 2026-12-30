<?php

declare(strict_types=1);

namespace Core;

/**
 * HTTP request accessor and route-file verb handlers.
 *
 * Route files (`app/routes/**.php`) declare handlers with `Request::GET(fn)`, `Request::POST(fn)`...
 * The first handler whose verb matches runs and ends the request. If none matches,
 * the Dispatcher answers 405 with an `Allow` header automatically.
 *
 * @link https://seip25.github.io/LilaPHP/routes.html#request
 */
class Request
{
    private static ?array $jsonPayload = null;
    private static bool $routeHandled = false;
    /** @var array<int, string> */
    private static array $allowedMethods = [];
    /** @var array<string, string> */
    private static array $params = [];
    private static ?array $headers = null;

    /**
     * Clears per-request state (called by App at the start of every request).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function reset(): void
    {
        self::$jsonPayload = null;
        self::$routeHandled = false;
        self::$allowedMethods = [];
        self::$params = [];
        self::$headers = null;
    }

    /**
     * @deprecated Use reset().
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function resetRouteState(): void
    {
        self::$routeHandled = false;
        self::$allowedMethods = [];
    }

    /**
     * True when a handler of the route file matched the request.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function wasHandled(): bool
    {
        return self::$routeHandled;
    }

    /**
     * Verbs declared by the route file (for the `Allow` header).
     *
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function getAllowedMethods(): array
    {
        return self::$allowedMethods;
    }

    // ------------------------------------------------------------------
    // Route parameters
    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $params Route parameters by name.
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function setParams(array $params): void
    {
        self::$params = $params;
    }

    /**
     * Returns a route parameter (`app/pages/clientes/[id].php` → `param('id')`).
     *
     * @param string $name Name between brackets in the file name.
     * @param string|null $default Returned when it is missing.
     * @return string|null
     *
     * @example
     * ```php
     * $id = (int) Request::param('id');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function param(string $name, ?string $default = null): ?string
    {
        return self::$params[$name] ?? $default;
    }

    /**
     * Every route parameter.
     *
     * @return array<string, string>
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function params(): array
    {
        return self::$params;
    }

    // ------------------------------------------------------------------
    // Method & path
    // ------------------------------------------------------------------

    /**
     * Current HTTP method. HTML forms may override POST with a `_method` field (PUT, PATCH, DELETE).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function getMethod(): string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'POST' && is_string($_POST['_method'] ?? null)) {
            $override = strtoupper($_POST['_method']);
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
                return $override;
            }
        }
        return $method;
    }

    /**
     * Alias of getMethod().
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function method(): string
    {
        return self::getMethod();
    }

    /**
     * Normalized request path without query string (always starts with `/`).
     *
     * @return string
     *
     * @example
     * ```php
     * Request::path(); // '/panel/notas'
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function path(): string
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = '/' . trim(rawurldecode(is_string($path) ? $path : '/'), '/');
        return $path;
    }

    /**
     * Request URI including the query string.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function uri(): string
    {
        return (string) ($_SERVER['REQUEST_URI'] ?? '/');
    }

    /**
     * True for GET requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isGet(): bool
    {
        return self::getMethod() === 'GET';
    }

    /**
     * True for POST requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isPost(): bool
    {
        return self::getMethod() === 'POST';
    }

    /**
     * True for PUT requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isPut(): bool
    {
        return self::getMethod() === 'PUT';
    }

    /**
     * True for DELETE requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isDelete(): bool
    {
        return self::getMethod() === 'DELETE';
    }

    /**
     * True for PATCH requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isPatch(): bool
    {
        return self::getMethod() === 'PATCH';
    }

    /**
     * Safe (read-only) methods do not require CSRF tokens.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isSafeMethod(): bool
    {
        return in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    // ------------------------------------------------------------------
    // Bluebird client protocol
    // ------------------------------------------------------------------

    /**
     * True for requests sent by bluebird-client.js (SPA navigation, forms, actions).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#protocolo
     */
    public static function isBluebird(): bool
    {
        return isset($_SERVER['HTTP_X_BLUEBIRD_CLIENT_ROUTER']) || isset($_SERVER['HTTP_X_BLUEBIRD_ACTION']);
    }

    /**
     * True when the client asks only for the page fragment (no layout).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#protocolo
     */
    public static function isPartial(): bool
    {
        return ($_SERVER['HTTP_X_BLUEBIRD_PARTIAL'] ?? '') === '1';
    }

    /**
     * True for hover/viewport prefetch requests.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#protocolo
     */
    public static function isPrefetch(): bool
    {
        return ($_SERVER['HTTP_X_BLUEBIRD_PREFETCH'] ?? '') === '1';
    }

    /**
     * Layout currently mounted in the browser (sent by the client on navigation).
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#protocolo
     */
    public static function clientLayout(): ?string
    {
        $layout = $_SERVER['HTTP_X_BLUEBIRD_LAYOUT'] ?? null;
        return is_string($layout) && $layout !== '' ? $layout : null;
    }

    /**
     * Server action requested (header `X-Bluebird-Action` or form field `_action`).
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#action
     */
    public static function actionName(): ?string
    {
        $name = $_SERVER['HTTP_X_BLUEBIRD_ACTION'] ?? $_POST['_action'] ?? self::json()['_action'] ?? null;
        if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_\-]*$/', $name)) {
            return null;
        }
        return $name;
    }

    /**
     * True when the client expects JSON (fetch/XHR, Accept header or Bluebird action).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function wantsJson(): bool
    {
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        if (str_contains($accept, 'application/json')) {
            return true;
        }
        if (isset($_SERVER['HTTP_X_BLUEBIRD_ACTION'])) {
            return true;
        }
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest' && !str_contains($accept, 'text/html');
    }

    // ------------------------------------------------------------------
    // Input
    // ------------------------------------------------------------------

    /**
     * Parsed JSON body (memoized per request).
     *
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * $total = Request::json()['total'] ?? 0;
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function json(): array
    {
        if (self::$jsonPayload !== null) {
            return self::$jsonPayload;
        }

        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
        if ($contentType !== '' && !str_contains($contentType, 'json')) {
            return self::$jsonPayload = [];
        }

        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return self::$jsonPayload = [];
        }

        $decoded = json_decode($raw, true);
        return self::$jsonPayload = is_array($decoded) ? $decoded : [];
    }

    /**
     * Input value from JSON body, POST or query string (in that order).
     *
     * @param string $key Field name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * Request::input('email');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function input(string $key, mixed $default = null): mixed
    {
        $json = self::json();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }
        if (array_key_exists($key, $_POST)) {
            return $_POST[$key];
        }
        return $_GET[$key] ?? $default;
    }

    /**
     * Query string value.
     *
     * @param string $key Field name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * $page = (int) Request::query('page', 1);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    /**
     * All input merged (query < POST < JSON). Internal fields (`_csrf`, `_action`, `_method`) are removed.
     *
     * @return array<string, mixed>
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function all(): array
    {
        $data = array_merge($_GET, $_POST, self::json());
        unset($data['_csrf'], $data['_csrf_token'], $data['_action'], $data['_method']);
        return $data;
    }

    /**
     * Only the given keys from the input.
     *
     * @param array<int, string> $keys Field names.
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * DB::insert('clients', Request::only(['name', 'email']));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function only(array $keys): array
    {
        $all = self::all();
        return array_intersect_key($all, array_flip($keys));
    }

    /**
     * Uploaded file array or null.
     *
     * @param string $key Field name.
     * @return array|null
     *
     * @example
     * ```php
     * $file = Request::file('comprobante') ?? fail('Elegí un archivo');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function file(string $key): ?array
    {
        $file = $_FILES[$key] ?? null;
        return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? $file : null;
    }

    /**
     * All request headers (normalized names, memoized).
     *
     * @return array<string, string>
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function headers(): array
    {
        if (self::$headers !== null) {
            return self::$headers;
        }

        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($name) && str_starts_with($name, 'HTTP_')) {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['Content-Length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }
        return self::$headers = $headers;
    }

    /**
     * One request header (case-insensitive).
     *
     * @param string $key Field name.
     * @param string|null $default Returned when it is missing.
     * @return string|null
     *
     * @example
     * ```php
     * Request::header('X-Signature');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function header(string $key, ?string $default = null): ?string
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
        if (isset($_SERVER[$serverKey])) {
            return (string) $_SERVER[$serverKey];
        }
        foreach (self::headers() as $name => $value) {
            if (strcasecmp($name, $key) === 0) {
                return $value;
            }
        }
        return $default;
    }

    /**
     * Token of the `Authorization: Bearer` header, or null.
     *
     * @return string|null
     *
     * @example
     * ```php
     * $claims = Jwt::decode(Request::bearerToken() ?? '');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#api-keys
     */
    public static function bearerToken(): ?string
    {
        $header = self::header('Authorization') ?? (string) ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (str_starts_with($header, 'Bearer ')) {
            return trim(substr($header, 7));
        }
        return null;
    }

    /**
     * Client IP. `X-Forwarded-For` is trusted only when the direct peer is a trusted proxy
     * (TRUSTED_PROXIES, default 127.0.0.1 / ::1 = your local Nginx).
     *
     * @return string
     *
     * @example
     * ```php
     * Request::ip();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        if (!self::fromTrustedProxy()) {
            return $remote;
        }

        $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? '');
        if ($forwarded === '') {
            return $remote;
        }
        $ips = array_reverse(array_map('trim', explode(',', $forwarded)));
        $trusted = array_map('trim', explode(',', Config::$TRUSTED_PROXIES));
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, $trusted, true)) {
                return $ip;
            }
        }
        return $remote;
    }

    /**
     * Returns the client User-Agent header (empty string when absent).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function userAgent(): string
    {
        return trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    /**
     * True when the request reached the app through HTTPS (directly or via a trusted proxy).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function isSecure(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (self::fromTrustedProxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        return false;
    }

    /**
     * True when the direct peer is in TRUSTED_PROXIES.
     *
     * @return bool
     */
    private static function fromTrustedProxy(): bool
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $trusted = array_map('trim', explode(',', Config::$TRUSTED_PROXIES));
        return in_array($remote, $trusted, true) || in_array('*', $trusted, true);
    }

    /**
     * Ends the request with 405 unless the method is allowed.
     *
     * @param string ...$allowedMethods Accepted verbs.
     *
     * @example
     * ```php
     * Request::assertMethod('POST');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function assertMethod(string ...$allowedMethods): void
    {
        $allowed = array_map('strtoupper', $allowedMethods);
        if (!in_array(self::getMethod(), $allowed, true)) {
            Response::header('Allow', implode(', ', $allowed));
            Response::error('Method `' . self::getMethod() . '` not allowed. Allowed: ' . implode(', ', $allowed), 405);
        }
    }

    // ------------------------------------------------------------------
    // Route-file verb handlers
    // ------------------------------------------------------------------

    /**
     * Runs the handler when the HTTP method matches.
     *
     * Accepted forms:
     *   Request::GET(fn () => [...]);
     *   Request::GET(['cache' => 60], fn () => [...]);              // cache seconds
     *   Request::GET([Auth::class], fn () => [...]);                // middlewares
     *   Request::POST(['csrf' => false], [Auth::class], fn () => ...);
     *
     * Handler return values: array/object → JSON, string → HTML, null → whatever was echoed.
     *
     * @param string $method HTTP verb.
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::route('GET', ['cache' => 60], fn () => DB::fetchAll('SELECT * FROM products'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function route(string $method, mixed ...$args): void
    {
        $upper = strtoupper($method);
        if (!in_array($upper, self::$allowedMethods, true)) {
            self::$allowedMethods[] = $upper;
            if ($upper === 'GET' && !in_array('HEAD', self::$allowedMethods, true)) {
                self::$allowedMethods[] = 'HEAD';
            }
        }

        $current = self::getMethod();
        if ($upper !== $current && !($upper === 'GET' && $current === 'HEAD')) {
            return;
        }

        [$options, $middlewares, $callback] = self::parseRouteArgs($args);
        self::$routeHandled = true;

        if (!self::isSafeMethod() && ($options['csrf'] ?? true) !== false && Security::requestNeedsCsrf()) {
            if (!Security::validateCsrfToken()) {
                Response::error('CSRF token mismatch. Reload the page and try again.', 419);
            }
        }

        foreach ($middlewares as $mw) {
            if (self::executeMiddleware($mw) === false) {
                Response::error('Forbidden', 403);
            }
        }

        $ttl = self::cacheTtl($options);
        $cacheKey = null;
        $driver = (string) ($options['driver'] ?? Config::$CACHE_DRIVER);

        if ($ttl !== null && in_array($current, ['GET', 'HEAD'], true)) {
            // `by_session` => true: one copy per session/token. Omitted: one per signed-in user or token. false: shared by everyone.
            $identity = match ($options['by_session'] ?? null) {
                null => self::bearerToken() ?? (string) ($_SERVER['HTTP_X_API_KEY'] ?? (Auth::check() ? 'u:' . Auth::id() : '')),
                false => '',
                default => self::bearerToken() ?? Session::id(),
            };
            $cacheKey = 'route:' . md5(Config::$DIR_PROJECT . '|' . self::uri() . '|' . (self::isPartial() ? 'p' : '') . '|' . $identity);
            $cached = Cache::get($cacheKey, null, $driver);
            if (is_array($cached) && isset($cached['body'])) {
                Response::send((string) $cached['body'], (int) ($cached['status'] ?? 200), ((array) ($cached['headers'] ?? [])) + ['X-Lila-Cache' => 'HIT']);
            }
        }

        try {
            ob_start();
            $result = call_user_func($callback, ...array_values(self::$params));
            $output = (string) ob_get_clean();

            if (is_array($result) || is_object($result)) {
                Response::json($result);
            }
            if (is_string($result) && $output === '') {
                $output = $result;
            }
            Response::html($output, http_response_code() ?: 200);
        } catch (HaltResponse $halt) {
            $last = Response::$last;
            if ($cacheKey !== null && $last !== null && $last['status'] === 200) {
                Cache::set($cacheKey, $last, $ttl ?? 60, $driver);
            }
            throw $halt;
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return int|null
     */
    private static function cacheTtl(array $options): ?int
    {
        $cache = $options['cache'] ?? false;
        if ($cache === false || $cache === null || Config::isDev()) {
            return null;
        }
        if (is_int($cache)) {
            return $cache;
        }
        return (int) ($options['cache_ttl'] ?? $options['ttl'] ?? 60);
    }

    /**
     * Handler for GET. Arrays are sent as JSON and strings as HTML.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::GET(['cache' => 60], fn () => DB::fetchAll('SELECT * FROM products'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function GET(mixed ...$args): void
    {
        self::route('GET', ...$args);
    }

    /**
     * Handler for POST. Arrays are sent as JSON and strings as HTML.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::POST([Middleware\Auth::class], function () {
     *     $data = Validate::assert(Request::all(), ['name' => 'required']);
     *     return ['id' => DB::insert('products', $data)];
     * });
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function POST(mixed ...$args): void
    {
        self::route('POST', ...$args);
    }

    /**
     * Handler for PUT.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::PUT(fn () => ['updated' => DB::update('products', Request::only(['name']), 'id = ?', [param('id')])]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function PUT(mixed ...$args): void
    {
        self::route('PUT', ...$args);
    }

    /**
     * Handler for DELETE.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::DELETE(fn () => ['deleted' => DB::delete('products', 'id = ?', [param('id')])]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function DELETE(mixed ...$args): void
    {
        self::route('DELETE', ...$args);
    }

    /**
     * Handler for PATCH.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::PATCH(fn () => ['updated' => DB::update('products', Request::only(['price']), 'id = ?', [param('id')])]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function PATCH(mixed ...$args): void
    {
        self::route('PATCH', ...$args);
    }

    /**
     * Handler for OPTIONS (CORS preflight is answered by the framework).
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#cors
     */
    public static function OPTIONS(mixed ...$args): void
    {
        self::route('OPTIONS', ...$args);
    }

    /**
     * Handler for HEAD.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function HEAD(mixed ...$args): void
    {
        self::route('HEAD', ...$args);
    }

    /**
     * Handler for several verbs: `Request::match(['GET', 'POST'], fn () => ...)`.
     *
     * @param array<int, string> $methods Verbs.
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::match(['GET', 'POST'], fn () => ['ok' => true]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function match(array $methods, mixed ...$args): void
    {
        foreach ($methods as $m) {
            self::route((string) $m, ...$args);
        }
    }

    /**
     * Handler for any verb.
     *
     * @param mixed ...$args [options], [middlewares], handler (the first two are optional).
     *
     * @example
     * ```php
     * Request::any(fn () => ['method' => Request::method()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#verbos
     */
    public static function any(mixed ...$args): void
    {
        self::route(self::getMethod(), ...$args);
    }

    /**
     * Handler for any other verb, by its name.
     *
     * @param string $name Verb.
     * @param array $arguments Same arguments as route().
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#request
     */
    public static function __callStatic(string $name, array $arguments): void
    {
        self::route($name, ...$arguments);
    }

    /**
     * @param array $args [options], [middlewares], handler (the first two are optional).
     * @return array{0: array<string, mixed>, 1: array<int, mixed>, 2: callable}
     */
    private static function parseRouteArgs(array $args): array
    {
        if ($args === []) {
            throw new \InvalidArgumentException('Route definition requires a callable handler.');
        }

        if (count($args) === 1 && is_array($args[0]) && !is_callable($args[0])) {
            $args = $args[0];
        }

        $callback = array_pop($args);
        if (!is_callable($callback)) {
            throw new \InvalidArgumentException('The last argument of a route definition must be callable.');
        }

        $options = [];
        $middlewares = [];
        foreach ($args as $arg) {
            if (is_array($arg) && !is_callable($arg)) {
                if ($arg !== [] && !array_is_list($arg)) {
                    $options = array_merge($options, $arg);
                } else {
                    array_push($middlewares, ...$arg);
                }
            } else {
                $middlewares[] = $arg;
            }
        }

        return [$options, $middlewares, $callback];
    }

    /**
     * Executes one middleware. Supports callables, class names and objects exposing
     * `handle()`, `process()` or `__invoke()`. Returning `false` denies the request (403).
     *
     * @param mixed $middleware Callable, class name or object.
     * @return bool false when the request was denied.
     *
     * @link https://seip25.github.io/LilaPHP/security.html#middleware
     */
    public static function executeMiddleware(mixed $middleware): bool
    {
        if (is_callable($middleware)) {
            return call_user_func($middleware) !== false;
        }

        if (is_string($middleware) && class_exists($middleware)) {
            if (method_exists($middleware, 'handle') && (new \ReflectionMethod($middleware, 'handle'))->isStatic()) {
                return $middleware::handle() !== false;
            }
            $middleware = new $middleware();
        }

        if (is_object($middleware)) {
            foreach (['handle', 'process', '__invoke'] as $method) {
                if (method_exists($middleware, $method)) {
                    return $middleware->$method() !== false;
                }
            }
        }

        throw new \InvalidArgumentException('Invalid middleware: ' . (is_string($middleware) ? $middleware : get_debug_type($middleware)));
    }
}

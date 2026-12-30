<?php

declare(strict_types=1);

namespace Core;

/**
 * HTTP response emitter.
 *
 * Every terminal method writes the response and throws {@see HaltResponse}
 * instead of calling `exit`, so code after it never runs and long-running
 * runtimes (FrankenPHP worker mode) keep the process alive.
 *
 * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
 */
class Response
{
    /** Output buffer level that belongs to the server, recorded by App at request start. */
    public static int $baseObLevel = 0;

    /** @var array{status:int, headers:array<string,string>, body:string}|null Last response sent (used by route cache). */
    public static ?array $last = null;

    /** @var array<string, string> Headers queued to be sent with the next response (Vary, toasts...). */
    private static array $queued = [];

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function reset(): void
    {
        self::$last = null;
        self::$queued = [];
    }

    /**
     * Queues a header that will be attached to the response when it is sent.
     *
     * @param string $name Header name.
     * @param string $value Header value.
     *
     * @example
     * ```php
     * Response::header('X-Robots-Tag', 'noindex');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function header(string $name, string $value): void
    {
        self::$queued[$name] = $value;
        if (!headers_sent()) {
            header("{$name}: {$value}");
        }
    }

    /**
     * Low level sender: discards pending output, writes status, headers and body, then halts.
     *
     * @param string $body Body.
     * @param int $status HTTP status.
     * @param array<string, string> $headers Extra headers, name => value.
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function send(string $body, int $status = 200, array $headers = []): never
    {
        self::discardOutput();

        if (!headers_sent()) {
            http_response_code($status);
            foreach ($headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }

        self::$last = ['status' => $status, 'headers' => $headers, 'body' => $body];

        if (Request::getMethod() !== 'HEAD') {
            echo $body;
        }

        throw new HaltResponse();
    }

    /**
     * Sends a JSON response.
     *
     * @param mixed $data Any value json_encode() accepts.
     * @param int $status HTTP status.
     * @param array<string, string> $headers Extra headers, name => value.
     * @return never
     *
     * @example
     * ```php
     * Response::json(['id' => $id], 201);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): never
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        if (Config::$DEBUG) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $json = json_encode($data, $flags);
        if ($json === false) {
            $json = (string) json_encode(['status' => 'error', 'code' => 500, 'message' => 'JSON encoding failure: ' . json_last_error_msg()]);
            $status = 500;
        }

        self::applyCorsHeaders();
        self::send($json, $status, ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    /**
     * Sends a standardized JSON error: `{status: "error", code, message, errors?}`.
     *
     * @param string $message Text for the user.
     * @param int $status HTTP status.
     * @param array|null $errors Errors by field.
     * @return never
     *
     * @example
     * ```php
     * Response::error('Sin stock', 409);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function error(string $message, int $status = 400, ?array $errors = null): never
    {
        $payload = ['status' => 'error', 'code' => $status, 'message' => $message];
        if ($errors !== null) {
            $payload['errors'] = $errors;
        }
        self::json($payload, $status);
    }

    /**
     * Sends an HTML response.
     *
     * @param string $html Fragment or page.
     * @param int $status HTTP status.
     * @param array<string, string> $headers Extra headers, name => value.
     * @return never
     *
     * @example
     * ```php
     * Response::html('<p>Listo</p>');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function html(string $html, int $status = 200, array $headers = []): never
    {
        self::send($html, $status, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    /**
     * Sends a plain text response.
     *
     * @param string $text Plain text.
     * @param int $status HTTP status.
     * @return never
     *
     * @example
     * ```php
     * Response::text('ok');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function text(string $text, int $status = 200): never
    {
        self::send($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * Sends an empty 204 response.
     *
     * @return never
     *
     * @example
     * ```php
     * Response::noContent();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function noContent(): never
    {
        self::send('', 204);
    }

    /**
     * Redirects the browser.
     *
     * For Bluebird SPA requests (fetch) it answers 200 + `X-Bluebird-Redirect`, so the
     * client navigates without a full reload. An optional flash message is shown as a toast.
     *
     * @param string $url Path of the app or URL of the same host.
     * @param int $status HTTP status.
     * @param string|null $flash Toast shown on the next page.
     * @param string $flashType success, info, warning or error.
     * @return never
     *
     * @example
     * ```php
     * Response::redirect('/panel', flash: 'Guardado');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function redirect(string $url, int $status = 302, ?string $flash = null, string $flashType = 'success'): never
    {
        // Prefetches are speculative: they must not queue (or consume) toasts.
        if ($flash !== null && $flash !== '' && !Request::isPrefetch()) {
            Session::flash($flashType, $flash);
        }

        $url = self::safeUrl($url);

        // Actions/forms sent with fetch get JSON + X-Bluebird-Redirect (the client navigates).
        // GET navigations get a real 302: fetch follows it and the client renders the final page.
        if (Request::isBluebird() && !in_array(Request::getMethod(), ['GET', 'HEAD'], true)) {
            self::json(['status' => 'success', 'redirect' => $url], 200, ['X-Bluebird-Redirect' => $url]);
        }

        self::send('', $status, ['Location' => $url]);
    }

    /**
     * Redirects to the previous page (same-origin Referer) or to a fallback.
     *
     * @param string $fallback Used when there is no previous page.
     * @param string|null $flash Toast shown on the next page.
     * @param string $flashType success, info, warning or error.
     * @return never
     *
     * @example
     * ```php
     * Response::back(flash: 'Guardado');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function back(string $fallback = '/', ?string $flash = null, string $flashType = 'success'): never
    {
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $target = $fallback;
        if ($ref !== '') {
            $parts = parse_url($ref);
            $host = $_SERVER['HTTP_HOST'] ?? '';
            if (($parts['host'] ?? '') !== '' && isset($parts['port'])) {
                $parts['host'] .= ':' . $parts['port'];
            }
            if (($parts['host'] ?? '') === $host) {
                $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            }
        }
        self::redirect($target, 302, $flash, $flashType);
    }

    /**
     * Only allows relative URLs or absolute URLs pointing to this app (prevents open redirects).
     *
     * @param string $url URL that may come from the user.
     * @return string The same URL, or '/' when it leaves the app.
     *
     * @example
     * ```php
     * Response::safeUrl((string) input('next', '/'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function safeUrl(string $url): string
    {
        // Browsers drop control characters and read `\` as `/`: "/\t//evil.com" and "http://evil.com\@app.com" leave the site.
        $url = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $url));
        if ($url === '' || str_contains(substr($url, 0, strcspn($url, '?#')), '\\')) {
            return '/';
        }
        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? '/' : $url;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '/'; // javascript://app.com/%0aalert(1) has a valid host too
        }
        $appHost = strtolower((string) parse_url(Config::$APP_URL, PHP_URL_HOST));
        $reqHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $host === $appHost || $host === $reqHost ? $url : '/';
    }

    /**
     * Streams output produced by a callback (Server-Sent Events, large exports...).
     *
     * @param callable $callback Writes the output with echo.
     * @param int $status HTTP status.
     * @param string $contentType MIME type.
     * @return never
     *
     * @example
     * ```php
     * Response::stream(function () { foreach (range(1, 5) as $i) { echo "{$i}\n"; flush(); } }, contentType: 'text/plain');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function stream(callable $callback, int $status = 200, string $contentType = 'text/plain; charset=utf-8'): never
    {
        self::discardOutput();
        if (!headers_sent()) {
            http_response_code($status);
            header("Content-Type: {$contentType}");
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
        }
        self::applyCorsHeaders();
        flush();
        $callback();
        flush();
        throw new HaltResponse();
    }

    /**
     * Sends a file from disk.
     *
     * @param string $filePath Absolute path. Check permissions before calling.
     * @param string|null $downloadName Name seen by the user.
     * @param bool $inline true = open in the browser, false = download.
     * @return never
     *
     * @example
     * ```php
     * Response::file(storage_path('facturas/001.pdf'), 'factura-001.pdf', inline: true);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function file(string $filePath, ?string $downloadName = null, bool $inline = false): never
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            self::error('File not found', 404);
        }

        self::discardOutput();
        $mime = mime_content_type($filePath) ?: 'application/octet-stream';
        $name = str_replace(['"', "\r", "\n"], '', $downloadName ?? basename($filePath));

        if (!headers_sent()) {
            http_response_code(200);
            header("Content-Type: {$mime}");
            header(($inline ? 'Content-Disposition: inline' : 'Content-Disposition: attachment') . "; filename=\"{$name}\"; filename*=UTF-8''" . rawurlencode($name));
            header('Content-Length: ' . filesize($filePath));
            header('X-Content-Type-Options: nosniff');
        }

        if (Request::getMethod() !== 'HEAD') {
            readfile($filePath);
        }
        throw new HaltResponse();
    }

    /**
     * Applies CORS headers. Empty CORS_ALLOWED_ORIGINS = same-origin only (no header).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#cors
     */
    public static function applyCorsHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        $allowed = trim(Config::$CORS_ALLOWED_ORIGINS);
        if ($allowed === '') {
            return;
        }

        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($allowed === '*') {
            header('Access-Control-Allow-Origin: *');
        } else {
            $origins = array_map('trim', explode(',', $allowed));
            if ($origin === '' || !in_array($origin, $origins, true)) {
                return;
            }
            header("Access-Control-Allow-Origin: {$origin}");
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin', false);
        }

        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-API-Key, X-CSRF-Token');
        header('Access-Control-Max-Age: 86400');
    }

    /**
     * Answers CORS preflight requests.
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#cors
     */
    public static function handlePreflight(): void
    {
        if (Request::getMethod() === 'OPTIONS' && isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
            self::applyCorsHeaders();
            self::send('', 204);
        }
    }

    /**
     * Disables browser/proxy caching for private responses.
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function setPrivateCache(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
        }
    }

    /**
     * Throws HaltResponse without writing anything else (output already echoed).
     *
     * @return never
     *
     * @example
     * ```php
     * echo 'listo'; Response::halt();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function halt(): never
    {
        throw new HaltResponse();
    }

    /**
     * @internal Drops buffered output so a file or stream can be sent clean (also used by Upload::serve()).
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function discardOutput(): void
    {
        while (ob_get_level() > self::$baseObLevel) {
            ob_end_clean();
        }
    }

    /**
     * @param string ...$allowedMethods Accepted verbs.
     * @deprecated Kept for backward compatibility.
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function assertMethod(string ...$allowedMethods): void
    {
        Request::assertMethod(...$allowedMethods);
    }

    /**
     * @return string
     * @deprecated Use Request::getMethod().
     *
     * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
     */
    public static function getMethod(): string
    {
        return Request::getMethod();
    }
}

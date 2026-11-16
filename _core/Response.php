<?php

declare(strict_types=1);

namespace Core;

/**
 * HTTP response emitter.
 *
 * Every terminal method writes the response and throws {@see HaltResponse}
 * instead of calling `exit`, so code after it never runs and long-running
 * runtimes (FrankenPHP worker mode) keep the process alive.
 */
class Response
{
    /** Output buffer level that belongs to the server, recorded by App at request start. */
    public static int $baseObLevel = 0;

    /** @var array{status:int, headers:array<string,string>, body:string}|null Last response sent (used by route cache). */
    public static ?array $last = null;

    /** @var array<string, string> Headers queued to be sent with the next response (Vary, toasts...). */
    private static array $queued = [];

    public static function reset(): void
    {
        self::$last = null;
        self::$queued = [];
    }

    /**
     * Queues a header that will be attached to the response when it is sent.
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
     * @param array<string, string> $headers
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
     * @param array<string, string> $headers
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
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): never
    {
        self::send($html, $status, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    /**
     * Sends a plain text response.
     */
    public static function text(string $text, int $status = 200): never
    {
        self::send($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * Sends an empty 204 response.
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
     */
    public static function safeUrl(string $url): string
    {
        $url = str_replace(["\r", "\n"], '', $url);
        if ($url === '' || (str_starts_with($url, '/') && !str_starts_with($url, '//') && !str_starts_with($url, '/\\'))) {
            return $url === '' ? '/' : $url;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $appHost = parse_url(Config::$APP_URL, PHP_URL_HOST);
        $reqHost = explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0];
        if ($host !== null && ($host === $appHost || $host === $reqHost)) {
            return $url;
        }
        return '/';
    }

    /**
     * Streams output produced by a callback (Server-Sent Events, large exports...).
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
     */
    public static function setPrivateCache(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
        }
    }

    /**
     * Throws HaltResponse without writing anything else (output already echoed).
     */
    public static function halt(): never
    {
        throw new HaltResponse();
    }

    private static function discardOutput(): void
    {
        while (ob_get_level() > self::$baseObLevel) {
            ob_end_clean();
        }
    }

    /** @deprecated Kept for backward compatibility. */
    public static function assertMethod(string ...$allowedMethods): void
    {
        Request::assertMethod(...$allowedMethods);
    }

    /** @deprecated Use Request::getMethod(). */
    public static function getMethod(): string
    {
        return Request::getMethod();
    }
}

<?php

declare(strict_types=1);

namespace Core;

/**
 * High-Performance HTTP Client & cURL Wrapper.
 *
 * Provides connection pooling, automatic JSON serialization/deserialization,
 * configurable timeouts, configurable SSL verification, and concurrent `curl_multi_*` asynchronous execution.
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#http
 */
class Http
{
    /**
     * Sends a GET HTTP request and parses response JSON/headers.
     *
     * @param string $url Target endpoint URL
     * @param array $headers Optional HTTP header strings
     * @param int $timeout Timeout in seconds (default: 10)
     * @param bool $sslVerify Enable or disable SSL certificate verification (default: true)
     * @return array<string, mixed> Response map `['status' => int, 'body' => string, 'json' => array|null, 'time_ms' => float]`
     *
     * @example
     * ```php
     * $res = Http::get('https://api.ejemplo.com/items', ['Authorization' => 'Bearer ' . env('TOKEN')]);
     * if ($res['status'] === 200) { $items = $res['json']; }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#http
     */
    public static function get(string $url, array $headers = [], int $timeout = 10, bool $sslVerify = true): array
    {
        return self::send('GET', $url, null, $headers, $timeout, $sslVerify);
    }

    /**
     * Sends a POST request with JSON or form payload.
     *
     * @param string $url Target endpoint URL
     * @param mixed $payload Array dictionary (auto JSON encoded) or raw string payload
     * @param array $headers Optional HTTP header strings
     * @param int $timeout Timeout in seconds (default: 10)
     * @param bool $sslVerify Enable or disable SSL certificate verification (default: true)
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * Http::post('https://api.ejemplo.com/items', ['nombre' => 'x']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#http
     */
    public static function post(string $url, mixed $payload = [], array $headers = [], int $timeout = 10, bool $sslVerify = true): array
    {
        return self::send('POST', $url, $payload, $headers, $timeout, $sslVerify);
    }

    /**
     * Sends a customizable HTTP request (`PUT`, `DELETE`, `PATCH`, etc.).
     *
     * @param string $method HTTP method string
     * @param string $url Target URL
     * @param mixed $payload Payload data
     * @param array $headers HTTP header strings
     * @param int $timeout Request timeout seconds
     * @param bool $sslVerify Enable or disable SSL certificate verification (default: true)
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * Http::send('DELETE', 'https://api.ejemplo.com/items/5');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#http
     */
    public static function send(string $method, string $url, mixed $payload = null, array $headers = [], int $timeout = 10, bool $sslVerify = true): array
    {
        $start = microtime(true);
        $ch = self::handle($method, $url, $payload, $headers, $timeout, $sslVerify);
        curl_setopt($ch, CURLOPT_HEADER, true);

        $response = curl_exec($ch);
        $timeMs = round((microtime(true) - $start) * 1000, 2);

        if ($response === false) {
            $error = curl_error($ch);
            // Query strings and user:pass@ may carry keys: they stay out of the log.
            $logUrl = (string) preg_replace('#//[^/@]*@#', '//', explode('?', $url)[0]);
            Logger::error("HTTP Client Error [{$method} {$logUrl}]: {$error}");
            return [
                'status' => 0,
                'error' => $error,
                'body' => '',
                'json' => null,
                'time_ms' => $timeMs
            ];
        }

        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $body = substr($response, $headerSize);
        $json = json_decode($body, true);

        return [
            'status' => $status,
            'body' => $body,
            'json' => json_last_error() === JSON_ERROR_NONE ? $json : null,
            'time_ms' => $timeMs
        ];
    }

    /**
     * Executes multiple concurrent cURL requests asynchronously.
     *
     * @param array<string, array> $requests Map of request descriptors `['req1' => ['url' => '...', 'method' => 'GET']]`
     * @param bool $sslVerify Enable or disable SSL certificate verification (default: true)
     * @return array<string, array> Map of results per request key
     *
     * @example
     * ```php
     * $all = Http::multi(['a' => ['url' => 'https://api.uno.com'], 'b' => ['url' => 'https://api.dos.com', 'method' => 'POST', 'payload' => ['x' => 1]]]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#http
     */
    public static function multi(array $requests, bool $sslVerify = true): array
    {
        $mh = curl_multi_init();
        $handles = [];
        $results = [];

        foreach ($requests as $key => $req) {
            $ch = self::handle(
                (string) ($req['method'] ?? 'GET'),
                (string) ($req['url'] ?? ''),
                $req['payload'] ?? null,
                (array) ($req['headers'] ?? []),
                (int) ($req['timeout'] ?? 10),
                (bool) ($req['ssl_verify'] ?? $sslVerify),
                true
            );
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $json = json_decode($body, true);

            $results[$key] = [
                'status' => $code,
                'body' => $body,
                'json' => json_last_error() === JSON_ERROR_NONE ? $json : null
            ];
            curl_multi_remove_handle($mh, $ch);
        }

        curl_multi_close($mh);
        return $results;
    }

    /**
     * Builds a cURL handle. Only http and https are allowed: with a URL that comes from the user, `file://` would read
     * files of the server.
     *
     * @param string $method
     * @param string $url
     * @param mixed $payload
     * @param array<int|string, string> $headers
     * @param int $timeout
     * @param bool $sslVerify
     * @param bool $rawIsJson
     * @return \CurlHandle
     */
    private static function handle(string $method, string $url, mixed $payload, array $headers, int $timeout, bool $sslVerify, bool $rawIsJson = false): \CurlHandle
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
        } else {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);
        // PHP for Windows ships without CA certificates: use the ones of Windows unless php.ini names a file.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }

        $lines = self::headerLines($headers);
        if ($payload !== null) {
            $isJson = is_array($payload) || $rawIsJson;
            if ($isJson && preg_grep('/^Content-Type:/i', $lines) === []) {
                $lines[] = 'Content-Type: application/json';
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($payload) ? (string) json_encode($payload, JSON_UNESCAPED_UNICODE) : (string) $payload);
        }
        if ($lines !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $lines);
        }
        return $ch;
    }

    /**
     * Accepts `['Accept: text/html']` and `['Accept' => 'text/html']`. Line breaks are removed (header injection).
     *
     * @param array<int|string, string> $headers
     * @return array<int, string>
     */
    private static function headerLines(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $line = is_string($name) ? "{$name}: {$value}" : (string) $value;
            $lines[] = str_replace(["\r", "\n"], '', $line);
        }
        return $lines;
    }
}

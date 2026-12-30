<?php

declare(strict_types=1);

namespace Core;

/**
 * Request lifecycle.
 *
 * `App::handle()` serves exactly one request and leaves no state behind, so it can be called:
 *   - once per process (php -S, php-fpm, FrankenPHP classic mode) → public/index.php
 *   - in a loop (FrankenPHP worker mode)                           → public/worker.php
 *
 * @link https://seip25.github.io/LilaPHP/index.html#como-encaja
 */
class App
{
    /** @var array<int, callable> Callbacks executed at the end of each request. */
    private static array $terminating = [];

    /**
     * Entry point of public/index.php: handles the request and sends the response.
     *
     * @example
     * ```php
     * Core\App::run();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/index.html#como-encaja
     */
    public static function run(): void
    {
        self::handle();
    }

    /**
     * Handles one request. Resets the per-request state, applies security and dispatches the route. worker.php calls it in a loop.
     *
     * @link https://seip25.github.io/LilaPHP/index.html#como-encaja
     */
    public static function handle(): void
    {
        if (!defined('LILAPHP_START_TIME')) {
            define('LILAPHP_START_TIME', microtime(true));
        }

        Response::$baseObLevel = ob_get_level();
        Cache::reset();
        Request::reset();
        Response::reset();
        Page::reset();
        Template::reset();
        Vite::reset();
        Desktop::reset();
        Session::reset();
        Auth::reset();
        Admin::reset();
        Security::reset();
        Upload::reset();
        Dispatcher::$context = null;

        try {
            \Cli\Migrate::autoMigrate();
            Security::guardDesktop();
            Desktop::boot();
            Response::handlePreflight();
            Security::applyGeneralSecurityHeaders();

            if (Config::$RATE_LIMIT > 0 && !Security::rateLimit(Config::$RATE_LIMIT, Config::$RATE_LIMIT_WINDOW)) {
                View::error(429, 'Demasiadas solicitudes. Esperá un momento.');
            }

            Dispatcher::dispatch();
        } catch (HaltResponse) {
            // Response already sent.
        } catch (\Throwable $e) {
            self::renderException($e);
        } finally {
            Session::close();
            foreach (self::$terminating as $callback) {
                try {
                    $callback();
                } catch (\Throwable) {
                }
            }
            self::$terminating = [];
        }
    }

    /**
     * Registers a callback that runs after the response (logging, cleanup...).
     *
     * @param callable $callback Runs once, after the response was sent.
     *
     * @example
     * ```php
     * App::terminating(fn () => Logger::info('respuesta enviada'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/index.html#como-encaja
     */
    public static function terminating(callable $callback): void
    {
        self::$terminating[] = $callback;
    }

    /**
     * Logs an uncaught exception and sends a 500 (JSON or HTML) response.
     *
     * @param \Throwable $e Exception to turn into an error page (HTML) or JSON.
     *
     * @link https://seip25.github.io/LilaPHP/index.html#como-encaja
     */
    public static function renderException(\Throwable $e): void
    {
        Logger::error(get_class($e) . ': ' . $e->getMessage(), [
            'file' => $e->getFile() . ':' . $e->getLine(),
            'uri' => $_SERVER['REQUEST_URI'] ?? '',
            'trace' => Config::$DEBUG ? $e->getTraceAsString() : null,
        ]);

        try {
            $status = 500;
            if ($e instanceof HttpException) {
                $status = $e->getCode();
            }

            if (Config::$DEBUG && $status === 500) {
                if (Request::wantsJson() || Dispatcher::$context === 'routes') {
                    Response::json([
                        'status' => 'error',
                        'code' => 500,
                        'message' => $e->getMessage(),
                        'exception' => get_class($e),
                        'file' => $e->getFile() . ':' . $e->getLine(),
                        'trace' => explode("\n", $e->getTraceAsString()),
                    ], 500);
                }
                Response::html(self::debugPage($e), 500);
            }

            View::error($status, $status === 500 ? 'Ocurrió un error inesperado.' : $e->getMessage());
        } catch (HaltResponse) {
        } catch (\Throwable $inner) {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo Config::$DEBUG ? 'Error while rendering the error page: ' . $inner->getMessage() : 'Internal Server Error';
        }
    }

    /**
     * Error page of development, with message, file and trace.
     *
     * @param \Throwable $e
     * @return string
     */
    private static function debugPage(\Throwable $e): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $class = $esc(get_class($e));
        $msg = $esc($e->getMessage());
        $where = $esc($e->getFile() . ':' . $e->getLine());
        $trace = $esc($e->getTraceAsString());

        $snippet = '';
        if (is_readable($e->getFile())) {
            $lines = file($e->getFile()) ?: [];
            $start = max(0, $e->getLine() - 6);
            foreach (array_slice($lines, $start, 11, true) as $i => $line) {
                $n = $i + 1;
                $cls = $n === $e->getLine() ? ' class="hl"' : '';
                $snippet .= "<span{$cls}><b>{$n}</b>" . $esc(rtrim($line, "\r\n")) . "</span>\n";
            }
        }

        return <<<HTML
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{$class}</title>
<style>body{margin:0;font:14px/1.5 system-ui,sans-serif;background:#09090b;color:#fafafa}main{max-width:1100px;margin:auto;padding:24px}
h1{font-size:20px;color:#fb7185;margin:0 0 4px}.where{color:#a1a1aa;margin-bottom:16px}pre{background:#18181b;border:1px solid #27272a;border-radius:10px;padding:14px;overflow:auto;font:12px/1.6 ui-monospace,monospace}
pre span{display:block}pre span.hl{background:#88133755}pre b{display:inline-block;width:44px;color:#71717a;font-weight:400}.badge{display:inline-block;background:#27272a;color:#fafafa;border:1px solid #3f3f46;border-radius:6px;padding:2px 8px;font-size:12px;margin-bottom:10px}</style></head>
<body><main><span class="badge">LilaPHP · debug</span><h1>{$class}: {$msg}</h1><div class="where">{$where}</div><pre>{$snippet}</pre><h2>Stack trace</h2><pre>{$trace}</pre></main></body></html>
HTML;
    }
}

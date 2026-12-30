<?php

declare(strict_types=1);

namespace Core;

/**
 * File-system router.
 *
 * Two trees, resolved in this order:
 *   1. app/pages/   → HTML pages (most of the app)          /clientes → pages/clientes/index.php
 *   2. app/routes/  → everything else (JSON APIs, webhooks)  /api/users → routes/api/users.php
 *                                                           /v2/api/product → routes/v2/api/product.php
 *
 * Static matches beat dynamic ones (`[id].php`), and pages beat routes at the same level.
 * Route files also accept trailing segments as parameters (`/api/users/5` → users.php, param `id` = 5).
 * When no handler of a route file matches the HTTP verb, a 405 with `Allow` is sent automatically.
 *
 * @link https://seip25.github.io/LilaPHP/pages.html#rutas-por-archivo
 */
class Dispatcher
{
    /** 'pages' | 'routes' | null — which tree is serving the current request. */
    public static ?string $context = null;

    /** @var array<string, array<int, string>> Directory listing cache (per process). */
    private static array $dirCache = [];

    /**
     * Finds the page or route of the current URL and runs it (404 when there is none).
     *
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#rutas-por-archivo
     */
    public static function dispatch(): never
    {
        self::$context = null;
        $path = Request::path();

        if (str_starts_with($path, '/_lila/')) {
            self::internal($path);
        }

        $segments = $path === '/' ? [] : explode('/', ltrim($path, '/'));
        foreach ($segments as $seg) {
            if (!self::isPublicSegment($seg)) {
                View::error(404, 'Not Found');
            }
        }

        $match = self::resolve($segments);
        if ($match === null) {
            View::error(404, 'La página que buscás no existe.');
        }

        [$tree, $file, $params] = $match;
        self::$context = $tree;

        if ($tree === 'pages') {
            Page::run($file, $params);
        }

        self::runRouteFile($file, $params);
    }

    /**
     * False for empty, hidden (`.x`) and private (`_x`) segments, and for `\`, which Windows reads as a folder separator
     * (`/admin%5Cusers` would skip `_private` folders and the exclusions of `desktop/routes.php`).
     *
     * @param string $segment One part of the URL.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#rutas-por-archivo
     */
    public static function isPublicSegment(string $segment): bool
    {
        return $segment !== '' && $segment[0] !== '.' && $segment[0] !== '_'
            && !str_contains($segment, '..') && strpbrk($segment, "\\\0") === false;
    }

    /**
     * Finds the file serving the given path segments.
     *
     * @param array<int, string> $segments
     * @return array{0: string, 1: string, 2: array<string, string>}|null [tree, file, params]
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#rutas-por-archivo
     */
    public static function resolve(array $segments): ?array
    {
        if (Config::isDesktop()) {
            $deskPages = Config::$DIR_PROJECT . '/desktop/pages';
            $deskRoutes = Config::$DIR_PROJECT . '/desktop/routes';
            $dPage = is_dir($deskPages) ? self::match($deskPages, $segments) : null;
            if ($dPage !== null && $dPage[1] === []) {
                return ['pages', $dPage[0], []];
            }
            $dRoute = is_dir($deskRoutes) ? self::match($deskRoutes, $segments) : null;
            if ($dRoute !== null && $dRoute[1] === []) {
                return ['routes', $dRoute[0], []];
            }
            if ($dPage !== null) {
                return ['pages', $dPage[0], $dPage[1]];
            }
            if ($dRoute !== null) {
                return ['routes', $dRoute[0], $dRoute[1]];
            }
            if (!Desktop::allowsRoute('/' . implode('/', $segments))) {
                return null;
            }
        }

        $pagesDir = Config::$DIR_APP . '/pages';
        $routesDir = Config::$DIR_APP . '/routes';

        $page = is_dir($pagesDir) ? self::match($pagesDir, $segments) : null;
        if ($page !== null && $page[1] === []) {
            return ['pages', $page[0], []];
        }

        $route = is_dir($routesDir) ? self::match($routesDir, $segments) : null;
        if ($route !== null && $route[1] === []) {
            return ['routes', $route[0], []];
        }

        if ($page !== null) {
            return ['pages', $page[0], $page[1]];
        }
        if ($route !== null) {
            return ['routes', $route[0], $route[1]];
        }

        // Legacy REST style: /api/users/5 → routes/api/users.php with id=5 (sub=next segment)
        if (is_dir($routesDir)) {
            for ($i = count($segments) - 1; $i >= 1; $i--) {
                $prefix = implode('/', array_slice($segments, 0, $i));
                // Only resource files (users.php), never folder indexes: /api/typo must stay a 404.
                foreach (["{$routesDir}/{$prefix}.php"] as $file) {
                    if (is_file($file)) {
                        $rest = array_slice($segments, $i);
                        $params = ['id' => $rest[0]];
                        if (isset($rest[1])) {
                            $params['sub'] = $rest[1];
                        }
                        if (count($rest) > 1) {
                            $params['rest'] = implode('/', $rest);
                        }
                        return ['routes', $file, $params];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Recursive matcher for one tree.
     *
     * @param string $dir
     * @param array<int, string> $segments
     * @param array<string, string> $params
     * @return array{0: string, 1: array<string, string>}|null
     */
    private static function match(string $dir, array $segments, array $params = []): ?array
    {
        if ($segments === []) {
            $index = "{$dir}/index.php";
            return is_file($index) ? [$index, $params] : null;
        }

        $seg = $segments[0];
        $rest = array_slice($segments, 1);

        if ($seg !== 'index') {
            if ($rest === [] && is_file("{$dir}/{$seg}.php")) {
                return ["{$dir}/{$seg}.php", $params];
            }
            if (is_dir("{$dir}/{$seg}") && !str_starts_with($seg, '[')) {
                $found = self::match("{$dir}/{$seg}", $rest, $params);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        $catchAll = null;
        foreach (self::listDynamic($dir) as $entry) {
            if (str_starts_with($entry, '[...')) {
                $catchAll ??= $entry;
                continue;
            }
            $isFile = str_ends_with($entry, '.php');
            $name = substr($entry, 1, strpos($entry, ']') - 1);
            if ($isFile && $rest === []) {
                return ["{$dir}/{$entry}", $params + [$name => $seg]];
            }
            if (!$isFile) {
                $found = self::match("{$dir}/{$entry}", $rest, $params + [$name => $seg]);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        if ($catchAll !== null && str_ends_with($catchAll, '.php')) {
            $name = substr($catchAll, 4, strpos($catchAll, ']') - 4);
            return ["{$dir}/{$catchAll}", $params + [$name => implode('/', $segments)]];
        }

        return null;
    }

    /**
     * Lists `[param].php`, `[param]/` and `[...slug].php` entries of a directory.
     *
     * @param string $dir
     * @return array<int, string>
     */
    private static function listDynamic(string $dir): array
    {
        if (isset(self::$dirCache[$dir]) && !Config::isDev()) {
            return self::$dirCache[$dir];
        }
        $entries = [];
        foreach (@scandir($dir) ?: [] as $entry) {
            if (preg_match('/^\[(\.\.\.)?[A-Za-z_][A-Za-z0-9_]*\](\.php)?$/', $entry)) {
                $entries[] = $entry;
            }
        }
        sort($entries);
        return self::$dirCache[$dir] = $entries;
    }

    /**
     * Runs a route file and applies the automatic 405 handling.
     *
     * @param string $file
     * @param array<string, string> $params
     * @return never
     */
    private static function runRouteFile(string $file, array $params): never
    {
        Request::setParams($params);

        ob_start();
        $result = (static function (string $__file, array $params): mixed {
            extract($params, EXTR_SKIP);
            return require $__file;
        })($file, $params);
        $output = (string) ob_get_clean();

        $allowed = array_values(array_unique(Request::getAllowedMethods()));
        if ($allowed !== []) {
            Response::header('Allow', implode(', ', $allowed));
            View::error(405, 'Method `' . Request::getMethod() . '` not allowed. Allowed: ' . implode(', ', $allowed));
        }

        // Plain route script without verb handlers: return an array (JSON) or echo output.
        if (is_array($result)) {
            Response::json($result);
        }
        if ($output !== '') {
            Response::html($output);
        }
        View::error(404, 'Not Found');
    }

    /**
     * Framework endpoints under `/_lila/`.
     *
     * @param string $path
     * @return never
     */
    private static function internal(string $path): never
    {
        if ($path === '/_lila/reload' && Config::isDev()) {
            Response::json(['stamp' => self::devStamp()], 200, ['Cache-Control' => 'no-store']);
        }
        if ($path === '/_lila/ping') {
            Response::json(['status' => 'ok', 'time' => time()], 200, ['Cache-Control' => 'no-store']);
        }
        if (str_starts_with($path, '/_lila/desktop/') && Desktop::isLoopback()) {
            if ($path === '/_lila/desktop/info') {
                $cfg = Desktop::config();
                Response::json([
                    'name' => $cfg['name'] ?? Config::$APP_NAME,
                    'version' => $cfg['version'] ?? '0.1.0',
                    'dataDir' => Config::storage(),
                    'updateUrl' => $cfg['updateUrl'] ?? '',
                ] + (Desktop::trustedCall() ? Desktop::hostInfo() : []), 200, ['Cache-Control' => 'no-store']);
            }
            if ($path === '/_lila/desktop/check-update') {
                Response::json(Desktop::checkUpdate() + ['pending' => Desktop::pendingUpdate()], 200, ['Cache-Control' => 'no-store']);
            }
            if ($path === '/_lila/desktop/update') {
                // GET: status. POST (CSRF): download + verify; the launcher installs it when the window closes.
                if (Request::getMethod() !== 'POST') {
                    Response::json(Desktop::checkUpdate() + ['pending' => Desktop::pendingUpdate()], 200, ['Cache-Control' => 'no-store']);
                }
                if (!Desktop::trustedCall() && !Security::validateCsrfToken()) {
                    Response::error('Invalid CSRF token', 419);
                }
                $result = Desktop::downloadUpdate();
                Response::json($result, ($result['status'] ?? '') === 'error' ? 422 : 200, ['Cache-Control' => 'no-store']);
            }
            if ($path === '/_lila/desktop/manual') {
                $md = Desktop::manualMarkdown();
                $html = Desktop::renderMarkdown($md);
                if (Request::input('format') === 'html') {
                    Response::html($html, 200, ['Cache-Control' => 'no-store']);
                }
                if (Request::input('format') === 'page') {
                    Response::html(Desktop::page((string) (Desktop::config()['name'] ?? Config::$APP_NAME), $html), 200, ['Cache-Control' => 'no-store']);
                }
                Response::json(['markdown' => $md, 'html' => $html], 200, ['Cache-Control' => 'no-store']);
            }
            if ($path === '/_lila/desktop/about') {
                $cfg = Desktop::config();
                $md = Desktop::aboutMarkdown();
                $html = Desktop::renderMarkdown($md);
                if (Request::input('format') === 'page') {
                    $facts = [Config::$APP_LANG === 'en' ? 'Version' : (str_starts_with(Config::$APP_LANG, 'pt') ? 'Versão' : 'Versión') => $cfg['version'] ?? '0.1.0', 'PHP' => PHP_VERSION, 'LilaPHP' => LILAPHP_VERSION, (Config::$APP_LANG === 'en' ? 'Data' : (str_starts_with(Config::$APP_LANG, 'pt') ? 'Dados' : 'Datos')) => Config::storage()];
                    $list = '';
                    foreach ($facts as $label => $value) {
                        $list .= '<dt>' . e($label) . '</dt><dd>' . e((string) $value) . '</dd>';
                    }
                    Response::html(Desktop::page((string) ($cfg['name'] ?? Config::$APP_NAME), $html . "<dl>{$list}</dl>"), 200, ['Cache-Control' => 'no-store']);
                }
                Response::json([
                    'name' => $cfg['name'] ?? Config::$APP_NAME,
                    'version' => $cfg['version'] ?? '0.1.0',
                    'php' => PHP_VERSION,
                    'dataDir' => Config::storage(),
                    'markdown' => $md,
                    'html' => $html,
                ], 200, ['Cache-Control' => 'no-store']);
            }
            if ($path === '/_lila/desktop/backup') {
                if (Request::getMethod() !== 'POST') {
                    Response::header('Allow', 'POST');
                    Response::error('Method Not Allowed', 405);
                }
                if (!Desktop::trustedCall() && !Security::validateCsrfToken()) {
                    Response::error('Invalid CSRF token', 419);
                }
                $backupPath = Desktop::backupDatabase('manual');
                Response::json([
                    'status' => $backupPath !== null ? 'ok' : 'error',
                    'path' => $backupPath,
                ], $backupPath !== null ? 200 : 500, ['Cache-Control' => 'no-store']);
            }
        }
        View::error(404, 'Not Found');
    }

    /**
     * Latest modification time of watched files (hot reload).
     *
     * @return array{views: int, assets: int}
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#rutas-por-archivo
     */
    public static function devStamp(): array
    {
        $scan = static function (array $dirs): int {
            $latest = 0;
            foreach ($dirs as $dir) {
                if (!is_dir($dir)) {
                    continue;
                }
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile() && ($m = $f->getMTime()) > $latest) {
                        $latest = $m;
                    }
                }
            }
            return $latest;
        };

        $app = Config::$DIR_APP;
        $project = Config::$DIR_PROJECT;
        return [
            'views' => $scan([
                "{$app}/pages", "{$app}/ui", "{$app}/layouts", "{$app}/components",
                "{$app}/routes", "{$app}/models", "{$app}/services",
                "{$project}/desktop/pages", "{$project}/desktop/routes",
            ]),
            'assets' => $scan([Config::$DIR_PUBLIC . '/css', Config::$DIR_PUBLIC . '/js']),
        ];
    }
}

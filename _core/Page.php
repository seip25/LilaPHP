<?php

declare(strict_types=1);

namespace Core;

/**
 * File-based pages (`app/pages/**.php`): route + logic + HTML in one file.
 *
 *   app/pages/index.php            → /
 *   app/pages/about.php            → /about
 *   app/pages/clientes/index.php   → /clientes
 *   app/pages/clientes/[id].php    → /clientes/42        (param('id') === '42', also $id)
 *   app/pages/docs/[...slug].php   → /docs/a/b/c         (param('slug') === 'a/b/c')
 *   app/pages/_404.php, _error.php → error pages (files/folders starting with `_` are private)
 *
 * Inside a page:
 *
 *   <?php
 *   page(['title' => 'Clientes', 'layout' => 'admin', 'middleware' => [Auth::class]]);
 *
 *   action('crear', function () {
 *       $data = validate(['nombre' => 'required|min_length:2']);
 *       DB::insert('clientes', $data);
 *       return redirect('/clientes', 'Cliente creado');
 *   });
 *
 *   $clientes = DB::fetchAll('SELECT * FROM clientes');
 *   ?>
 *   <h1>Clientes</h1>
 *
 * GET/HEAD render the page. POST runs the matching `action()` (name from the
 * `X-Bluebird-Action` header or the `_action` form field; plain POST forms use `default`).
 *
 * @link https://seip25.github.io/LilaPHP/pages.html#anatomia
 */
class Page
{
    /** @var array<string, mixed> */
    private static array $meta = [];
    /** @var array<int, string> */
    private static array $actions = [];
    private static bool $actionHandled = false;
    private static ?string $cacheKey = null;
    private static int $cacheTtl = 0;
    private static string $cacheDriver = 'file';

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#anatomia
     */
    public static function reset(): void
    {
        self::$meta = [];
        self::$actions = [];
        self::$actionHandled = false;
        self::$cacheKey = null;
        self::$cacheTtl = 0;
        View::reset();
        Template::reset();
    }

    /**
     * Executes a page file and sends the response.
     *
     * @param string $file Absolute path of the page.
     * @param array<string, string> $params Route parameters.
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#anatomia
     */
    public static function run(string $file, array $params = []): never
    {
        self::reset();
        Request::setParams($params);

        $method = Request::getMethod();
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            Response::header('Allow', 'GET, HEAD, POST');
            View::error(405, "Method {$method} is not allowed on this page.");
        }

        if ($method === 'POST' && !Security::validateCsrfToken()) {
            if (Request::isBluebird() || Request::wantsJson()) {
                Response::error('Tu sesión expiró. Recargá la página e intentá de nuevo.', 419);
            }
            Response::back('/', 'Tu sesión expiró. Intentá de nuevo.', 'error');
        }

        $content = View::evaluate($file, $params + ['params' => $params]);

        if ($method === 'POST' && !self::$actionHandled) {
            if (self::$actions === []) {
                Response::header('Allow', 'GET, HEAD');
                View::error(405, 'This page does not accept POST requests.');
            }
            View::error(400, 'Unknown action `' . (Request::actionName() ?? 'default') . '`.');
        }

        View::sendPage($content, http_response_code() ?: 200);
    }

    /**
     * Sets page metadata and options. Can be called several times (values are merged).
     *
     * Keys: title, description, keywords, canonical (string|true), image, jsonLD, robots,
     * layout (string|false), cache (seconds), userKey, middleware (array), head (raw HTML)
     * plus any custom key you want to read in the layout through `$meta`.
     *
     * @param array<string, mixed> $meta
     *
     * @example
     * ```php
     * page(['title' => 'Clientes', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class]]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#page
     */
    public static function meta(array $meta): void
    {
        if (array_key_exists('desktop', $meta)) {
            $rule = $meta['desktop'];
            if (($rule === false && Config::isDesktop()) || ($rule === 'only' && !Config::isDesktop())) {
                View::error(404, 'Not Found');
            }
        }

        if (isset($meta['middleware'])) {
            foreach ((array) $meta['middleware'] as $mw) {
                if (Request::executeMiddleware($mw) === false) {
                    View::error(403, 'Forbidden');
                }
            }
            unset($meta['middleware']);
        }

        self::$meta = array_merge(self::$meta, $meta);

        if (isset($meta['cache'])) {
            self::enableCache($meta);
        }
    }

    /**
     * Metadata declared so far by the page.
     *
     * @return array<string, mixed>
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#page
     */
    public static function getMeta(): array
    {
        return self::$meta;
    }

    /**
     * Declares a server action. When the current POST targets it, the handler runs and the
     * request ends. Return values:
     *
     *   redirect('/x', 'Saved')  → navigate (SPA aware) with a toast
     *   ['message' => 'Saved']   → JSON for fetch requests; redirect back + toast for plain forms
     *   'html string'            → HTML fragment (swap with data-bb-partial)
     *   null                     → keeps executing the page and re-renders it
     *                              (as a fragment when the client asked for a partial)
     *
     * @param string $name Name sent by the form or button.
     * @param callable $handler Receives the input array.
     *
     * @example
     * ```php
     * action('save', function (array $input) {
     *     $data = validate(['name' => 'required']);
     *     DB::insert('clients', $data);
     *     return ['message' => 'Guardado'];
     * });
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#action
     */
    public static function action(string $name, callable $handler): void
    {
        self::$actions[] = $name;

        if (Request::getMethod() !== 'POST' || self::$actionHandled) {
            return;
        }
        if ((Request::actionName() ?? 'default') !== $name) {
            return;
        }

        self::$actionHandled = true;
        $result = $handler(Request::all());
        $isFetch = Request::isBluebird() || Request::wantsJson();

        if ($result === null || $result === true) {
            if (Request::isPartial()) {
                return; // continue rendering the page; sendPage() returns the fragment
            }
            if ($isFetch) {
                Response::json(['status' => 'success']);
            }
            Response::back();
        }

        if ($result === false) {
            fail('La acción no se pudo completar.', [], 400);
        }

        if (is_string($result)) {
            Response::html($result);
        }

        if (is_array($result) || is_object($result)) {
            $data = (array) $result;
            if ($isFetch) {
                Response::json($data + ['status' => 'success']);
            }
            $message = isset($data['message']) && is_string($data['message']) ? $data['message'] : null;
            if (!empty($data['redirect']) && is_string($data['redirect'])) {
                Response::redirect($data['redirect'], 302, $message);
            }
            Response::back('/', $message);
        }

        Response::json(['status' => 'success', 'data' => $result]);
    }

    /**
     * Names of the actions declared so far (useful in tests).
     *
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#action
     */
    public static function actions(): array
    {
        return self::$actions;
    }

    /** @param array<string, mixed> $meta */
    private static function enableCache(array $meta): void
    {
        $ttl = $meta['cache'] === true ? 3600 : (int) $meta['cache'];
        if ($ttl <= 0 || Config::isDev() || !in_array(Request::getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        $mode = Request::isPartial() ? 'partial' : (Request::isBluebird() ? 'shell:' . (Request::clientLayout() ?? '') : 'full');
        self::$cacheTtl = $ttl;
        self::$cacheDriver = (string) ($meta['driver'] ?? Config::$CACHE_DRIVER);
        // Signed-in visitors get their own copy unless the page says otherwise (`userKey` => '' shares it with everyone).
        $userKey = array_key_exists('userKey', $meta) ? (string) $meta['userKey'] : (Auth::check() ? 'u:' . Auth::id() : '');
        // The project folder is different in each release: a new one never serves pages of the old one.
        self::$cacheKey = 'page:' . md5(Config::$DIR_PROJECT . '|' . Request::uri() . '|' . $mode . '|' . $userKey);

        $cached = Cache::get(self::$cacheKey, null, self::$cacheDriver);
        if (is_array($cached) && isset($cached['html'])) {
            View::sendHtml((string) $cached['html'], (int) ($cached['status'] ?? 200), true);
        }

        View::setCacheMode(true);
    }

    /**
     * Saves rendered HTML when the page enabled caching.
     *
     * @param string $html HTML of the page.
     * @param int $status HTTP status (only 200 is cached).
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#cache-paginas
     */
    public static function storeInCache(string $html, int $status): void
    {
        if (self::$cacheKey !== null && $status === 200) {
            Cache::set(self::$cacheKey, ['html' => $html, 'status' => $status], self::$cacheTtl, self::$cacheDriver);
        }
    }
}

<?php

declare(strict_types=1);

/**
 * LilaPHP global helpers.
 *
 * Every helper is a thin wrapper over a Core class, so you can use either style.
 */

use Core\Config;
use Core\Page;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Session;
use Core\Validate;
use Core\View;

// ----------------------------------------------------------------------
// Pages
// ----------------------------------------------------------------------

if (!function_exists('page')) {
    /**
     * Sets page metadata/options (title, description, layout, cache, middleware...).
     *
     * @param array<string, mixed> $meta
     *
     * @example
     * ```php
     * page(['title' => 'Clientes', 'layout' => 'admin', 'middleware' => [Middleware\Auth::class]]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-page
     */
    function page(array $meta): void
    {
        Page::meta($meta);
    }
}

if (!function_exists('action')) {
    /**
     * Declares a server action for the current page (form `data-bb-action="name"`).
     *
     * @param string $name Name.
     * @param callable $handler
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
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-action
     */
    function action(string $name, callable $handler): void
    {
        Page::action($name, $handler);
    }
}

if (!function_exists('param')) {
    /**
     * Route parameter (`[id].php` → param('id')).
     *
     * @param string $name Name.
     * @param string|null $default Returned when it is missing.
     * @return string|null
     *
     * @example
     * ```php
     * $id = (int) param('id');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-param
     */
    function param(string $name, ?string $default = null): ?string
    {
        return Request::param($name, $default);
    }
}

if (!function_exists('component')) {
    /**
     * Renders `app/components/{name}.php` and returns the HTML.
     *
     * @param string $name Name.
     * @param array<string, mixed> $props
     * @param callable|string|null $slot
     * @return string
     *
     * @example
     * ```php
     * <?= component('feature', ['title' => 'Rápido', 'text' => '...']) ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-component
     */
    function component(string $name, array $props = [], string|callable|null $slot = null): string
    {
        return View::component($name, $props, $slot);
    }
}

if (!function_exists('view')) {
    /**
     * Renders a template inside its layout and ends the request (used from route files).
     *
     * @param string $view
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options Options.
     * @return never
     *
     * @example
     * ```php
     * view('informe', ['rows' => $rows], ['title' => 'Informe']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-view
     */
    function view(string $view, array $data = [], array $options = []): never
    {
        View::render($view, $data, $options);
    }
}

if (!function_exists('vite')) {
    /**
     * Renders Vite HMR or production manifest tags for an entry point.
     *
     * @param string $entry
     * @return string
     *
     * @example
     * ```php
     * <?= vite() ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-vite
     */
    function vite(string $entry = 'resources/react/main.tsx'): string
    {
        return \Core\Vite::tags($entry);
    }
}

if (!function_exists('react_island')) {
    /**
     * Renders a React island mount point (`<div data-lila-react="...">`).
     *
     * @param string $component
     * @param array<string, mixed> $props
     * @param array<string, mixed> $options Options.
     * @return string
     *
     * @example
     * ```php
     * <?= react_island('Chart', ['data' => $rows]) ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-vite
     */
    function react_island(string $component, array $props = [], array $options = []): string
    {
        return \Core\Vite::island($component, $props, $options);
    }
}

// ----------------------------------------------------------------------
// Responses
// ----------------------------------------------------------------------

if (!function_exists('json_response')) {
    /**
     * @param mixed $data
     * @param int $status HTTP status.
     * @param array<string, string> $headers
     * @return never
     *
     * @example
     * ```php
     * json_response(['id' => $id], 201);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-json-response
     */
    function json_response(mixed $data, int $status = 200, array $headers = []): never
    {
        Response::json($data, $status, $headers);
    }
}

if (!function_exists('redirect')) {
    /**
     * Redirects (SPA-aware). Optional flash message shown as a toast on the next page.
     *
     * @param string $url Path of the app.
     * @param string|null $flash Toast shown on the next page.
     * @param string $type success, info, warning or error.
     * @return never
     *
     * @example
     * ```php
     * redirect('/panel', 'Guardado');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-redirect
     */
    function redirect(string $url, ?string $flash = null, string $type = 'success'): never
    {
        Response::redirect($url, 302, $flash, $type);
    }
}

if (!function_exists('back')) {
    /**
     * Returns to the previous page.
     *
     * @param string|null $flash Toast shown on the next page.
     * @param string $type success, info, warning or error.
     * @return never
     *
     * @example
     * ```php
     * back('Guardado');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-back
     */
    function back(?string $flash = null, string $type = 'success'): never
    {
        Response::back('/', $flash, $type);
    }
}

if (!function_exists('flash')) {
    /**
     * Queues a toast for the next rendered page (success | error | warning | info).
     *
     * @param string $message Text.
     * @param string $type success, info, warning or error.
     * @param string|null $title
     *
     * @example
     * ```php
     * flash('Guardado');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-flash
     */
    function flash(string $message, string $type = 'success', ?string $title = null): void
    {
        Session::flash($type, $message, $title);
    }
}

if (!function_exists('abort')) {
    /**
     * Ends the request with an error page (HTML) or JSON error (API / fetch).
     *
     * @param int $code HTTP status.
     * @param string $message Text.
     * @return never
     *
     * @example
     * ```php
     * $note = Note::find($id) ?? abort(404, 'No existe esa nota');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-abort
     */
    function abort(int $code = 404, string $message = ''): never
    {
        View::error($code, $message);
    }
}

if (!function_exists('fail')) {
    /**
     * Fails a form/action.
     *
     * - fetch / Bluebird requests → JSON `{status: "error", message, errors}` (fields get highlighted)
     * - plain HTML forms          → redirect back with old input + errors (see old(), field_error())
     *
     * @param string $message Text.
     * @param array<string, mixed> $errors
     * @param int $status HTTP status.
     * @return never
     *
     * @example
     * ```php
     * fail('Email o contraseña incorrectos.', ['password' => ['No coincide.']]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-fail
     */
    function fail(string $message, array $errors = [], int $status = 422): never
    {
        if (Request::isBluebird() || Request::wantsJson() || \Core\Dispatcher::$context !== 'pages') {
            Response::error($message, $status, $errors !== [] ? $errors : null);
        }
        Session::flashInput($errors, Request::all());
        Session::flash('error', $message);
        Response::back();
    }
}

if (!function_exists('validate')) {
    /**
     * Validates input (current request by default) and returns only the validated fields.
     * On failure calls fail() automatically.
     *
     * @param array<string, string|array<int, string>> $rules
     * @param array<string, mixed>|null $data
     * @param string|null $message Text.
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * $data = validate(['email' => 'required|email', 'name' => 'required|min_length:2']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-validate
     */
    function validate(array $rules, ?array $data = null, ?string $message = null): array
    {
        $data ??= Request::all();
        $errors = Validate::check($data, $rules);
        if ($errors !== []) {
            fail($message ?? (Config::$APP_LANG === 'en' ? 'Please check the highlighted fields.' : 'Revisá los campos marcados.'), $errors);
        }
        return array_intersect_key(sanitize($data), $rules);
    }
}

// ----------------------------------------------------------------------
// Forms
// ----------------------------------------------------------------------

if (!function_exists('old')) {
    /**
     * Previous input value after a failed plain-form submission.
     *
     * @param string $key Name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * <input name="email" value="<?= e(old('email')) ?>">
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-old
     */
    function old(string $key, mixed $default = ''): mixed
    {
        return Session::previousInput()['old'][$key] ?? $default;
    }
}

if (!function_exists('errors')) {
    /**
     * Validation errors from the previous request: all, or the first message of a field.
     *
     * @param string|null $field Field name.
     * @return array<string, mixed>|string
     *
     * @example
     * ```php
     * $messages = errors('email');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-old
     */
    function errors(?string $field = null): array|string
    {
        $errors = Session::previousInput()['errors'];
        if ($field === null) {
            return $errors;
        }
        $value = $errors[$field] ?? '';
        return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
    }
}

if (!function_exists('field_error')) {
    /**
     * Error slot for a field. Filled server-side (plain forms) or by bluebird-client.js (fetch forms).
     *
     * @param string $field Field name.
     * @param string $class
     * @return string
     *
     * @example
     * ```php
     * <?= field_error('email') ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-old
     */
    function field_error(string $field, string $class = 'mt-1.5 text-xs font-medium text-rose-600 dark:text-rose-400'): string
    {
        $msg = errors($field);
        return '<p data-bb-error-for="' . e($field) . '" class="' . e($class) . ($msg === '' ? ' hidden' : '') . '">' . e($msg) . '</p>';
    }
}

if (!function_exists('csrf_token')) {
    /**
     * CSRF token of the session.
     *
     * @return string
     *
     * @example
     * ```php
     * <meta name="csrf" content="<?= csrf_token() ?>">
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-csrf-field
     */
    function csrf_token(): string
    {
        return Security::getCsrfToken();
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Hidden field with the CSRF token (UI::form and <x-form> already add it).
     *
     * @return string
     *
     * @example
     * ```php
     * <form method="post"><?= csrf_field() ?>...</form>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-csrf-field
     */
    function csrf_field(): string
    {
        return View::csrfField();
    }
}

if (!function_exists('verify_csrf')) {
    /**
     * True when the request carries a valid CSRF token.
     *
     * @param string|null $token Default: the one of the request.
     * @return bool
     *
     * @example
     * ```php
     * if (!verify_csrf()) { abort(419); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-csrf-field
     */
    function verify_csrf(?string $token = null): bool
    {
        return Security::validateCsrfToken($token);
    }
}

// ----------------------------------------------------------------------
// Input
// ----------------------------------------------------------------------

if (!function_exists('sanitize')) {
    /**
     * Trims strings and removes null bytes recursively.
     *
     * @param mixed $input
     * @return mixed
     *
     * @example
     * ```php
     * $clean = sanitize($_GET);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-sanitize
     */
    function sanitize(mixed $input): mixed
    {
        if (is_string($input)) {
            return trim(str_replace(chr(0), '', $input));
        }
        if (is_array($input)) {
            $out = [];
            foreach ($input as $key => $value) {
                $out[is_string($key) ? trim(str_replace(chr(0), '', $key)) : $key] = sanitize($value);
            }
            return $out;
        }
        return $input;
    }
}

if (!function_exists('input')) {
    /**
     * Sanitized input value (JSON body, POST or query). Without key: all input.
     *
     * @param string|null $key Name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * $q = input('q', '');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-input
     */
    function input(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return sanitize(Request::all());
        }
        return sanitize(Request::input($key, $default));
    }
}

// ----------------------------------------------------------------------
// Utilities
// ----------------------------------------------------------------------

if (!function_exists('icon')) {
    /**
     * Icon: an SVG included in the framework, or the Material Icons font with `UI_ICONS=material`. Prints `$fallback`
     * (trusted HTML, e.g. a character) with `UI_ICONS=none` or when the name does not exist.
     *
     * @param string $name Name.
     * @param string $fallback
     * @param string $class
     * @return string
     *
     * @example
     * ```php
     * <?= icon('home', '⌂') ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-icon
     */
    function icon(string $name, string $fallback = '', string $class = ''): string
    {
        return \Core\UI::icon($name, ['fallback' => $fallback, 'class' => $class]);
    }
}

if (!function_exists('e')) {
    /**
     * HTML-escapes a value.
     *
     * @param mixed $value Any value.
     * @return string
     *
     * @example
     * ```php
     * <p><?= e($note['title']) ?></p>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-e
     */
    function e(mixed $value): string
    {
        return View::escape($value);
    }
}

if (!function_exists('asset')) {
    /**
     * URL of a file of public/ with its version, so browsers never keep an old copy.
     *
     * @param string $path Relative path.
     * @return string
     *
     * @example
     * ```php
     * <img src="<?= asset('/images/logo.png') ?>" alt="">
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-asset
     */
    function asset(string $path): string
    {
        return View::asset($path);
    }
}

if (!function_exists('url')) {
    /**
     * Absolute URL for a path (uses APP_URL).
     *
     * @param string $path Relative path.
     * @param array<string, mixed> $query
     * @return string
     *
     * @example
     * ```php
     * $link = url('/confirmar', ['t' => $token]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-url
     */
    function url(string $path = '/', array $query = []): string
    {
        return Config::$APP_URL . '/' . ltrim($path, '/') . ($query !== [] ? '?' . http_build_query($query) : '');
    }
}

if (!function_exists('is_active')) {
    /**
     * True when the current path matches (prefix match unless $exact).
     *
     * @param string $path Relative path.
     * @param bool $exact Only the exact path, not its children.
     * @return bool
     *
     * @example
     * ```php
     * <a href="/panel" class="<?= is_active('/panel') ? 'is-active' : '' ?>">Panel</a>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-is-active
     */
    function is_active(string $path, bool $exact = false): bool
    {
        $current = Request::path();
        $path = '/' . trim($path, '/');
        if ($exact || $path === '/') {
            return $current === $path;
        }
        return $current === $path || str_starts_with($current, $path . '/');
    }
}

if (!function_exists('session')) {
    /**
     * Reads a session value, or writes several: session(['key' => 'value']).
     *
     * @param string|array<string, mixed>|null $key Name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * session(['carrito' => $items]); $items = session('carrito', []);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-session
     */
    function session(string|array|null $key = null, mixed $default = null): mixed
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                Session::set((string) $k, $v);
            }
            return null;
        }
        return $key === null ? null : Session::get($key, $default);
    }
}

if (!function_exists('env')) {
    /**
     * Variable of .env.
     *
     * @param string $key Name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * $key = env('STRIPE_KEY');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-env
     */
    function env(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }
}

if (!function_exists('config')) {
    /**
     * Variable of .env (same as env()).
     *
     * @param string $key Name.
     * @param mixed $default Returned when it is missing.
     * @return mixed
     *
     * @example
     * ```php
     * $name = config('APP_NAME', 'LilaPHP');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-env
     */
    function config(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }
}

if (!function_exists('storage_path')) {
    /**
     * Absolute path inside storage/ (or DATA_DIR).
     *
     * @param string $path Relative path.
     * @return string
     *
     * @example
     * ```php
     * $file = storage_path('facturas/001.pdf');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-storage-path
     */
    function storage_path(string $path = ''): string
    {
        return Config::storage($path);
    }
}

if (!function_exists('dd')) {
    /**
     * Dumps values and ends the request (debug only).
     *
     * @param mixed ...$values
     * @return never
     *
     * @example
     * ```php
     * dd($user, $_POST);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-dd
     */
    function dd(mixed ...$values): never
    {
        $out = '';
        foreach ($values as $v) {
            $out .= '<pre style="background:#111827;color:#e5e7eb;padding:12px;border-radius:8px;overflow:auto">' . e(print_r($v, true)) . '</pre>';
        }
        if (PHP_SAPI === 'cli') {
            var_dump(...$values);
            exit(1);
        }
        Response::html($out, 500);
    }
}

if (!function_exists('ai')) {
    /**
     * One-shot LLM prompt: `ai('Resumí este texto: ...')`.
     *
     * @param string $prompt Prompt text.
     * @param array<string, mixed> $options Options.
     * @param string|null $apiKey Overrides the key of .env.
     * @return string
     *
     * @example
     * ```php
     * $resumen = ai("Resumí en 3 líneas: {$texto}");
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-ai
     */
    function ai(string $prompt, array $options = [], ?string $apiKey = null): string
    {
        return \Core\AI::text($prompt, $options, $apiKey);
    }
}

if (!function_exists('desktop_include')) {
    /**
     * Includes a file from `app/` inside `desktop/pages` or `desktop/routes` without duplication.
     *
     * @param string $appRelativePath
     * @param array<string, mixed> $vars Variables for the file.
     * @return mixed
     *
     * @example
     * ```php
     * desktop_include('app/pages/clientes/index.php');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-desktop-include
     */
    function desktop_include(string $appRelativePath, array $vars = []): mixed
    {
        $clean = ltrim(str_replace('\\', '/', $appRelativePath), '/');
        if (str_starts_with($clean, 'app/')) {
            $clean = substr($clean, 4);
        }
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new \InvalidArgumentException("Invalid desktop include path `{$appRelativePath}`.");
        }
        $file = Config::$DIR_APP . '/' . $clean;
        if (!is_file($file)) {
            throw new \RuntimeException("Desktop include target not found: app/{$clean}");
        }
        return (static function (string $__file, array $__vars): mixed {
            extract($__vars, EXTR_SKIP);
            return require $__file;
        })($file, $vars);
    }
}

if (!function_exists('route_enabled')) {
    /**
     * False when the current build hides `$path`: in APP_MODE=desktop, paths excluded by
     * `desktop/routes.php` (and not overridden in desktop/pages or desktop/routes) answer 404.
     * Use it to hide menu links: `<?php if (route_enabled('/admin')): ?>`.
     *
     * @param string $path Relative path.
     * @return bool
     *
     * @example
     * ```php
     * <?php if (route_enabled('/admin')): ?> <a href="/admin">Admin</a> <?php endif ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#helper-route-enabled
     */
    function route_enabled(string $path): bool
    {
        if (!Config::isDesktop()) {
            return true;
        }
        $clean = trim($path, '/');
        $dir = Config::$DIR_PROJECT . '/desktop';
        foreach (['pages', 'routes'] as $sub) {
            if (is_file("{$dir}/{$sub}/{$clean}.php") || is_file("{$dir}/{$sub}/{$clean}/index.php")) {
                return true;
            }
        }
        return \Core\Desktop::allowsRoute($clean);
    }
}

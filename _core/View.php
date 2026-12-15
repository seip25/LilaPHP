<?php

declare(strict_types=1);

namespace Core;

/**
 * Native PHP view engine.
 *
 * Directory conventions:
 *   app/pages/       routable pages (see Core\Page)
 *   app/ui/layouts/  layouts (`app.php` is the default; falls back to app/layouts/)
 *   app/ui/components/ reusable components (falls back to app/components/)
 *
 * Rendering modes (driven by bluebird-client.js headers):
 *   - full document  → normal browser request
 *   - shell          → SPA navigation inside the same layout: only <head> tags + outlet
 *   - partial        → `X-Bluebird-Partial: 1`: only the page fragment
 *
 * A layout must print `$head` inside <head>, `$bodyAttrs` on <body> and `$outlet` where the page goes.
 */
class View
{
    public const CSRF_PLACEHOLDER = '%%LILA_CSRF_TOKEN%%';
    public const FLASH_PLACEHOLDER = '<!--lila:flash-->';

    /** When true, CSRF tokens are rendered as placeholders (page output will be cached). */
    private static bool $cacheMode = false;
    /** @var array<string, string> */
    private static array $assetVersions = [];

    public static function reset(): void
    {
        self::$cacheMode = false;
    }

    public static function setCacheMode(bool $on): void
    {
        self::$cacheMode = $on;
    }

    // ------------------------------------------------------------------
    // Public rendering API
    // ------------------------------------------------------------------

    /**
     * Renders a template (from app/pages or app/components) inside its layout and sends it.
     *
     * Options: title, description, keywords, canonical, image, jsonLD, robots, layout (string|false),
     * cache (seconds), userKey, status. Any key is also available in the layout as `$meta[key]`.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public static function render(string $viewName, array $data = [], array $options = []): never
    {
        $file = self::resolveTemplate($viewName);
        Page::reset();
        Page::meta($options + array_intersect_key($data, array_flip(['title', 'description', 'keywords', 'canonical', 'image', 'jsonLD'])));
        $content = self::evaluate($file, $data);
        self::sendPage($content, (int) ($options['status'] ?? http_response_code() ?: 200));
    }

    /**
     * Renders a component from app/components and returns its HTML.
     *
     * Inside the component, props are local variables and `$slot` holds inner content.
     *
     * @param array<string, mixed> $props
     */
    public static function component(string $name, array $props = [], string|callable|null $slot = null): string
    {
        $name = self::safeName($name);
        $candidates = [
            Config::$DIR_APP . "/ui/components/{$name}.php",
            Config::$DIR_APP . "/ui/components/{$name}/index.php",
            Config::$DIR_APP . "/components/{$name}.php",
            Config::$DIR_APP . "/components/{$name}/index.php",
            Config::$DIR_APP . "/views/partials/{$name}.php",
        ];
        foreach ($candidates as $file) {
            if (is_file($file)) {
                if ($slot !== null && !is_string($slot)) {
                    $slot = UI::capture($slot); // closure may echo or return HTML
                }
                $props['slot'] = $slot ?? ($props['slot'] ?? '');
                return self::evaluate($file, $props);
            }
        }
        throw new \RuntimeException("Component `{$name}` not found in app/components/.");
    }

    /** Alias of component() (backward compatibility). */
    public static function partial(string $name, array $data = []): string
    {
        return self::component($name, $data);
    }

    /**
     * Returns HTML from a string or closure (kept for heredoc-style templates).
     */
    public static function html(string|callable $htmlOrCallable, array $options = []): string
    {
        return is_callable($htmlOrCallable) ? (string) $htmlOrCallable() : $htmlOrCallable;
    }

    /**
     * Wraps the page content with the right document shape and sends it.
     */
    public static function sendPage(string $content, int $status = 200): never
    {
        $meta = Page::getMeta();
        $layout = self::resolveLayoutName($meta);
        $flash = self::FLASH_PLACEHOLDER;

        if (Request::isPartial()) {
            $html = $flash . $content;
        } elseif ($layout === null) {
            $html = str_contains($content, '</body>')
                ? str_replace('</body>', $flash . '</body>', $content)
                : $flash . $content;
            if (str_contains($html, '</head>')) {
                $html = str_replace('</head>', self::head($meta, true) . '</head>', $html);
            }
        } else {
            $head = self::head($meta);
            $bodyAttrs = 'data-layout="' . self::escape($layout) . '" data-ui-theme="' . self::escape(self::themeName()) . '" data-accent="' . self::escape(self::accent()) . '"';
            $outlet = '<div data-bb-outlet>' . $flash . $content . '</div>';

            if (Request::isBluebird() && Request::clientLayout() === $layout) {
                // SPA navigation inside the same layout: the client only swaps the outlet.
                $html = "<!DOCTYPE html>\n<html><head>{$head}</head><body {$bodyAttrs}>{$outlet}</body></html>";
            } else {
                $html = self::evaluate(self::layoutFile($layout), [
                    'head' => $head,
                    'bodyAttrs' => $bodyAttrs,
                    'outlet' => $outlet,
                    'content' => $content,
                    'layout' => $layout,
                    'meta' => $meta,
                    'title' => (string) ($meta['title'] ?? Config::$APP_NAME),
                ]);
            }
        }

        Page::storeInCache($html, $status);

        self::sendHtml($html, $status);
    }

    /**
     * Sends rendered (possibly cached) HTML after injecting per-request values.
     */
    public static function sendHtml(string $html, int $status = 200, bool $cacheHit = false): never
    {
        $headers = [
            'Vary' => 'X-Bluebird-Layout, X-Bluebird-Partial',
            'Cache-Control' => 'no-cache, private',
        ];
        if ($cacheHit) {
            $headers['X-Lila-Cache'] = 'HIT';
        }
        Response::html(self::finalize($html), $status, $headers);
    }

    /**
     * Replaces per-request placeholders (CSRF token, flash toasts).
     */
    public static function finalize(string $html): string
    {
        if (str_contains($html, self::CSRF_PLACEHOLDER)) {
            $html = str_replace(self::CSRF_PLACEHOLDER, self::escape(Security::getCsrfToken()), $html);
        }

        // One-shot marker after login/logout: the client clears prefetched pages in every tab.
        if (str_contains($html, '</head>') && !Request::isPrefetch() && Session::hasCookie() && Session::pull('_session_changed')) {
            $html = (string) preg_replace('#</head>#', '<meta name="bb-session-changed" content="1"></head>', $html, 1);
        }

        if (str_contains($html, self::FLASH_PLACEHOLDER)) {
            $flash = Request::isPrefetch() ? [] : Session::takeFlash();
            $tag = $flash === []
                ? ''
                : '<template data-bb-flash>' . self::escape((string) json_encode($flash, JSON_UNESCAPED_UNICODE)) . '</template>';
            $pos = strpos($html, self::FLASH_PLACEHOLDER);
            $html = substr_replace($html, $tag, (int) $pos, strlen(self::FLASH_PLACEHOLDER));
            $html = str_replace(self::FLASH_PLACEHOLDER, '', $html);
        }

        return $html;
    }

    /**
     * Builds SEO <head> tags from page metadata.
     *
     * @param array<string, mixed> $meta
     */
    public static function head(array $meta, bool $minimal = false): string
    {
        $tags = [];
        $title = (string) ($meta['title'] ?? Config::$APP_NAME);

        if (!$minimal) {
            $tags[] = '<title>' . self::escape($title) . '</title>';
        }

        foreach (['description', 'keywords', 'robots', 'author'] as $name) {
            if (!empty($meta[$name])) {
                $tags[] = '<meta name="' . $name . '" content="' . self::escape($meta[$name]) . '">';
            }
        }

        $canonical = $meta['canonical'] ?? null;
        if ($canonical === true) {
            $canonical = Config::$APP_URL . Request::path();
        }
        if (is_string($canonical) && $canonical !== '') {
            $tags[] = '<link rel="canonical" href="' . self::escape($canonical) . '">';
        }

        if (!empty($meta['description']) || !empty($meta['image'])) {
            $tags[] = '<meta property="og:title" content="' . self::escape($meta['og_title'] ?? $title) . '">';
            $tags[] = '<meta property="og:type" content="' . self::escape($meta['og_type'] ?? 'website') . '">';
            if (!empty($meta['description'])) {
                $tags[] = '<meta property="og:description" content="' . self::escape($meta['description']) . '">';
            }
            if (!empty($meta['image'])) {
                $image = (string) $meta['image'];
                if (str_starts_with($image, '/')) {
                    $image = Config::$APP_URL . $image;
                }
                $tags[] = '<meta property="og:image" content="' . self::escape($image) . '">';
                $tags[] = '<meta name="twitter:card" content="summary_large_image">';
            }
            if (is_string($canonical) && $canonical !== '') {
                $tags[] = '<meta property="og:url" content="' . self::escape($canonical) . '">';
            }
        }

        if (!empty($meta['jsonLD'])) {
            $json = is_array($meta['jsonLD'])
                ? (string) json_encode($meta['jsonLD'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)
                : str_replace('</', '<\/', (string) $meta['jsonLD']);
            $tags[] = '<script type="application/ld+json">' . $json . '</script>';
        }

        $tags[] = '<meta name="csrf-token" content="' . self::csrfValue() . '">';

        if (Config::isDev()) {
            $tags[] = '<meta name="lila-dev" content="1">';
        }

        if (!empty($meta['head']) && is_string($meta['head'])) {
            $tags[] = $meta['head'];
        }

        return implode("\n    ", $tags);
    }

    /**
     * CSRF token for HTML output (placeholder when the page is going to be cached).
     */
    public static function csrfValue(): string
    {
        return self::$cacheMode ? self::CSRF_PLACEHOLDER : self::escape(Security::getCsrfToken());
    }

    /**
     * Hidden CSRF input for forms.
     */
    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::csrfValue() . '">';
    }

    /**
     * Cache-busted public asset URL (`/css/app.css?v=1a2b3c`). Version = file mtime + size,
     * memoized per process, so no file hashing happens on each request.
     */
    public static function asset(string $path): string
    {
        $clean = '/' . ltrim($path, '/');
        if (isset(self::$assetVersions[$clean]) && !Config::isDev()) {
            return self::$assetVersions[$clean];
        }
        $file = Config::$DIR_PUBLIC . $clean;
        $url = $clean;
        if (is_file($file)) {
            $url .= (str_contains($clean, '?') ? '&' : '?') . 'v=' . base_convert((string) (filemtime($file) . filesize($file)), 10, 36);
        }
        return self::$assetVersions[$clean] = $url;
    }

    /** Active UI theme (`UI_THEME`): material (default) or shadcn. */
    public static function themeName(): string
    {
        return in_array(Config::$UI_THEME, Config::UI_THEMES, true) ? Config::$UI_THEME : 'material';
    }

    /** Palette of the active theme (`UI_ACCENT`), applied as `data-accent` on <body>; every palette ships in the CSS. */
    public static function accent(): string
    {
        $accents = Config::UI_THEME_ACCENTS[self::themeName()];
        return in_array(Config::$UI_ACCENT, $accents, true) ? Config::$UI_ACCENT : $accents[0];
    }

    /** True when `UI_ICONS=material`: icon() / <x-icon> print Material Icons ligatures. */
    public static function iconsEnabled(): bool
    {
        return Config::$UI_ICONS === 'material';
    }

    /**
     * Web fonts of the theme:
     * - Roboto for material (Google Fonts, with system fallback). Skipped in desktop mode (offline) and with `UI_FONT_CDN=false`.
     * - Material Icons when `UI_ICONS=material`: served locally from `public/fonts/material-icons.woff2` if that file
     *   exists (works offline, e.g. desktop builds), otherwise from Google Fonts unless `UI_FONT_CDN=false`.
     */
    public static function themeFonts(): string
    {
        $cdn = filter_var(env('UI_FONT_CDN', true), FILTER_VALIDATE_BOOL);
        $out = '';
        if (self::themeName() === 'material' && !Config::isDesktop() && $cdn) {
            $out .= '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap">';
        }
        if (self::iconsEnabled()) {
            if (is_file(Config::$DIR_PUBLIC . '/fonts/material-icons.woff2')) {
                $out .= '<style>@font-face{font-family:"Material Icons";font-style:normal;font-weight:400;font-display:block;'
                    . 'src:url("' . self::escape(self::asset('/fonts/material-icons.woff2')) . '") format("woff2")}</style>';
            } elseif ($cdn) {
                $out .= '<link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">';
            }
        }
        if ($out !== '' && str_contains($out, 'fonts.googleapis.com')) {
            $out = '<link rel="preconnect" href="https://fonts.googleapis.com">'
                . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . $out;
        }
        return $out;
    }

    public static function themeCssPath(?string $theme = null): ?string
    {
        $name = $theme ?? self::themeName();
        $path = Config::$DIR_CORE . '/assets/themes/' . $name . '.css';
        return is_file($path) ? $path : null;
    }

    /**
     * Tailwind tags for layouts.
     *
     * Production with a compiled `public/css/app.css` (php cli.php css:build) → <link>.
     * Otherwise → browser build `public/js/tailwind.js` + active core theme CSS + app.css inlined as text/tailwindcss.
     */
    public static function tailwind(): string
    {
        $fonts = self::themeFonts();
        $compiled = Config::$DIR_PUBLIC . '/css/app.css';
        if (!Config::isDev() && is_file($compiled)) {
            return $fonts . '<link rel="stylesheet" href="' . self::escape(self::asset('/css/app.css')) . '">';
        }

        $theme = self::themeName();
        /** @var array<string, string> $inlineCache */
        static $inlineCache = [];
        if (!isset($inlineCache[$theme]) || Config::isDev()) {
            $themeFile = self::themeCssPath($theme);
            $themeCss = $themeFile !== null ? trim((string) file_get_contents($themeFile)) : '';

            $uiCss = Config::$DIR_APP . '/ui/assets/app.css';
            $source = is_file($uiCss) ? $uiCss : (Config::$DIR_APP . '/assets/app.css');
            $css = is_file($source) ? (string) file_get_contents($source) : '';
            // The browser build already includes Tailwind and scans the DOM: drop build-only directives.
            $css = (string) preg_replace(['#/\*.*?\*/#s', '/^\s*@(import\s+["\']tailwindcss["\']|source\s).*$/m'], '', $css);
            $inlineCache[$theme] = trim($themeCss . "\n\n" . trim($css));
        }

        $inline = $inlineCache[$theme];
        return $fonts . '<script src="' . self::escape(self::asset('/js/tailwind.js')) . '" data-persist="true"></script>'
            . ($inline !== '' ? "\n    <style type=\"text/tailwindcss\">{$inline}</style>" : '');
    }

    public static function escape(mixed $value): string
    {
        if ($value === null || is_array($value) || is_object($value) && !method_exists($value, '__toString')) {
            return '';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Sends an error response: JSON for API routes / fetch clients, otherwise the
     * `app/pages/_{status}.php` (or `_error.php`) page inside its layout.
     */
    public static function error(int $status, string $message = '', ?array $errors = null): never
    {
        $message = $message !== '' ? $message : self::statusText($status);

        if (
            Dispatcher::$context === 'routes' || Request::wantsJson()
            || (Dispatcher::$context === null && str_starts_with(Request::path(), '/api'))
        ) {
            Response::error($message, $status, $errors);
        }

        $dir = Config::$DIR_APP . '/pages';
        foreach (["{$dir}/_{$status}.php", "{$dir}/_error.php"] as $file) {
            if (is_file($file)) {
                Page::reset();
                Page::meta(['title' => $status . ' · ' . self::statusText($status), 'robots' => 'noindex']);
                http_response_code($status);
                $content = self::evaluate($file, ['status' => $status, 'message' => $message, 'errors' => $errors ?? []]);
                self::sendPage($content, $status);
            }
        }

        $title = self::escape($status . ' ' . self::statusText($status));
        $msg = self::escape($message);
        Response::html(
            "<!DOCTYPE html><html lang=\"es\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>{$title}</title>"
                . '<style>body{font-family:system-ui,sans-serif;background:#09090b;color:#fafafa;display:grid;place-items:center;min-height:100vh;margin:0}main{text-align:center;padding:2rem}h1{font-size:3rem;margin:0 0 .5rem;color:#fafafa;letter-spacing:-0.025em}p{color:#a1a1aa}a{color:#fafafa;text-underline-offset:4px}</style>'
                . "</head><body><main><h1>{$title}</h1><p>{$msg}</p><p><a href=\"/\">Volver al inicio</a></p></main></body></html>",
            $status
        );
    }

    public static function statusText(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            419 => 'Session Expired',
            422 => 'Unprocessable Content',
            429 => 'Too Many Requests',
            503 => 'Service Unavailable',
            default => $status >= 500 ? 'Server Error' : 'Error',
        };
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Evaluates a PHP template in an isolated scope and returns its output.
     *
     * @param array<string, mixed> $__vars
     */
    public static function evaluate(string $__file, array $__vars = []): string
    {
        extract($__vars, EXTR_SKIP);
        $__level = ob_get_level();
        ob_start();
        try {
            $__compiled = Template::compileFile($__file);
            require $__compiled;
        } catch (\Throwable $e) {
            while (ob_get_level() > $__level) {
                ob_end_clean();
            }
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /**
     * Resolves a template name to a file in app/pages, app/components or legacy app/views.
     */
    public static function resolveTemplate(string $name): string
    {
        $name = self::safeName($name);
        $candidates = [
            Config::$DIR_APP . "/pages/{$name}.php",
            Config::$DIR_APP . "/pages/{$name}/index.php",
            Config::$DIR_APP . "/ui/components/{$name}.php",
            Config::$DIR_APP . "/components/{$name}.php",
            Config::$DIR_APP . "/views/{$name}.php",
            Config::$DIR_APP . "/views/{$name}/index.php",
        ];
        foreach ($candidates as $file) {
            if (is_file($file)) {
                return $file;
            }
        }
        throw new \RuntimeException("View `{$name}` not found.");
    }

    /**
     * @param array<string, mixed> $meta
     */
    public static function resolveLayoutName(array $meta): ?string
    {
        $layout = $meta['layout'] ?? 'app';
        if ($layout === false || $layout === null || $layout === '') {
            return null;
        }
        $layout = self::safeName((string) $layout);
        return is_file(self::layoutFile($layout)) ? $layout : null;
    }

    public static function layoutFile(string $layout): string
    {
        $uiFile = Config::$DIR_APP . '/ui/layouts/' . $layout . '.php';
        if (is_file($uiFile)) {
            return $uiFile;
        }
        return Config::$DIR_APP . '/layouts/' . $layout . '.php';
    }

    private static function safeName(string $name): string
    {
        $name = trim(str_replace('\\', '/', $name), '/');
        if ($name === '' || str_contains($name, '..') || str_contains($name, "\0")) {
            throw new \InvalidArgumentException("Invalid view name `{$name}`.");
        }
        return $name;
    }
}

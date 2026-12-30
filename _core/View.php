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
 *
 * @link https://seip25.github.io/LilaPHP/pages.html#layouts
 */
class View
{
    public const FLASH_PLACEHOLDER = '<!--lila:flash-->';

    /** When true, CSRF tokens are rendered as placeholders (page output will be cached). */
    private static bool $cacheMode = false;
    /** @var array<string, string> */
    private static array $assetVersions = [];

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
    public static function reset(): void
    {
        self::$cacheMode = false;
    }

    /**
     * While on, the HTML carries placeholders instead of the CSRF token and toasts.
     *
     * @param bool $on true while a cached page is being rendered.
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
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
     * @param string $viewName Template in app/views/.
     * @param array<string, mixed> $data Variables of the template.
     * @param array<string, mixed> $options Metadata, see page().
     * @return never
     *
     * @example
     * ```php
     * View::render('informe', ['rows' => $rows], ['title' => 'Informe', 'layout' => 'admin']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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
     * @param string $name Name without .php.
     * @param array<string, mixed> $props Variables of the component.
     * @param callable|string|null $slot HTML, or a function that prints it.
     * @return string
     *
     * @example
     * ```php
     * echo View::component('feature', ['title' => 'Rápido', 'text' => '...']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#componentes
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

    /**
     * Alias of component() (backward compatibility).
     *
     * @param string $name Name without .php.
     * @param array $data Variables of the template.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
    public static function partial(string $name, array $data = []): string
    {
        return self::component($name, $data);
    }

    /**
     * Returns HTML from a string or closure (kept for heredoc-style templates).
     *
     * @param callable|string $htmlOrCallable HTML, or a function that prints it.
     * @param array $options Metadata, see page().
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
    public static function html(string|callable $htmlOrCallable, array $options = []): string
    {
        return is_callable($htmlOrCallable) ? (string) $htmlOrCallable() : $htmlOrCallable;
    }

    /**
     * Wraps the page content with the right document shape and sends it.
     *
     * @param string $content HTML of the page, without layout.
     * @param int $status HTTP status.
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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
            $bodyAttrs = 'data-layout="' . self::escape($layout) . '" data-ui-theme="' . self::escape(self::themeName()) . '" data-ui-framework="' . self::framework() . '" data-accent="' . self::escape(self::accent()) . '"';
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
     *
     * @param string $html HTML.
     * @param int $status HTTP status.
     * @param bool $cacheHit true when it came from the page cache.
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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
     *
     * @param string $html HTML.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
    public static function finalize(string $html): string
    {
        $placeholder = self::csrfPlaceholder();
        if (str_contains($html, $placeholder)) {
            $html = str_replace($placeholder, self::escape(Security::getCsrfToken()), $html);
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
     * @param array<string, mixed> $meta Metadata, see page().
     * @param bool $minimal Only the tags that change on SPA navigation.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#page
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
     * Marker stored in cached pages instead of the CSRF token. It derives from APP_KEY so nobody can guess it:
     * with a public constant, a comment containing it would be replaced by the token of whoever reads the page.
     *
     * @return string
     */
    private static function csrfPlaceholder(): string
    {
        return '%%LILA_CSRF_' . substr(hash_hmac('sha256', 'csrf-placeholder|' . Config::projectKey(), Config::$APP_KEY), 0, 32) . '%%';
    }

    /**
     * CSRF token for HTML output (placeholder when the page is going to be cached).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/security.html#csrf
     */
    public static function csrfValue(): string
    {
        return self::$cacheMode ? self::csrfPlaceholder() : self::escape(Security::getCsrfToken());
    }

    /**
     * Hidden CSRF input for forms.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/security.html#csrf
     */
    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::csrfValue() . '">';
    }

    /**
     * Cache-busted public asset URL (`/css/app.css?v=1a2b3c`). Version = file mtime + size,
     * memoized per process, so no file hashing happens on each request.
     *
     * @param string $path Path inside public/.
     * @return string
     *
     * @example
     * ```php
     * View::asset('/css/app.css');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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

    /**
     * Cookie written by <x-theme-switch>: `theme|accent|framework|<theme of .env when it was picked>`. Only read in
     * development, and ignored as soon as the theme of .env changes.
     */
    public const THEME_COOKIE = 'lila_theme';

    /**
     * Theme of this request: the one from .env or, in development, the one picked with <x-theme-switch>.
     *
     * @return array{0: string, 1: string, 2: string} [framework, theme, accent]
     */
    private static function activeTheme(): array
    {
        $configured = Config::resolveTheme(Config::$UI_THEME, Config::$UI_ACCENT, Config::$UI_FRAMEWORK);
        $picked = Config::isDev() ? ($_COOKIE[self::THEME_COOKIE] ?? null) : null;
        if (is_string($picked) && $picked !== '') {
            [$theme, $accent, $framework, $base] = array_pad(explode('|', $picked, 4), 4, '');
            if ($base === implode('-', $configured)) {
                return Config::resolveTheme($theme, $accent, $framework);
            }
        }
        return $configured;
    }

    /**
     * CSS framework in use (`UI_FRAMEWORK`): tailwind (default) or bootstrap.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function framework(): string
    {
        return self::activeTheme()[0];
    }

    /**
     * Active UI theme (`UI_THEME`): lila (default), shadcn, material or bootstrap.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function themeName(): string
    {
        return self::activeTheme()[1];
    }

    /**
     * Palette of the active theme (`UI_ACCENT`), applied as `data-accent` on <body>; every palette ships in the CSS.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function accent(): string
    {
        return self::activeTheme()[2];
    }

    /**
     * True unless `UI_ICONS=none`.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/components.html#iconos
     */
    public static function iconsEnabled(): bool
    {
        return Config::$UI_ICONS !== 'none';
    }

    /**
     * True when icon() uses the Material Icons font: `UI_ICONS=material` and the font is within reach. Without a local
     * copy, the desktop app (which may be offline) and `UI_FONT_CDN=false` use the SVG drawings.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/components.html#iconos
     */
    public static function iconFont(): bool
    {
        return Config::$UI_ICONS === 'material'
            && (is_file(Config::$DIR_PUBLIC . '/fonts/material-icons.woff2')
                || (!Config::isDesktop() && filter_var(env('UI_FONT_CDN', true), FILTER_VALIDATE_BOOL)));
    }

    /**
     * Web fonts of the theme:
     * - Inter for lila and shadcn, Roboto for material (Google Fonts, with system fallback). Skipped in desktop mode
     *   (offline) and with `UI_FONT_CDN=false`. `public/fonts/inter.woff2` or `roboto.woff2` (variable) win if they exist.
     * - Material Icons when `UI_ICONS=material`: served locally from `public/fonts/material-icons.woff2` if that file
     *   exists (works offline, e.g. desktop builds), otherwise from Google Fonts unless `UI_FONT_CDN=false`.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function themeFonts(): string
    {
        $cdn = filter_var(env('UI_FONT_CDN', true), FILTER_VALIDATE_BOOL);
        $out = '';
        [$family, $weights] = match (self::themeName()) {
            'material' => ['Roboto', '300;400;500;700'],
            'bootstrap' => ['', ''], // plain Bootstrap uses the system font
            default => ['Inter', '400..800'],
        };
        $local = '/fonts/' . strtolower($family) . '.woff2';
        if ($family !== '' && is_file(Config::$DIR_PUBLIC . $local)) {
            $out .= '<style>@font-face{font-family:"' . $family . '";font-style:normal;font-weight:100 900;font-display:swap;'
                . 'src:url("' . self::escape(self::asset($local)) . '") format("woff2")}</style>';
        } elseif ($family !== '' && !Config::isDesktop() && $cdn) {
            $out .= '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=' . $family . ':wght@' . $weights . '&amp;display=swap">';
        }
        if (self::iconFont()) {
            if (is_file(Config::$DIR_PUBLIC . '/fonts/material-icons.woff2')) {
                $out .= '<style>@font-face{font-family:"Material Icons";font-style:normal;font-weight:400;font-display:block;'
                    . 'src:url("' . self::escape(self::asset('/fonts/material-icons.woff2')) . '") format("woff2")}</style>';
            } else {
                $out .= '<link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">';
            }
        }
        if ($out !== '' && str_contains($out, 'fonts.googleapis.com')) {
            $out = '<link rel="preconnect" href="https://fonts.googleapis.com">'
                . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . $out;
        }
        return $out;
    }

    /**
     * Path of the CSS of a theme inside the framework.
     *
     * @param string|null $theme Theme. Default: the active one.
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function themeCssPath(?string $theme = null): ?string
    {
        $name = $theme ?? self::themeName();
        $path = Config::$DIR_CORE . '/assets/themes/' . $name . '.css';
        return is_file($path) ? $path : null;
    }

    /**
     * Applies the saved light/dark mode before the first paint, for Tailwind (`.dark`, `data-theme`) and Bootstrap
     * (`data-bs-theme`). Without a saved choice it keeps what <html> says.
     *
     * @return string
     */
    private static function colorModeScript(): string
    {
        return '<script>' . self::COLOR_MODE . '</script>';
    }

    private const COLOR_MODE = '(()=>{const h=document.documentElement;let t=null;try{t=localStorage.getItem("bluebird-theme")}catch(e){}'
        . 'if(t!=="dark"&&t!=="light")t=h.dataset.theme||(h.classList.contains("dark")?"dark":"light");'
        . 'h.classList.toggle("dark",t==="dark");h.dataset.theme=h.dataset.bsTheme=t})()';

    /**
     * CSP source of the light/dark script. A hash and not a nonce, because cached pages print it as it was stored.
     *
     * @return string `'sha256-...'`
     *
     * @link https://seip25.github.io/LilaPHP/security.html#por-defecto
     */
    public static function colorModeHash(): string
    {
        return "'sha256-" . base64_encode(hash('sha256', self::COLOR_MODE, true)) . "'";
    }

    /** Bootstrap files: URL on the CDN, local copy used instead when it exists in public/, and integrity hash. */
    private const BOOTSTRAP_ASSETS = [
        'bootstrap' => [
            ['bootstrap@5.3.3/dist/css/bootstrap.min.css', '/css/bootstrap.min.css', 'QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH'],
            ['bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js', '/js/bootstrap.bundle.min.js', 'YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz'],
        ],
        'material' => [
            ['@seip/bootstrap-material@1.0.1/dist/mdl-bootstrap.min.css', '/css/mdl-bootstrap.min.css', 'eS1cxva2UWymdWWaGJpp0q6maxM8R+Ib2X8jTtedUPNrBSjtDTtF3WR3xgCMQBCO'],
            ['@seip/bootstrap-material@1.0.1/dist/mdl-bootstrap.min.js', '/js/mdl-bootstrap.min.js', 'HZy9gTIne26cwjdfRoBe/sAeg7oEGwmqwl27Y0HlWVodxHN++NTrCTP9BcPAn7i5'],
        ],
    ];

    /**
     * Bootstrap files: local copy in public/ when it exists, else the CDN.
     *
     * @param string $theme Theme. Default: the active one.
     * @return string
     */
    private static function bootstrapTags(string $theme): string
    {
        $css = $js = '';
        foreach (array_merge(self::BOOTSTRAP_ASSETS['bootstrap'], $theme === 'material' ? self::BOOTSTRAP_ASSETS['material'] : []) as [$cdn, $local, $hash]) {
            $isLocal = is_file(Config::$DIR_PUBLIC . $local);
            $url = self::escape($isLocal ? self::asset($local) : 'https://cdn.jsdelivr.net/npm/' . $cdn);
            $integrity = $isLocal ? '' : ' integrity="sha384-' . $hash . '" crossorigin="anonymous"';
            if (str_ends_with($local, '.css')) {
                $css .= '<link rel="stylesheet" href="' . $url . '"' . $integrity . '>';
            } else {
                $js .= '<script src="' . $url . '"' . $integrity . ' defer data-persist="true"></script>';
            }
        }
        return $css . $js;
    }

    /**
     * CSS of a Tailwind theme plus the part that every theme shares.
     *
     * @param string|null $theme Theme. Default: the active one.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function themeCss(?string $theme = null): string
    {
        $file = self::themeCssPath($theme);
        return trim(($file !== null ? (string) file_get_contents($file) : '') . "\n" . self::sharedCss());
    }

    /** Rules of <x-app-shell>, <x-auth-card> and the icons. */
    private static function sharedCss(): string
    {
        return (string) file_get_contents(Config::$DIR_CORE . '/assets/themes/shared.css');
    }

    /**
     * CSS added on top of Bootstrap: material palettes, the bridge for LilaPHP classes and the few utilities it uses.
     *
     * @param string|null $theme Theme. Default: the active one.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#bootstrap
     */
    public static function bootstrapCss(?string $theme = null): string
    {
        $dir = Config::$DIR_CORE . '/assets/themes/';
        $css = (string) file_get_contents($dir . 'bootstrap.css') . "\n" . self::sharedCss() . "\n" . (string) file_get_contents($dir . 'bootstrap-utilities.css');
        if (($theme ?? self::themeName()) === 'material') {
            // Only its variables (everything before the Tailwind layers).
            $css = explode("\n@layer", (string) file_get_contents($dir . 'material.css'), 2)[0] . "\n" . $css;
        }
        return $css;
    }

    /**
     * User CSS: app/ui/assets/app.css or app/assets/app.css, without comments or build-only Tailwind directives.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#tailwind-temas
     */
    public static function userCss(): string
    {
        $uiCss = Config::$DIR_APP . '/ui/assets/app.css';
        $source = is_file($uiCss) ? $uiCss : (Config::$DIR_APP . '/assets/app.css');
        $css = is_file($source) ? (string) file_get_contents($source) : '';
        return trim((string) preg_replace(['#/\*.*?\*/#s', '/^\s*@(import\s+["\']tailwindcss["\']|source\s).*$/m'], '', $css));
    }

    /**
     * Every CSS/JS tag the active theme needs: put it inside <head> of the layout.
     *
     * Production with a compiled `public/css/app.css` (php cli.php css:build) → <link>.
     * Otherwise → Tailwind: browser build `public/js/tailwind.js` + theme CSS + app.css. Bootstrap: Bootstrap 5.3 from
     * `public/` or the CDN + theme CSS + app.css.
     *
     * @return string
     *
     * @example
     * ```php
     * <?= \Core\View::styles() ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#tailwind-temas
     */
    public static function styles(): string
    {
        [$framework, $theme] = self::activeTheme();
        $head = self::colorModeScript() . self::themeFonts();
        $useCompiled = !Config::isDev() && self::hasCompiledCss();

        if ($framework === 'bootstrap') {
            return $head . self::bootstrapTags($theme) . ($useCompiled
                ? '<link rel="stylesheet" href="' . self::escape(self::asset('/css/app.css')) . '">'
                : "\n    <style>" . self::bootstrapCss($theme) . "\n" . self::userCss() . '</style>');
        }
        return $head . self::tailwindTags($theme, $useCompiled);
    }

    /**
     * css:build signs the file with its theme: after changing UI_THEME without compiling again, the page falls back to
     * the uncompiled styles instead of looking broken. Older files have no signature: their variables tell which theme they hold.
     *
     * @param string $file
     * @param string $signature
     * @return bool
     */
    private static function isCompiledFor(string $file, string $signature): bool
    {
        static $known = [];
        $key = $file . '|' . (int) @filemtime($file);
        if (!isset($known[$key])) {
            $tail = (string) @file_get_contents($file, false, null, max(0, (int) @filesize($file) - 80));
            if (preg_match('#/\*! lila-theme:([\w/]+) \*/\s*$#', $tail, $m)) {
                $known = [$key => $m[1]];
            } else {
                // Compiled before themes were signed: only material and shadcn existed, and their variables tell which.
                $css = (string) @file_get_contents($file);
                $known = [$key => str_contains($css, '--mdl-') ? 'tailwind/material' : (str_contains($css, '--lila-') ? 'tailwind/shadcn' : '')];
            }
        }
        // No signature and no theme variables: the project's own CSS, from when only material and shadcn existed.
        return $known[$key] === $signature
            || ($known[$key] === '' && in_array($signature, ['tailwind/material', 'tailwind/shadcn'], true));
    }

    /**
     * True when public/css/app.css was compiled for the theme in use. Production ignores it otherwise.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#tailwind-temas
     */
    public static function hasCompiledCss(): bool
    {
        $file = Config::$DIR_PUBLIC . '/css/app.css';
        return is_file($file) && self::isCompiledFor($file, self::framework() . '/' . self::themeName());
    }

    /**
     * Same as styles(); the name used by older layouts.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#tailwind-temas
     */
    public static function tailwind(): string
    {
        return self::styles();
    }

    /**
     * Compiled CSS, or the browser build of Tailwind with the theme.
     *
     * @param string $theme Theme. Default: the active one.
     * @param bool $useCompiled
     * @return string
     */
    private static function tailwindTags(string $theme, bool $useCompiled): string
    {
        if ($useCompiled) {
            return '<link rel="stylesheet" href="' . self::escape(self::asset('/css/app.css')) . '">';
        }

        /** @var array<string, string> $inlineCache */
        static $inlineCache = [];
        if (!isset($inlineCache[$theme]) || Config::isDev()) {
            // The browser build already includes Tailwind and scans the DOM.
            $inlineCache[$theme] = trim(self::themeCss($theme) . "\n\n" . self::userCss());
        }

        $inline = $inlineCache[$theme];
        return '<script src="' . self::escape(self::asset('/js/tailwind.js')) . '" data-persist="true"></script>'
            . ($inline !== '' ? "\n    <style type=\"text/tailwindcss\">{$inline}</style>" : '');
    }

    /**
     * Escapes text for HTML. Same as e().
     *
     * @param mixed $value Any value.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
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
     *
     * @param int $status HTTP status.
     * @param string $message Text for the visitor.
     * @param array|null $errors Errors by field.
     * @return never
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#errores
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

    /**
     * Text of an HTTP status, e.g. "Not Found".
     *
     * @param int $status HTTP status.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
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
     * @param string $__file File to run.
     * @param array<string, mixed> $__vars Variables of the file.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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
     *
     * @param string $name Name without .php.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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
     * @param array<string, mixed> $meta Metadata, see page().
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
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

    /**
     * Path of a layout (app/ui/layouts, else app/layouts).
     *
     * @param string $layout Name without .php.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#layouts
     */
    public static function layoutFile(string $layout): string
    {
        $uiFile = Config::$DIR_APP . '/ui/layouts/' . $layout . '.php';
        if (is_file($uiFile)) {
            return $uiFile;
        }
        return Config::$DIR_APP . '/layouts/' . $layout . '.php';
    }

    /**
     * Rejects names that try to leave the folder.
     *
     * @param string $name Name without .php.
     * @return string
     */
    private static function safeName(string $name): string
    {
        $name = trim(str_replace('\\', '/', $name), '/');
        if ($name === '' || str_contains($name, '..') || str_contains($name, "\0")) {
            throw new \InvalidArgumentException("Invalid view name `{$name}`.");
        }
        return $name;
    }
}

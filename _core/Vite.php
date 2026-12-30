<?php

declare(strict_types=1);

namespace Core;

/**
 * Optional Vite + React integration for LilaPHP.
 *
 * - In development (`public/hot` created by `vite`), emits Vite HMR + React Refresh tags.
 * - In production (`public/build/.vite/manifest.json`), emits hashed CSS and ES module tags.
 * - `<x-react name="App" :props="$data" />` or `react_island('App', $data)` mounts React
 *   islands and passes safe server context via `window.__LILA__`.
 *
 * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
 */
class Vite
{
    private static bool $tagsEmitted = false;
    private static bool $contextEmitted = false;
    /** @var array<string, mixed>|null */
    private static ?array $manifest = null;

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public static function reset(): void
    {
        self::$tagsEmitted = false;
        self::$contextEmitted = false;
        if (Config::isDev()) {
            self::$manifest = null;
        }
    }

    /**
     * Returns the running Vite dev server URL when `public/hot` exists, or null otherwise.
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public static function devServerUrl(): ?string
    {
        $hotFile = Config::$DIR_PUBLIC . '/hot';
        if (!is_file($hotFile)) {
            return null;
        }
        $url = trim((string) @file_get_contents($hotFile));
        return $url !== '' ? rtrim($url, '/') : null;
    }

    /**
     * Emits Vite dev HMR scripts or production manifest `<link>` / `<script>` tags.
     *
     * @param string $entry Entry file of Vite.
     * @return string
     *
     * @example
     * ```php
     * <?= vite() ?>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public static function tags(string $entry = 'resources/react/main.tsx'): string
    {
        self::$tagsEmitted = true;

        $devUrl = self::devServerUrl();
        if ($devUrl !== null) {
            $safeUrl = e($devUrl);
            $safeEntry = e(ltrim($entry, '/'));
            return '<script type="module">'
                . 'if(!window.__vite_plugin_react_preamble_installed__){'
                . 'import("' . $safeUrl . '/@react-refresh").then(function(R){'
                . 'R.default.injectIntoGlobalHook(window);'
                . 'window.$RefreshReg$=function(){};window.$RefreshSig$=function(){return function(t){return t;};};'
                . 'window.__vite_plugin_react_preamble_installed__=true;'
                . '});}'
                . '</script>' . "\n"
                . '<script type="module" src="' . $safeUrl . '/@vite/client"></script>' . "\n"
                . '<script type="module" src="' . $safeUrl . '/' . $safeEntry . '"></script>';
        }

        $manifest = self::loadManifest();
        if ($manifest === null || !isset($manifest[$entry])) {
            return '<!-- Vite build not found: run `npm run build` -->';
        }

        $chunk = $manifest[$entry];
        $tags = [];
        $cssFiles = [];

        foreach ((array) ($chunk['imports'] ?? []) as $importKey) {
            foreach ((array) ($manifest[$importKey]['css'] ?? []) as $css) {
                $cssFiles[$css] = true;
            }
        }
        foreach ((array) ($chunk['css'] ?? []) as $css) {
            $cssFiles[$css] = true;
        }

        foreach (array_keys($cssFiles) as $css) {
            $tags[] = '<link rel="stylesheet" href="' . e('/build/' . ltrim((string) $css, '/')) . '">';
        }
        if (!empty($chunk['file'])) {
            $tags[] = '<script type="module" src="' . e('/build/' . ltrim((string) $chunk['file'], '/')) . '"></script>';
        }

        return implode("\n", $tags);
    }

    /**
     * Emits `window.__LILA__` with safe runtime metadata (user, CSRF, desktop mode, lang).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public static function contextScript(): string
    {
        self::$contextEmitted = true;

        $context = [
            'appName' => Config::$APP_NAME,
            'lang' => Config::$APP_LANG,
            'isDesktop' => Config::isDesktop(),
            'desktopVersion' => Config::isDesktop() ? (string) (Desktop::config()['version'] ?? '0.1.0') : null,
            'csrf' => View::csrfValue(),
            'user' => Auth::user(),
        ];

        $json = (string) json_encode(
            $context,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return '<script>window.__LILA__ = ' . $json . ';</script>';
    }

    /**
     * Renders a React mount container (`<div data-lila-react="...">`) with serialized props,
     * emitting `window.__LILA__` and Vite tags automatically once per request.
     *
     * @param string $component Name of the component in resources/react/.
     * @param array<string, mixed> $props Props (JSON).
     * @param array<string, mixed> $options id, class, entry, autoTags, persist.
     * @return string
     *
     * @example
     * ```php
     * echo Vite::island('Chart', ['data' => $rows]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/frontend.html#react-vite
     */
    public static function island(string $component, array $props = [], array $options = []): string
    {
        $entry = (string) ($options['entry'] ?? 'resources/react/main.tsx');
        $autoTags = (bool) ($options['autoTags'] ?? true);

        $attrs = [
            'id' => $options['id'] ?? null,
            'class' => $options['class'] ?? null,
            'data-lila-react' => $component,
            'data-props' => (string) json_encode(
                $props,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ),
            'data-persist' => !empty($options['persist']) ? 'true' : null,
        ];

        $prefix = '';
        if (!self::$contextEmitted) {
            $prefix .= self::contextScript() . "\n";
        }
        $suffix = '';
        if ($autoTags && !self::$tagsEmitted) {
            $suffix = "\n" . self::tags($entry);
        }

        return $prefix . '<div' . UI::attrs($attrs) . '></div>' . $suffix;
    }

    /** @return array<string, mixed>|null */
    private static function loadManifest(): ?array
    {
        if (self::$manifest !== null && !Config::isDev()) {
            return self::$manifest;
        }

        $candidates = [
            Config::$DIR_PUBLIC . '/build/.vite/manifest.json',
            Config::$DIR_PUBLIC . '/build/manifest.json',
        ];
        foreach ($candidates as $file) {
            if (is_file($file)) {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded)) {
                    return self::$manifest = $decoded;
                }
            }
        }
        return null;
    }
}

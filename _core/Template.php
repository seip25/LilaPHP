<?php

declare(strict_types=1);

namespace Core;

/**
 * Lightweight precompiler and runtime for `<x-*>` UI and project components.
 *
 * Compiles `<x-button>`, `<x-card>`, `<x-form>`, `<x-input>`, `<x-react>`, or custom
 * `app/components/*.php` tags into cached PHP files under `storage/cache/views/`.
 * Plain PHP templates without `<x-` tags bypass compilation with zero overhead.
 *
 * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
 */
class Template
{
    public const CACHE_VERSION = 1;

    /** @var array<int, array{name: string, props: array<string, mixed>}> */
    private static array $stack = [];

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function reset(): void
    {
        self::$stack = [];
    }

    /**
     * Returns the compiled PHP file path for `$file` (or `$file` directly when no `<x-` tags exist).
     *
     * @param string $file Page or component.
     * @return string File to include: the compiled one, or the same file when it has no `<x-*>` tags.
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function compileFile(string $file): string
    {
        $source = (string) file_get_contents($file);
        if (!str_contains($source, '<x-') && !str_contains($source, '</x-')) {
            return $file;
        }

        $dir = Config::storage('cache/views');
        $cacheFile = $dir . '/' . sha1($file . '|v' . self::CACHE_VERSION) . '.php';

        $srcMtime = @filemtime($file) ?: 0;
        $cacheMtime = is_file($cacheFile) ? (@filemtime($cacheFile) ?: 0) : 0;
        // Same date as the source, not "newer": a deploy or an update can bring a changed file with an older date.
        if ($cacheMtime === $srcMtime && $cacheMtime > 0) {
            return $cacheFile;
        }

        $compiled = self::compile($source);
        @mkdir($dir, 0775, true);
        if (self::writeCompiled($cacheFile, $compiled, $srcMtime)) {
            return $cacheFile;
        }

        // storage/ is not writable: use a private folder in the system temp dir.
        $fallbackFile = self::tempDir() . '/' . basename($cacheFile);
        self::writeCompiled($fallbackFile, $compiled, $srcMtime);
        return $fallbackFile;
    }

    /**
     * Writes the compiled file in one step, so no request reads half a file.
     *
     * @param string $target
     * @param string $code
     * @param int $mtime Date of the source file.
     * @return bool
     */
    private static function writeCompiled(string $target, string $code, int $mtime): bool
    {
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $code, LOCK_EX) !== false && @touch($tmp, $mtime ?: time()) && @rename($tmp, $target)) {
            // The process remembers the date of the previous file.
            clearstatcache(true, $target);
            return true;
        }
        @unlink($tmp);
        return false;
    }

    /**
     * The folder holds PHP that gets executed, so it must belong to this user: on a shared server anyone can
     * create files in /tmp beforehand.
     *
     * @return string
     */
    private static function tempDir(): string
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $dir = sys_get_temp_dir() . '/lilaphp-views-' . substr(sha1(Config::$DIR_PROJECT . '|' . $uid), 0, 16);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        clearstatcache(true, $dir);
        if (!is_dir($dir) || is_link($dir) || ($uid !== null && (fileowner($dir) !== $uid || (fileperms($dir) & 0022) !== 0))) {
            throw new \RuntimeException('storage/ is not writable and the temporary folder is not safe: ' . $dir);
        }
        return $dir;
    }

    /**
     * Compiles `<x-*>` tags in HTML segments while leaving PHP blocks and `<script>/<style>/<pre>/<code>` untouched.
     *
     * @param string $source PHP/HTML code.
     * @return string
     *
     * @example
     * ```php
     * echo Template::compile('<x-button label="Ok" />');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function compile(string $source): string
    {
        if (!str_contains($source, '<x-') && !str_contains($source, '</x-')) {
            return $source;
        }

        $tokens = token_get_all($source);
        $out = '';
        $skipTag = null;

        foreach ($tokens as $token) {
            if (!is_array($token)) {
                $out .= $token;
                continue;
            }
            if ($token[0] !== T_INLINE_HTML) {
                $out .= $token[1];
                continue;
            }

            $out .= self::compileHtmlChunk($token[1], $skipTag);
        }

        return $out;
    }

    /**
     * Starts capturing slot content for a paired `<x-name>...</x-name>` component.
     *
     * @param string $name Component name, without `x-`.
     * @param array<string, mixed> $props Attributes.
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function open(string $name, array $props = []): void
    {
        self::$stack[] = ['name' => $name, 'props' => $props];
        ob_start();
    }

    /**
     * Closes the matching `<x-name>` component and renders it with the captured slot.
     *
     * @param string $name Component name.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function close(string $name): string
    {
        $entry = array_pop(self::$stack);
        if ($entry === null) {
            throw new \RuntimeException("Unexpected closing tag </x-{$name}>.");
        }
        $slot = (string) ob_get_clean();
        if ($entry['name'] !== $name) {
            throw new \RuntimeException("Mismatched component tag: expected </x-{$entry['name']}>, got </x-{$name}>.");
        }
        return self::render($name, $entry['props'], $slot);
    }

    /**
     * Renders a project component (`app/components/*.php`) or built-in `Core\UI` / `Core\Vite` component.
     *
     * @param string $name Component name, without `x-`.
     * @param array<string, mixed> $props Attributes.
     * @param string $slot HTML between the tags.
     * @return string
     *
     * @example
     * ```php
     * echo Template::render('badge', ['type' => 'success'], 'Activo');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function render(string $name, array $props = [], string $slot = ''): string
    {
        $relative = str_replace('.', '/', $name);
        if (self::hasProjectComponent($relative)) {
            return View::component($relative, $props, $slot);
        }

        return match ($name) {
            'button' => self::renderButton($props, $slot),
            'form' => UI::form(self::splitAttrs($props, ['id', 'method', 'url', 'action', 'reset', 'redirect', 'toast', 'partial', 'confirm', 'files', 'loading', 'class', 'novalidate', 'attrs']), $slot),
            'input' => self::renderField('input', $props),
            'textarea' => self::renderField('textarea', $props),
            'select' => self::renderSelect($props),
            'checkbox' => self::renderField('checkbox', $props),
            'card' => UI::card(
                (string) ($props['title'] ?? ''),
                $slot,
                (string) ($props['footer'] ?? ''),
                (string) ($props['class'] ?? '')
            ),
            'modal' => UI::modal(
                (string) ($props['id'] ?? 'modal'),
                (string) ($props['title'] ?? ''),
                $slot,
                (string) ($props['footer'] ?? ''),
                (string) ($props['size'] ?? 'max-w-lg')
            ),
            'drawer' => UI::drawer(
                (string) ($props['id'] ?? 'drawer'),
                (string) ($props['title'] ?? ''),
                $slot,
                (string) ($props['side'] ?? 'right')
            ),
            'tabs' => UI::tabs(
                is_array($props['tabs'] ?? null) ? $props['tabs'] : [],
                isset($props['active']) ? (string) $props['active'] : null
            ),
            'datatable' => UI::datatable(
                is_array($props['rows'] ?? null) ? $props['rows'] : [],
                is_array($props['columns'] ?? null) ? $props['columns'] : [],
                array_diff_key($props, ['rows' => true, 'columns' => true])
            ),
            'carousel' => UI::carousel(
                is_array($props['items'] ?? null) ? $props['items'] : [],
                array_diff_key($props, ['items' => true])
            ),
            'stat' => UI::stat(
                (string) ($props['label'] ?? ''),
                $props['value'] ?? '',
                (string) ($props['hint'] ?? ''),
                (string) ($props['trend'] ?? '')
            ),
            'alert' => UI::alert(
                isset($props['message']) ? (string) $props['message'] : self::slotText($slot),
                (string) ($props['type'] ?? 'info'),
                (string) ($props['title'] ?? '')
            ),
            'badge' => UI::badge(
                isset($props['text']) ? (string) $props['text'] : self::slotText($slot),
                (string) ($props['type'] ?? 'neutral')
            ),
            'pagination' => UI::pagination(
                is_array($props['meta'] ?? null) ? $props['meta'] : ['page' => 1, 'last_page' => 1],
                isset($props['baseUrl']) ? (string) $props['baseUrl'] : null
            ),
            'empty' => UI::empty(
                (string) ($props['message'] ?? ''),
                $props['action'] ?? $slot
            ),
            'auth-card', 'admin-auth-card' => UI::authCard((string) ($props['title'] ?? ''), $slot, ['admin' => $name === 'admin-auth-card'] + $props),
            'app-shell' => UI::appShell(is_array($props['links'] ?? null) ? $props['links'] : [], $slot, $props),
            'page-header' => UI::pageHeader((string) ($props['title'] ?? ''), (string) ($props['subtitle'] ?? ''), $slot),
            'icon' => UI::icon((string) ($props['name'] ?? self::slotText($slot)), $props),
            'qr' => UI::qr((string) ($props['value'] ?? self::slotText($slot)), $props),
            'theme-switch' => UI::themeSwitch($props),
            'react' => self::renderReact($props),
            default => throw new \RuntimeException("Component `<x-{$name}>` not found in app/components/ or Core\\UI."),
        };
    }

    /**
     * Deletes compiled view cache files.
     *
     * @return int Number of files removed.
     *
     * @link https://seip25.github.io/LilaPHP/components.html#como-funciona
     */
    public static function clearCache(): int
    {
        $dir = Config::storage('cache/views');
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }

    // ------------------------------------------------------------------
    // Built-in component adapters
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $props
     * @param string $slot
     * @return string
     */
    private static function renderButton(array $props, string $slot): string
    {
        $label = isset($props['label']) ? (string) $props['label'] : self::slotText($slot);
        unset($props['label']);
        $opts = self::splitAttrs($props, [
            'variant', 'size', 'href', 'external', 'type', 'action', 'url',
            'method', 'payload', 'redirect', 'partial', 'toast', 'loading',
            'spinner', 'confirm', 'modal', 'drawer', 'disabled', 'class', 'icon', 'attrs',
        ]);
        return UI::button($label, $opts);
    }

    /**
     * Slot as plain text, for components that escape their content.
     *
     * @param string $slot
     * @return string
     */
    private static function slotText(string $slot): string
    {
        return html_entity_decode(trim(strip_tags($slot)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param string $kind
     * @param array<string, mixed> $props
     * @return string
     */
    private static function renderField(string $kind, array $props): string
    {
        $name = (string) ($props['name'] ?? '');
        $label = (string) ($props['label'] ?? '');
        unset($props['name'], $props['label']);
        $opts = self::splitAttrs($props, ['id', 'type', 'value', 'placeholder', 'required', 'autocomplete', 'hint', 'class', 'rows', 'autoResize', 'checked', 'attrs', 'float']);

        return match ($kind) {
            'textarea' => UI::textarea($name, $label, $opts),
            'checkbox' => UI::checkbox($name, $label, $opts),
            default => UI::input($name, $label, $opts),
        };
    }

    /**
     * @param array<string, mixed> $props
     * @return string
     */
    private static function renderSelect(array $props): string
    {
        $name = (string) ($props['name'] ?? '');
        $label = (string) ($props['label'] ?? '');
        $options = is_array($props['options'] ?? null) ? $props['options'] : [];
        unset($props['name'], $props['label'], $props['options']);
        $opts = self::splitAttrs($props, ['id', 'value', 'placeholder', 'required', 'hint', 'class', 'attrs']);
        return UI::select($name, $label, $options, $opts);
    }

    /**
     * @param array<string, mixed> $props
     * @return string
     */
    private static function renderReact(array $props): string
    {
        $component = (string) ($props['component'] ?? $props['name'] ?? 'App');
        $reactProps = is_array($props['props'] ?? null) ? $props['props'] : [];
        unset($props['component'], $props['name'], $props['props']);
        return Vite::island($component, $reactProps, $props);
    }

    /**
     * Moves unknown attributes (e.g. `min`, `max`, `step`, `data-*`, `aria-*`) into `$o['attrs']`.
     *
     * @param array<string, mixed> $props
     * @param array<int, string> $known
     * @return array<string, mixed>
     */
    private static function splitAttrs(array $props, array $known): array
    {
        $knownMap = array_flip($known);
        $opts = [];
        $extra = is_array($props['attrs'] ?? null) ? $props['attrs'] : [];
        foreach ($props as $k => $v) {
            if ($k === 'attrs') {
                continue;
            }
            if (isset($knownMap[$k])) {
                $opts[$k] = $v;
            } else {
                $extra[$k] = $v;
            }
        }
        if ($extra !== []) {
            $opts['attrs'] = $extra;
        }
        return $opts;
    }

    /**
     * True when the project has its own component with that name.
     *
     * @param string $relative
     * @return bool
     */
    private static function hasProjectComponent(string $relative): bool
    {
        $safe = trim(str_replace('\\', '/', $relative), '/');
        if ($safe === '' || str_contains($safe, '..') || str_contains($safe, "\0")) {
            return false;
        }
        return is_file(Config::$DIR_APP . "/ui/components/{$safe}.php")
            || is_file(Config::$DIR_APP . "/ui/components/{$safe}/index.php")
            || is_file(Config::$DIR_APP . "/components/{$safe}.php")
            || is_file(Config::$DIR_APP . "/components/{$safe}/index.php")
            || is_file(Config::$DIR_APP . "/views/partials/{$safe}.php");
    }

    // ------------------------------------------------------------------
    // Compiler internals
    // ------------------------------------------------------------------

    /**
     * Compiles `<x-*>` tags inside a `T_INLINE_HTML` chunk, skipping `<script>`, `<style>`, `<pre>`, `<code>`.
     *
     * @param string $html
     * @param string|null $skipTag
     * @return string
     */
    private static function compileHtmlChunk(string $html, ?string &$skipTag): string
    {
        $pattern = '/<\/?(script|style|pre|code)\b[^>]*>|<\/x-([a-zA-Z0-9._-]+)\s*>|<x-([a-zA-Z0-9._-]+)((?:\s+(?:[^"\'<>\/]|"[^"]*"|\'[^\']*\'|\/(?!>))*)?)\s*(\/?)>/is';
        $offset = 0;
        $result = '';

        if (!preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        foreach ($matches[0] as $i => [$full, $pos]) {
            $result .= substr($html, $offset, $pos - $offset);
            $offset = $pos + strlen($full);

            $rawTag = $matches[1][$i][0];
            if ($rawTag !== '') {
                $tagLower = strtolower($rawTag);
                $isClosing = str_starts_with($full, '</');
                if ($skipTag === null && !$isClosing && !str_ends_with(rtrim($full), '/>')) {
                    $skipTag = $tagLower;
                } elseif ($skipTag === $tagLower && $isClosing) {
                    $skipTag = null;
                }
                $result .= $full;
                continue;
            }

            if ($skipTag !== null) {
                $result .= $full;
                continue;
            }

            $closingName = $matches[2][$i][0];
            if ($closingName !== '') {
                $result .= '<?php echo \Core\Template::close(' . var_export($closingName, true) . '); ?>';
                continue;
            }

            $name = $matches[3][$i][0];
            $attrStr = $matches[4][$i][0] ?? '';
            $selfClose = ($matches[5][$i][0] ?? '') === '/';
            $propsCode = self::parseAttributes($attrStr);
            $exportedName = var_export($name, true);

            if ($selfClose) {
                $result .= "<?= \Core\Template::render({$exportedName}, {$propsCode}) ?>";
            } else {
                $result .= "<?php \Core\Template::open({$exportedName}, {$propsCode}); ?>";
            }
        }

        $result .= substr($html, $offset);
        return $result;
    }

    /**
     * Parses HTML-style component attributes into a PHP array literal string.
     *
     * Supports:
     *   - `:prop="expr"` or `:prop='expr'` → `'prop' => (expr)`
     *   - `prop="value"` or `prop='value'` → `'prop' => 'value'`
     *   - `required` (bare boolean)        → `'required' => true`
     *
     * @param string $attrString
     * @return string
     */
    private static function parseAttributes(string $attrString): string
    {
        $attrString = trim($attrString);
        if ($attrString === '') {
            return '[]';
        }

        $items = [];
        $pattern = '/(:?[A-Za-z_][A-Za-z0-9_:\-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';
        if (preg_match_all($pattern, $attrString, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $rawName = $m[1];
                $isDynamic = str_starts_with($rawName, ':');
                $name = $isDynamic ? substr($rawName, 1) : $rawName;
                $key = var_export($name, true);

                if (isset($m[2]) && $m[2] !== '' || (str_contains($m[0], '="') && ($m[2] ?? '') === '')) {
                    $val = $m[2] ?? '';
                } elseif (isset($m[3]) && $m[3] !== '' || (str_contains($m[0], "='") && ($m[3] ?? '') === '')) {
                    $val = $m[3] ?? '';
                } elseif (isset($m[4]) && $m[4] !== '') {
                    $val = $m[4];
                } else {
                    $items[] = "{$key} => true";
                    continue;
                }

                if ($isDynamic) {
                    $expr = trim($val);
                    $items[] = "{$key} => ({$expr})";
                } else {
                    $items[] = "{$key} => " . var_export($val, true);
                }
            }
        }

        return '[' . implode(', ', $items) . ']';
    }
}

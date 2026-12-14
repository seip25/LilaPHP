<?php

declare(strict_types=1);

namespace Core;

/**
 * Server-side UI components (Tailwind classes) wired to bluebird-client.js.
 *
 * Every method returns an HTML string, so pages stay plain PHP:
 *
 *   <?= UI::form(['action' => 'crear', 'reset' => true], function () { ?>
 *       <?= UI::input('nombre', 'Nombre', ['required' => true]) ?>
 *       <?= UI::button('Guardar', ['type' => 'submit']) ?>
 *   <?php }) ?>
 *
 *   <?= UI::datatable($clientes, ['id' => 'ID', 'nombre' => 'Nombre'], [
 *       'edit'   => ['href' => '/clientes/{id}'],
 *       'delete' => ['action' => 'eliminar', 'confirm' => '¿Eliminar?'],
 *   ]) ?>
 *
 * Text arguments are escaped. Arguments named `$body`, `$footer`, `$html` or closures are raw HTML.
 */
class UI
{
    private static int $ids = 0;

    // ------------------------------------------------------------------
    // Buttons & links
    // ------------------------------------------------------------------

    /**
     * Button or link.
     *
     * Options:
     *   variant  primary|secondary|outline|danger|soft-danger|subtle-danger|ghost|success   size sm|md|lg
     *   href     render an <a> (SPA navigation)            type submit|button
     *   action   server action name (POST to current page or `url`), with `payload` (array)
     *   url      endpoint for the action / plain fetch     method POST|DELETE|...
     *   confirm  confirmation text                        toast success text (false = none)
     *   redirect navigate after success                   loading text while pending
     *   partial  CSS selector to swap with returned HTML  modal / drawer: id to open
     *   class, attrs (array), icon (raw html)
     *
     * @param array<string, mixed> $o
     */
    public static function button(string $label, array $o = []): string
    {
        $classes = self::buttonClasses((string) ($o['variant'] ?? 'primary'), (string) ($o['size'] ?? 'md'));
        $attrs = ['class' => trim($classes . ' ' . ($o['class'] ?? ''))] + (array) ($o['attrs'] ?? []);
        $content = ($o['icon'] ?? '') . '<span>' . e($label) . '</span>';

        if (isset($o['modal'])) {
            $attrs['data-modal-target'] = (string) $o['modal'];
        }
        if (isset($o['drawer'])) {
            $attrs['data-drawer-target'] = (string) $o['drawer'];
        }

        if (isset($o['href'])) {
            $attrs['href'] = (string) $o['href'];
            if (!empty($o['external'])) {
                $attrs['target'] = '_blank';
                $attrs['rel'] = 'noopener noreferrer';
            }
            return '<a' . self::attrs($attrs) . '>' . $content . '</a>';
        }

        $attrs['type'] = (string) ($o['type'] ?? 'button');

        if (isset($o['action']) || isset($o['url'])) {
            $attrs['data-bb-button'] = 'true';
            $attrs['data-bb-btn-action'] = $o['action'] ?? null;
            $attrs['data-bb-btn-url'] = $o['url'] ?? null;
            $attrs['data-bb-btn-method'] = isset($o['method']) ? strtoupper((string) $o['method']) : null;
            $attrs['data-bb-payload'] = isset($o['payload']) ? self::json($o['payload']) : null;
            $attrs['data-bb-redirect'] = $o['redirect'] ?? null;
            $attrs['data-bb-partial'] = isset($o['partial']) ? (is_bool($o['partial']) ? ($o['partial'] ? 'true' : null) : (string) $o['partial']) : null;
            $attrs['data-bb-toast'] = array_key_exists('toast', $o) ? ($o['toast'] === false ? 'false' : (string) $o['toast']) : null;
            $attrs['data-bb-loading-text'] = $o['loading'] ?? null;
            $attrs['data-bb-spinner'] = ($o['spinner'] ?? true) ? 'true' : null;
            $attrs['data-bb-confirm'] = $o['confirm'] ?? null;
        } elseif (isset($o['confirm'])) {
            $attrs['data-confirm'] = (string) $o['confirm'];
        }

        if (!empty($o['disabled'])) {
            $attrs['disabled'] = true;
        }

        return '<button' . self::attrs($attrs) . '>' . $content . '</button>';
    }

    public static function buttonClasses(string $variant = 'primary', string $size = 'md'): string
    {
        $base = 'inline-flex items-center justify-center gap-2 rounded-md font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-zinc-400/60 dark:focus-visible:ring-zinc-500/60 disabled:opacity-50 disabled:pointer-events-none cursor-pointer';
        $sizes = ['sm' => 'px-3 py-1.5 text-xs', 'md' => 'px-4 py-2 text-sm', 'lg' => 'px-5 py-2.5 text-sm'];
        $variants = [
            'primary' => 'bg-zinc-900 text-zinc-50 hover:bg-zinc-900/90 shadow-xs dark:bg-zinc-50 dark:text-zinc-900 dark:hover:bg-zinc-50/90',
            'secondary' => 'border border-zinc-200 bg-zinc-100 text-zinc-900 hover:bg-zinc-200 shadow-xs dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-50 dark:hover:bg-zinc-700',
            'danger' => 'bg-rose-600 text-white hover:bg-rose-600/90 shadow-xs dark:bg-rose-900/90 dark:text-rose-50 dark:hover:bg-rose-900',
            'soft-danger' => 'border border-rose-200 bg-rose-50 text-rose-600 hover:border-rose-300 hover:bg-rose-100 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-400 dark:hover:border-rose-800 dark:hover:bg-rose-950/80',
            'subtle-danger' => 'border border-rose-200 bg-rose-50 text-rose-600 hover:border-rose-300 hover:bg-rose-100 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-400 dark:hover:border-rose-800 dark:hover:bg-rose-950/80',
            'success' => 'bg-emerald-600 text-white hover:bg-emerald-600/90 shadow-xs dark:bg-emerald-900/90 dark:text-emerald-50 dark:hover:bg-emerald-900',
            'ghost' => 'text-zinc-600 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-400 dark:hover:bg-zinc-800/80 dark:hover:text-zinc-50',
            'outline'=> 'border border-zinc-200 bg-white text-zinc-900 hover:bg-zinc-100 shadow-xs dark:border-zinc-800 dark:bg-zinc-800 dark:text-zinc-50 dark:hover:bg-zinc-800/80',
        ];
        return $base . ' ' . ($sizes[$size] ?? $sizes['md']) . ' ' . ($variants[$variant] ?? $variants['primary']);
    }

    // ------------------------------------------------------------------
    // Forms
    // ------------------------------------------------------------------

    /**
     * Form submitted by bluebird-client.js (no page reload). Works without JavaScript too:
     * the hidden `_action` field routes the plain POST to the same `action()` handler.
     *
     * Options: action (server action name), url (form action, default current page),
     * method (POST|PUT|PATCH|DELETE|GET), reset (bool), redirect, toast (string|false),
     * partial (selector), confirm, files (bool → multipart), loading (text), class, attrs, id.
     *
     * @param array<string, mixed> $o
     */
    public static function form(array $o, string|callable $body): string
    {
        $method = strtoupper((string) ($o['method'] ?? 'POST'));
        $htmlMethod = $method === 'GET' ? 'get' : 'post';

        $attrs = [
            'id' => $o['id'] ?? null,
            'method' => $htmlMethod,
            'action' => $o['url'] ?? null,
            'class' => $o['class'] ?? 'space-y-4',
            'data-bb-form' => 'true',
            'data-bb-action' => $o['action'] ?? null,
            'data-bb-reset' => !empty($o['reset']) ? 'true' : null,
            'data-bb-redirect' => $o['redirect'] ?? null,
            'data-bb-toast' => array_key_exists('toast', $o) ? ($o['toast'] === false ? 'false' : (string) $o['toast']) : null,
            'data-bb-partial' => $o['partial'] ?? null,
            'data-bb-confirm' => $o['confirm'] ?? null,
            'data-bb-loading-text' => $o['loading'] ?? null,
            'data-bb-spinner' => 'true',
            'enctype' => !empty($o['files']) ? 'multipart/form-data' : null,
            'novalidate' => !empty($o['novalidate']) ? true : null,
        ] + (array) ($o['attrs'] ?? []);

        $hidden = '';
        if ($method !== 'GET') {
            $hidden .= View::csrfField();
        }
        if (!in_array($method, ['GET', 'POST'], true)) {
            $hidden .= '<input type="hidden" name="_method" value="' . e($method) . '">';
        }
        if (!empty($o['action'])) {
            $hidden .= '<input type="hidden" name="_action" value="' . e($o['action']) . '">';
        }

        return '<form' . self::attrs($attrs) . '>' . $hidden . self::capture($body) . '</form>';
    }

    /**
     * Labeled input with old value and error slot.
     *
     * Options: type, value, placeholder, required, autocomplete, hint, class, attrs, id.
     *
     * @param array<string, mixed> $o
     */
    public static function input(string $name, string $label = '', array $o = []): string
    {
        $type = (string) ($o['type'] ?? 'text');
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $value = $type === 'password' ? null : ($o['value'] ?? old($name, null));

        $attrs = [
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'value' => is_scalar($value) ? (string) $value : null,
            'placeholder' => $o['placeholder'] ?? null,
            'required' => !empty($o['required']) ? true : null,
            'autocomplete' => $o['autocomplete'] ?? null,
            'class' => trim(self::inputClasses() . ' ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return self::field($name, $label, $id, '<input' . self::attrs($attrs) . '>', $o);
    }

    /**
     * @param array<string, mixed> $o
     */
    public static function textarea(string $name, string $label = '', array $o = []): string
    {
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $value = (string) ($o['value'] ?? old($name, ''));
        $attrs = [
            'id' => $id,
            'name' => $name,
            'rows' => (string) ($o['rows'] ?? 4),
            'placeholder' => $o['placeholder'] ?? null,
            'required' => !empty($o['required']) ? true : null,
            'data-auto-resize' => ($o['autoResize'] ?? true) ? true : null,
            'class' => trim(self::inputClasses() . ' min-h-24 ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return self::field($name, $label, $id, '<textarea' . self::attrs($attrs) . '>' . e($value) . '</textarea>', $o);
    }

    /**
     * Select. `$options` = ['value' => 'Label'].
     *
     * @param array<string|int, string> $options
     * @param array<string, mixed> $o
     */
    public static function select(string $name, string $label, array $options, array $o = []): string
    {
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $selected = (string) ($o['value'] ?? old($name, ''));
        $html = '';
        if (isset($o['placeholder'])) {
            $html .= '<option value="">' . e($o['placeholder']) . '</option>';
        }
        foreach ($options as $value => $text) {
            $html .= '<option value="' . e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . e($text) . '</option>';
        }
        $attrs = [
            'id' => $id,
            'name' => $name,
            'required' => !empty($o['required']) ? true : null,
            'class' => trim(str_replace('block ', '', self::inputClasses()) . ' w-full appearance-none pr-9 h-9 leading-normal ' . ($o['class'] ?? '')),
            'style' => 'appearance:none;-webkit-appearance:none;-moz-appearance:none',
        ] + (array) ($o['attrs'] ?? []);

        $chevron = '<svg class="pointer-events-none absolute right-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>';

        return self::field($name, $label, $id, '<div class="relative"><select' . self::attrs($attrs) . '>' . $html . '</select>' . $chevron . '</div>', $o);
    }

    /**
     * @param array<string, mixed> $o
     */
    public static function checkbox(string $name, string $label, array $o = []): string
    {
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $checked = $o['checked'] ?? (bool) old($name, false);
        $attrs = [
            'id' => $id,
            'name' => $name,
            'type' => 'checkbox',
            'value' => (string) ($o['value'] ?? '1'),
            'checked' => $checked ? true : null,
            'class' => 'h-4 w-4 rounded border-zinc-300 accent-zinc-900 focus:ring-zinc-400 dark:border-zinc-700 dark:bg-zinc-950 dark:accent-zinc-50',
        ] + (array) ($o['attrs'] ?? []);

        return '<div data-bb-field><label for="' . e($id) . '" class="inline-flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">'
            . '<input' . self::attrs($attrs) . '> ' . e($label) . '</label>' . field_error($name) . '</div>';
    }

    public static function inputClasses(): string
    {
        return 'block w-full rounded-md border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-950 placeholder:text-zinc-400 shadow-xs transition-colors focus:border-zinc-400 focus:outline-none focus:ring-2 focus:ring-zinc-950/10 aria-[invalid=true]:border-rose-500 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50 dark:placeholder:text-zinc-500 dark:focus:border-zinc-600 dark:focus:ring-zinc-300/15';
    }

    /**
     * @param array<string, mixed> $o
     */
    private static function field(string $name, string $label, string $id, string $control, array $o): string
    {
        $labelHtml = $label !== ''
            ? '<label for="' . e($id) . '" class="mb-1.5 block text-sm font-medium text-zinc-900 dark:text-zinc-100">' . e($label)
                . (!empty($o['required']) ? ' <span class="text-rose-500">*</span>' : '') . '</label>'
            : '';
        $hint = isset($o['hint']) ? '<p class="mt-1.5 text-xs text-zinc-500 dark:text-zinc-400">' . e($o['hint']) . '</p>' : '';
        return '<div data-bb-field>' . $labelHtml . $control . $hint . field_error($name) . '</div>';
    }

    // ------------------------------------------------------------------
    // Data display
    // ------------------------------------------------------------------

    /**
     * Responsive DataTable (search, pagination, card view on mobile).
     *
     * Renders a plain <table> first (works without JS and for SEO), then bluebird-client.js
     * enhances it. `$columns` = ['key' => 'Label'] or [['key' => 'total', 'label' => 'Total', 'numeric' => true]].
     *
     * Options: rowsPerPage (10), search (true), pagination (true), summaryFields (['id']),
     * edit / delete: ['href' => '/x/{id}'] | ['action' => 'eliminar', 'confirm' => '¿Seguro?'] | 'jsFunctionName',
     * id, class, breakpoint (768).
     *
     * @param array<int, array<string, mixed>|object> $rows
     * @param array<string|int, mixed> $columns
     * @param array<string, mixed> $o
     */
    public static function datatable(array $rows, array $columns, array $o = []): string
    {
        $cols = [];
        foreach ($columns as $key => $col) {
            if (is_array($col)) {
                $cols[] = $col + ['label' => $col['key'] ?? ''];
            } else {
                $cols[] = ['key' => (string) $key, 'label' => (string) $col];
            }
        }

        $data = array_map(static fn ($r): array => is_object($r) ? (method_exists($r, 'toArray') ? $r->toArray() : get_object_vars($r)) : $r, $rows);
        $data = array_map(static fn (array $r): array => array_intersect_key($r, array_flip(array_merge(array_column($cols, 'key'), ['id']))), $data);

        $config = [
            'data' => $data,
            'columns' => array_map(static fn (array $c): array => ['key' => $c['key'], 'title' => $c['label']] + array_intersect_key($c, array_flip(['numeric'])), $cols),
            'rowsPerPage' => (int) ($o['rowsPerPage'] ?? 10),
            'search' => (bool) ($o['search'] ?? true),
            'pagination' => (bool) ($o['pagination'] ?? true),
            'summaryFields' => $o['summaryFields'] ?? [($cols[0]['key'] ?? 'id')],
            'breakpoint' => (int) ($o['breakpoint'] ?? 768),
            'emptyText' => (string) ($o['empty'] ?? (Config::$APP_LANG === 'en' ? 'No records' : 'Sin registros')),
        ];
        foreach (['edit', 'delete'] as $k) {
            if (isset($o[$k])) {
                $config[$k] = $o[$k];
            }
        }

        $thead = '';
        foreach ($cols as $c) {
            $thead .= '<th class="px-4 py-3 font-medium">' . e($c['label']) . '</th>';
        }
        $tbody = '';
        foreach ($data as $row) {
            $tbody .= '<tr class="hover:bg-zinc-50 dark:hover:bg-zinc-900/50 transition-colors">';
            foreach ($cols as $c) {
                $tbody .= '<td class="px-4 py-3 text-zinc-900 dark:text-zinc-100">' . e($row[$c['key']] ?? '-') . '</td>';
            }
            $tbody .= '</tr>';
        }
        if ($data === []) {
            $tbody = '<tr><td class="px-4 py-8 text-center text-zinc-500 dark:text-zinc-400" colspan="' . count($cols) . '">' . e($config['emptyText']) . '</td></tr>';
        }

        $attrs = [
            'id' => $o['id'] ?? self::id('dt'),
            'class' => $o['class'] ?? 'w-full',
            'data-bb-datatable' => 'true',
            'data-bb-datatable-config' => self::json($config),
        ];

        return '<div' . self::attrs($attrs) . '><div class="overflow-x-auto rounded-lg border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-950">'
            . '<table class="w-full text-left text-sm border-collapse"><thead class="border-b border-zinc-200 bg-zinc-50/80 text-xs font-medium text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900/50 dark:text-zinc-400"><tr>' . $thead . '</tr></thead><tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">' . $tbody . '</tbody></table></div></div>';
    }

    /**
     * Carousel. Items: raw HTML strings or ['image' => url, 'title' => '', 'text' => '', 'href' => ''].
     *
     * @param array<int, string|array<string, string>> $items
     * @param array<string, mixed> $o autoplay (bool), interval (ms), class, itemClass
     */
    public static function carousel(array $items, array $o = []): string
    {
        $slides = '';
        $itemClass = (string) ($o['itemClass'] ?? 'carousel-item snap-start shrink-0 w-full');
        foreach ($items as $item) {
            if (is_string($item)) {
                $slides .= '<div class="' . e($itemClass) . '">' . $item . '</div>';
                continue;
            }
            $img = isset($item['image']) ? '<img src="' . e($item['image']) . '" alt="' . e($item['title'] ?? '') . '" class="h-64 w-full object-cover sm:h-80" loading="lazy">' : '';
            $caption = '';
            if (!empty($item['title']) || !empty($item['text'])) {
                $caption = '<div class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/70 to-transparent p-5 text-white">'
                    . (!empty($item['title']) ? '<h3 class="text-lg font-semibold">' . e($item['title']) . '</h3>' : '')
                    . (!empty($item['text']) ? '<p class="text-sm text-white/80">' . e($item['text']) . '</p>' : '') . '</div>';
            }
            $inner = '<div class="relative overflow-hidden rounded-xl">' . $img . $caption . '</div>';
            if (!empty($item['href'])) {
                $inner = '<a href="' . e($item['href']) . '">' . $inner . '</a>';
            }
            $slides .= '<div class="' . e($itemClass) . '">' . $inner . '</div>';
        }

        $nav = 'carousel-%s absolute top-1/2 -translate-y-1/2 %s z-10 grid h-8 w-8 place-items-center rounded-full border border-zinc-200 bg-white/95 text-zinc-700 shadow-xs hover:bg-zinc-100 hover:text-zinc-950 dark:border-zinc-700 dark:bg-zinc-900/95 dark:text-zinc-200 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 cursor-pointer transition-colors';
        $attrs = [
            'class' => 'carousel relative px-11 ' . ($o['class'] ?? ''),
            'data-autoplay' => !empty($o['autoplay']) ? 'true' : null,
            'data-interval' => isset($o['interval']) ? (string) $o['interval'] : null,
        ];

        return '<div' . self::attrs($attrs) . '>'
            . '<div class="carousel-track relative flex overflow-x-auto snap-x snap-mandatory scroll-smooth gap-4 [scrollbar-width:none]">' . $slides . '</div>'
            . '<button type="button" class="' . sprintf($nav, 'prev', 'left-0') . '" aria-label="Anterior">‹</button>'
            . '<button type="button" class="' . sprintf($nav, 'next', 'right-0') . '" aria-label="Siguiente">›</button>'
            . '<div class="carousel-indicators mt-3 flex justify-center gap-2"></div></div>';
    }

    /**
     * Native <dialog> modal. Open with UI::button('Abrir', ['modal' => 'id']) or Bluebird.modal('id').
     */
    public static function modal(string $id, string $title, string|callable $body, string|callable $footer = '', string $size = 'max-w-lg'): string
    {
        $footerHtml = self::capture($footer);
        return '<dialog id="' . e($id) . '" data-bb-modal="true" class="m-auto w-full ' . e($size) . ' rounded-xl border border-zinc-200 bg-white p-0 text-zinc-950 shadow-2xl backdrop:bg-black/50 backdrop:backdrop-blur-xs dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50">'
            . '<div class="flex items-center justify-between border-b border-zinc-200 px-5 py-4 dark:border-zinc-800"><h2 class="text-base font-semibold tracking-tight">' . e($title) . '</h2>'
            . '<button type="button" data-close-modal class="rounded-md p-1 text-zinc-400 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-500 dark:hover:bg-zinc-800 dark:hover:text-zinc-100 cursor-pointer transition-colors" aria-label="Cerrar">✕</button></div>'
            . '<div class="px-5 py-4 text-sm text-zinc-600 dark:text-zinc-400">' . self::capture($body) . '</div>'
            . ($footerHtml !== '' ? '<div class="flex justify-end gap-2 border-t border-zinc-200 px-5 py-3 dark:border-zinc-800">' . $footerHtml . '</div>' : '')
            . '</dialog>';
    }

    /**
     * Side drawer. Open with UI::button('Menú', ['drawer' => 'id']).
     */
    public static function drawer(string $id, string $title, string|callable $body, string $side = 'right'): string
    {
        $pos = match ($side) {
            'left' => 'left-0 top-0 h-full w-80 max-w-[85vw] -translate-x-full border-r',
            'bottom' => 'bottom-0 inset-x-0 max-h-[85vh] translate-y-full border-t',
            'top' => 'top-0 inset-x-0 max-h-[85vh] -translate-y-full border-b',
            default => 'right-0 top-0 h-full w-80 max-w-[85vw] translate-x-full border-l',
        };
        return '<aside id="' . e($id) . '" data-drawer-side="' . e($side) . '" class="drawer fixed z-50 ' . $pos . ' overflow-y-auto border-zinc-200 bg-white p-5 text-zinc-950 shadow-2xl transition-transform duration-300 dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50">'
            . '<div class="mb-4 flex items-center justify-between"><h2 class="text-base font-semibold tracking-tight">' . e($title) . '</h2>'
            . '<button type="button" data-drawer-close class="rounded-md p-1 text-zinc-400 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-500 dark:hover:bg-zinc-800 dark:hover:text-zinc-100 cursor-pointer transition-colors" aria-label="Cerrar">✕</button></div>'
            . self::capture($body) . '</aside>';
    }

    /**
     * Tabs. `$tabs` = ['Label' => html|callable].
     *
     * @param array<string, string|callable> $tabs
     */
    public static function tabs(array $tabs, ?string $active = null): string
    {
        $base = self::id('tab');
        $nav = '';
        $panels = '';
        $i = 0;
        $active ??= (string) array_key_first($tabs);
        foreach ($tabs as $label => $content) {
            $id = $base . '-' . $i++;
            $isActive = (string) $label === $active;
            $nav .= '<button type="button" role="tab" data-tab-target="' . $id . '" aria-selected="' . ($isActive ? 'true' : 'false') . '" class="tab-trigger cursor-pointer border-b-2 px-4 py-2 text-sm font-medium transition-colors '
                . ($isActive ? 'active border-zinc-950 text-zinc-950 dark:border-zinc-50 dark:text-zinc-50' : 'border-transparent text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100') . '">' . e($label) . '</button>';
            $panels .= '<div id="' . $id . '" role="tabpanel" class="tab-content py-4 text-sm text-zinc-600 dark:text-zinc-400 ' . ($isActive ? 'active block' : 'hidden') . '">' . self::capture($content) . '</div>';
        }
        return '<div class="tabs"><div class="flex gap-1 overflow-x-auto border-b border-zinc-200 dark:border-zinc-800" role="tablist">' . $nav . '</div>' . $panels . '</div>';
    }

    public static function card(string $title, string|callable $body, string|callable $footer = '', string $class = ''): string
    {
        $footerHtml = self::capture($footer);
        return '<section class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-950 ' . e($class) . '">'
            . ($title !== '' ? '<h2 class="mb-3 text-base font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">' . e($title) . '</h2>' : '')
            . '<div class="text-sm text-zinc-600 dark:text-zinc-400">' . self::capture($body) . '</div>'
            . ($footerHtml !== '' ? '<div class="mt-4 flex gap-2">' . $footerHtml . '</div>' : '')
            . '</section>';
    }

    /**
     * Metric tile for dashboards.
     */
    public static function stat(string $label, string|int|float $value, string $hint = '', string $trend = ''): string
    {
        $trendClass = str_starts_with($trend, '-') ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400';
        return '<div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-950">'
            . '<p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">' . e($label) . '</p>'
            . '<p class="mt-2 text-2xl font-semibold tracking-tight tabular-nums text-zinc-950 dark:text-zinc-50">' . e($value) . '</p>'
            . ($hint !== '' || $trend !== '' ? '<p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">' . ($trend !== '' ? '<span class="' . $trendClass . '">' . e($trend) . '</span> ' : '') . e($hint) . '</p>' : '')
            . '</div>';
    }

    /**
     * Alert box: info | success | warning | error | danger.
     */
    public static function alert(string $message, string $type = 'info', string $title = ''): string
    {
        $dots = [
            'info' => 'bg-sky-500 ring-4 ring-sky-500/15',
            'success' => 'bg-emerald-500 ring-4 ring-emerald-500/15',
            'warning' => 'bg-amber-500 ring-4 ring-amber-500/15',
            'error' => 'bg-rose-500 ring-4 ring-rose-500/15',
            'danger' => 'bg-rose-500 ring-4 ring-rose-500/15',
        ];
        $dot = $dots[$type] ?? $dots['info'];
        return '<div role="alert" class="flex items-start gap-3 rounded-lg border border-zinc-200 bg-white px-4 py-3 text-sm text-zinc-950 shadow-xs dark:border-zinc-800 dark:bg-zinc-950 dark:text-zinc-50">'
            . '<span class="mt-1.5 h-2 w-2 shrink-0 rounded-full ' . $dot . '" aria-hidden="true"></span>'
            . '<div class="min-w-0 flex-1">'
            . ($title !== '' ? '<p class="font-medium leading-snug">' . e($title) . '</p>' : '')
            . '<p class="' . ($title !== '' ? 'mt-0.5 text-xs text-zinc-500 dark:text-zinc-400' : 'text-zinc-700 dark:text-zinc-300') . '">' . e($message) . '</p>'
            . '</div></div>';
    }

    public static function badge(string $text, string $type = 'neutral'): string
    {
        $dots = [
            'success' => 'bg-emerald-500',
            'warning' => 'bg-amber-500',
            'error' => 'bg-rose-500',
            'danger' => 'bg-rose-500',
            'info' => 'bg-sky-500',
        ];
        $dot = isset($dots[$type])
            ? '<span class="h-1.5 w-1.5 shrink-0 rounded-full ' . $dots[$type] . '" aria-hidden="true"></span>'
            : '';
        return '<span class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200 bg-zinc-50 px-2.5 py-0.5 text-xs font-medium text-zinc-700 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300">'
            . $dot . e($text) . '</span>';
    }

    /**
     * Server-side pagination links from BaseModel::paginate()['meta'].
     *
     * @param array{page:int, last_page:int} $meta
     */
    public static function pagination(array $meta, ?string $baseUrl = null): string
    {
        $last = (int) ($meta['last_page'] ?? 1);
        $page = (int) ($meta['page'] ?? 1);
        if ($last <= 1) {
            return '';
        }
        $baseUrl ??= Request::path();
        $query = $_GET;
        $link = static function (int $p, string $label, bool $active = false, bool $disabled = false) use ($baseUrl, $query): string {
            $query['page'] = $p;
            $cls = 'rounded-md border px-3 py-1.5 text-xs font-medium transition-colors ' . ($active
                ? 'border-zinc-900 bg-zinc-900 text-white dark:border-zinc-100 dark:bg-zinc-100 dark:text-zinc-950'
                : 'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800');
            if ($disabled) {
                return '<span class="' . $cls . ' opacity-40">' . e($label) . '</span>';
            }
            return '<a data-no-active data-scroll="false" class="' . $cls . '" href="' . e($baseUrl . '?' . http_build_query($query)) . '">' . e($label) . '</a>';
        };

        $html = $link(max(1, $page - 1), '«', false, $page === 1);
        for ($p = max(1, $page - 2); $p <= min($last, $page + 2); $p++) {
            $html .= $link($p, (string) $p, $p === $page);
        }
        $html .= $link(min($last, $page + 1), '»', false, $page === $last);
        return '<nav class="mt-4 flex items-center justify-center gap-1.5" aria-label="Paginación">' . $html . '</nav>';
    }

    public static function empty(string $message, string|callable $action = ''): string
    {
        return '<div class="rounded-xl border border-dashed border-zinc-200 px-6 py-12 text-center dark:border-zinc-800">'
            . '<p class="text-sm text-zinc-500 dark:text-zinc-400">' . e($message) . '</p>'
            . (($a = self::capture($action)) !== '' ? '<div class="mt-4">' . $a . '</div>' : '') . '</div>';
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Builds an attribute string. `null`/`false` values are skipped, `true` renders a bare attribute.
     *
     * @param array<string, mixed> $attrs
     */
    public static function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }
            if (!preg_match('/^[A-Za-z_:][A-Za-z0-9_:.\-]*$/', (string) $name)) {
                continue;
            }
            $out .= $value === true ? " {$name}" : ' ' . $name . '="' . e((string) $value) . '"';
        }
        return $out;
    }

    /**
     * JSON safe for HTML attributes (escaped again by attrs()).
     */
    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Returns HTML from a string or captures what a closure echoes/returns.
     */
    public static function capture(string|callable $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        $level = ob_get_level();
        ob_start();
        try {
            $returned = $content();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
        $echoed = (string) ob_get_clean();
        return $echoed . (is_string($returned) ? $returned : '');
    }

    private static function id(string $prefix): string
    {
        return 'bb-' . $prefix . '-' . (++self::$ids) . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    }
}

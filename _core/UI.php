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
 *
 * @link https://seip25.github.io/LilaPHP/components.html#core-ui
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
     * @param string $label Text of the button.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::button('Borrar', ['variant' => 'danger', 'action' => 'delete', 'payload' => ['id' => 5], 'confirm' => '¿Borrar?']);
     * // <x-button action="delete" :payload="['id' => 5]" variant="danger" confirm="¿Borrar?">Borrar</x-button>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-button
     */
    public static function button(string $label, array $o = []): string
    {
        $classes = self::buttonClasses((string) ($o['variant'] ?? 'primary'), (string) ($o['size'] ?? 'md'));
        $attrs = ['class' => trim($classes . ' ' . ($o['class'] ?? ''))] + (array) ($o['attrs'] ?? []);
        $icon = (string) ($o['icon'] ?? '');
        // A bare name (`icon => 'save'`) goes through icon(); anything with markup is used as-is.
        $icon = $icon !== '' && !str_contains($icon, '<') ? self::icon($icon) : $icon;
        $content = $icon . ($label !== '' ? '<span>' . e($label) . '</span>' : '');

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

    /**
     * Classes of a button, to style a link of your own.
     *
     * @param string $variant primary, accent, secondary, outline, danger, soft-danger, success, ghost, flat, flat-primary, flat-accent, fab or icon.
     * @param string $size sm, md or lg.
     * @return string
     *
     * @example
     * ```php
     * <a href="/" class="<?= UI::buttonClasses('outline', 'sm') ?>">Inicio</a>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-button
     */
    public static function buttonClasses(string $variant = 'primary', string $size = 'md'): string
    {
        $validSizes = ['sm' => 'btn-sm', 'md' => 'btn-md', 'lg' => 'btn-lg'];
        $validVariants = [
            'primary' => 'btn-primary',
            'accent' => 'btn-accent',
            'secondary' => 'btn-secondary',
            'danger' => 'btn-danger',
            'soft-danger' => 'btn-soft-danger',
            'subtle-danger' => 'btn-soft-danger',
            'success' => 'btn-success',
            'ghost' => 'btn-ghost',
            'outline' => 'btn-outline',
            'flat' => 'btn-flat',
            'flat-primary' => 'btn-flat-primary',
            'flat-accent' => 'btn-flat-accent',
        ];
        return 'btn ' . ($validSizes[$size] ?? 'btn-md') . ' ' . ($validVariants[$variant] ?? 'btn-primary');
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
     * @param array<string, mixed> $o Options, see the list above.
     * @param callable|string $body HTML, or a function that prints the fields.
     * @return string
     *
     * @example
     * ```php
     * echo UI::form(['action' => 'save', 'reset' => true], fn () => UI::input('name', 'Nombre') . UI::button('Guardar', ['type' => 'submit']));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-form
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
     * Options: type, value, placeholder, required, autocomplete, hint, class, attrs, id,
     * float (default true: floating label in the material theme when there is no placeholder).
     *
     * @param string $name Field name.
     * @param string $label Text of the label.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::input('email', 'Email', ['type' => 'email', 'required' => true]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-input
     */
    public static function input(string $name, string $label = '', array $o = []): string
    {
        $type = (string) ($o['type'] ?? 'text');
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $value = $type === 'password' ? null : ($o['value'] ?? old($name, null));
        $o['_float'] = self::floats($label, $o, in_array($type, ['text', 'email', 'password', 'search', 'tel', 'url', 'number'], true));
        if ($o['_float']) {
            $o['placeholder'] = ' '; // :placeholder-shown tells the CSS whether the field is empty
        }

        $attrs = [
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'value' => is_scalar($value) ? (string) $value : null,
            'placeholder' => $o['placeholder'] ?? null,
            'required' => !empty($o['required']) ? true : null,
            'autocomplete' => $o['autocomplete'] ?? null,
            'class' => trim(self::inputClasses() . self::bs('form-control') . ' ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return self::field($name, $label, $id, '<input' . self::attrs($attrs) . '>', $o);
    }

    /**
     * @param string $name Field name.
     * @param string $label Text of the label.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::textarea('body', 'Mensaje', ['rows' => 5]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-textarea
     */
    public static function textarea(string $name, string $label = '', array $o = []): string
    {
        $id = (string) ($o['id'] ?? 'f_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name));
        $value = (string) ($o['value'] ?? old($name, ''));
        $o['_float'] = self::floats($label, $o, true);
        if ($o['_float']) {
            $o['placeholder'] = ' ';
        }
        $attrs = [
            'id' => $id,
            'name' => $name,
            'rows' => (string) ($o['rows'] ?? 4),
            'placeholder' => $o['placeholder'] ?? null,
            'required' => !empty($o['required']) ? true : null,
            'data-auto-resize' => ($o['autoResize'] ?? true) ? true : null,
            'class' => trim(self::inputClasses() . ' textarea min-h-24' . self::bs('form-control') . ' ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return self::field($name, $label, $id, '<textarea' . self::attrs($attrs) . '>' . e($value) . '</textarea>', $o);
    }

    /**
     * Select. `$options` = ['value' => 'Label'].
     *
     * @param string $name Field name.
     * @param string $label Text of the label.
     * @param array<string|int, string> $options Value => text.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::select('country', 'País', ['uy' => 'Uruguay', 'ar' => 'Argentina'], ['value' => 'uy']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-select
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
            'class' => trim(self::inputClasses() . ' select' . self::bs('form-select') . ' ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return self::field($name, $label, $id, '<select' . self::attrs($attrs) . '>' . $html . '</select>', $o);
    }

    /**
     * @param string $name Field name.
     * @param string $label Text of the label.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::checkbox('terms', 'Acepto los términos', ['required' => true]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-checkbox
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
            'class' => trim('checkbox' . self::bs('form-check-input') . ' ' . ($o['class'] ?? '')),
        ] + (array) ($o['attrs'] ?? []);

        return '<div class="field" data-bb-field><label for="' . e($id) . '" class="checkbox-label">'
            . '<input' . self::attrs($attrs) . '> ' . e($label) . '</label>' . field_error($name) . '</div>';
    }

    /**
     * Classes shared by every text field.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#core-ui
     */
    public static function inputClasses(): string
    {
        return 'input';
    }

    /**
     * @param string $name Field name.
     * @param string $label Text of the label.
     * @param string $id Unique id in the page.
     * @param string $control
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     */
    private static function field(string $name, string $label, string $id, string $control, array $o): string
    {
        $labelHtml = $label !== ''
            ? '<label for="' . e($id) . '" class="label' . self::bs('form-label') . '">' . e($label)
                . (!empty($o['required']) ? ' <span class="text-rose-500">*</span>' : '') . '</label>'
            : '';
        $hint = isset($o['hint']) ? '<p class="hint">' . e($o['hint']) . '</p>' : '';
        $class = !empty($o['_float']) ? 'field field-float' : 'field';
        return '<div class="' . $class . '" data-bb-field>' . $labelHtml . $control . $hint . field_error($name) . '</div>';
    }

    /**
     * Floating label (material theme): only for text-like fields with a label and no real placeholder.
     *
     * @param string $label Text of the label.
     * @param array<string, mixed> $o Options, see the list above.
     * @param bool $textLike
     * @return bool
     */
    private static function floats(string $label, array $o, bool $textLike): bool
    {
        $placeholder = $o['placeholder'] ?? null;
        $float = $o['float'] ?? true;
        $float = is_string($float) ? filter_var($float, FILTER_VALIDATE_BOOL) : (bool) $float;
        return $textLike && $label !== '' && $float && View::framework() !== 'bootstrap'
            && ($placeholder === null || $placeholder === '' || $placeholder === false);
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
     * @param array<int, array<string, mixed>|object> $rows Rows.
     * @param array<string|int, mixed> $columns Column => header.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::datatable($notes, ['id' => 'ID', 'title' => 'Título'], ['rowsPerPage' => 10]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-datatable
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
            $thead .= '<th>' . e($c['label']) . '</th>';
        }
        $tbody = '';
        foreach ($data as $row) {
            $tbody .= '<tr>';
            foreach ($cols as $c) {
                $tbody .= '<td>' . e($row[$c['key']] ?? '-') . '</td>';
            }
            $tbody .= '</tr>';
        }
        if ($data === []) {
            $tbody = '<tr><td class="px-4 py-8 text-center text-sm opacity-60" colspan="' . count($cols) . '">' . e($config['emptyText']) . '</td></tr>';
        }

        $attrs = [
            'id' => $o['id'] ?? self::id('dt'),
            'class' => $o['class'] ?? 'w-full',
            'data-bb-datatable' => 'true',
            'data-bb-datatable-config' => self::json($config),
        ];

        return '<div' . self::attrs($attrs) . '><div class="table-wrap">'
            . '<table class="table"><thead><tr>' . $thead . '</tr></thead><tbody>' . $tbody . '</tbody></table></div></div>';
    }

    /**
     * Carousel. Items: raw HTML strings or ['image' => url, 'title' => '', 'text' => '', 'href' => ''].
     *
     * @param array<int, string|array<string, string>> $items HTML of each slide.
     * @param array<string, mixed> $o autoplay (bool), interval (ms), class, itemClass
     * @return string
     *
     * @example
     * ```php
     * echo UI::carousel(['<img src="/a.jpg" alt="">', '<img src="/b.jpg" alt="">'], ['autoplay' => true]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-carousel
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

        $nav = 'carousel-%s carousel-nav %s';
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
     *
     * @param string $id Unique id in the page.
     * @param string $title Title.
     * @param callable|string $body HTML, or a function that prints it.
     * @param callable|string $footer HTML of the footer.
     * @param string $size Class with the maximum width.
     * @return string
     *
     * @example
     * ```php
     * echo UI::button('Abrir', ['modal' => 'ayuda']) . UI::modal('ayuda', 'Ayuda', '<p>Hola</p>');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-modal
     */
    public static function modal(string $id, string $title, string|callable $body, string|callable $footer = '', string $size = 'max-w-lg'): string
    {
        $footerHtml = self::capture($footer);
        return '<dialog id="' . e($id) . '" data-bb-modal="true" class="modal ' . e($size) . '">'
            . '<div class="modal-header"><h2 class="modal-title">' . e($title) . '</h2>'
            . '<button type="button" data-close-modal class="modal-close" aria-label="Cerrar">✕</button></div>'
            . '<div class="modal-body">' . self::capture($body) . '</div>'
            . ($footerHtml !== '' ? '<div class="modal-footer">' . $footerHtml . '</div>' : '')
            . '</dialog>';
    }

    /**
     * Side drawer. Open with UI::button('Menú', ['drawer' => 'id']).
     *
     * @param string $id Unique id in the page.
     * @param string $title Title.
     * @param callable|string $body HTML, or a function that prints it.
     * @param string $side right, left, top or bottom.
     * @return string
     *
     * @example
     * ```php
     * echo UI::button('Menú', ['drawer' => 'menu']) . UI::drawer('menu', 'Menú', '<p>Hola</p>', 'left');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-drawer
     */
    public static function drawer(string $id, string $title, string|callable $body, string $side = 'right'): string
    {
        $pos = match ($side) {
            'left' => 'left-0 top-0 h-full w-80 max-w-[85vw] -translate-x-full border-r',
            'bottom' => 'bottom-0 inset-x-0 max-h-[85vh] translate-y-full border-t',
            'top' => 'top-0 inset-x-0 max-h-[85vh] -translate-y-full border-b',
            default => 'right-0 top-0 h-full w-80 max-w-[85vw] translate-x-full border-l',
        };
        return '<aside id="' . e($id) . '" data-drawer-side="' . e($side) . '" class="drawer ' . $pos . '">'
            . '<div class="drawer-header"><h2 class="modal-title">' . e($title) . '</h2>'
            . '<button type="button" data-drawer-close class="modal-close" aria-label="Cerrar">✕</button></div>'
            . self::capture($body) . '</aside>';
    }

    /**
     * Tabs. `$tabs` = ['Label' => html|callable].
     *
     * @param array<string, string|callable> $tabs Title => HTML.
     * @param string|null $active Title of the open tab. Default: the first.
     * @return string
     *
     * @example
     * ```php
     * echo UI::tabs(['Datos' => '<p>...</p>', 'Historial' => '<p>...</p>']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-tabs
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
            $nav .= '<button type="button" role="tab" data-tab-target="' . $id . '" aria-selected="' . ($isActive ? 'true' : 'false') . '" class="tab-trigger'
                . ($isActive ? ' active' : '') . '">' . e($label) . '</button>';
            $panels .= '<div id="' . $id . '" role="tabpanel" class="tab-content ' . ($isActive ? 'active block' : 'hidden') . '">' . self::capture($content) . '</div>';
        }
        return '<div class="tabs bb-themed-tabs"><div class="tab-list" role="tablist">' . $nav . '</div>' . $panels . '</div>';
    }

    /**
     * Box with title, body and footer.
     *
     * @param string $title Title.
     * @param callable|string $body HTML, or a function that prints it.
     * @param callable|string $footer HTML of the footer.
     * @param string $class Extra classes.
     * @return string
     *
     * @example
     * ```php
     * echo UI::card('Resumen', '<p>Hola</p>');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-card
     */
    public static function card(string $title, string|callable $body, string|callable $footer = '', string $class = ''): string
    {
        $footerHtml = self::capture($footer);
        return '<section class="' . trim('card ' . e($class)) . '">'
            . ($title !== '' ? '<h2 class="card-title">' . e($title) . '</h2>' : '')
            . '<div class="card-body">' . self::capture($body) . '</div>'
            . ($footerHtml !== '' ? '<div class="card-footer">' . $footerHtml . '</div>' : '')
            . '</section>';
    }

    /**
     * Metric tile for dashboards.
     *
     * @param string $label Name of the metric.
     * @param string|int|float $value Value.
     * @param string $hint Small text below.
     * @param string $trend Change, e.g. '+12%' (green) or '-3%' (red).
     * @return string
     *
     * @example
     * ```php
     * echo UI::stat('Ventas', '1.240', 'este mes', '+12%');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-stat
     */
    public static function stat(string $label, string|int|float $value, string $hint = '', string $trend = ''): string
    {
        $trendClass = str_starts_with($trend, '-') ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400';
        return '<div class="stat">'
            . '<p class="stat-label">' . e($label) . '</p>'
            . '<p class="stat-value">' . e($value) . '</p>'
            . ($hint !== '' || $trend !== '' ? '<p class="stat-hint">' . ($trend !== '' ? '<span class="' . $trendClass . '">' . e($trend) . '</span> ' : '') . e($hint) . '</p>' : '')
            . '</div>';
    }

    /**
     * Alert box: info | success | warning | error | danger.
     *
     * @param string $message Text (escaped).
     * @param string $type info, success, warning or error.
     * @param string $title Title.
     * @return string
     *
     * @example
     * ```php
     * echo UI::alert('Se guardó el cambio.', 'success', 'Listo');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-alert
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
        $safeType = isset($dots[$type]) ? $type : 'info';
        $dot = $dots[$safeType];
        return '<div role="alert" class="alert alert-' . $safeType . '">'
            . '<span class="alert-dot mt-1.5 h-2 w-2 shrink-0 rounded-full ' . $dot . '" aria-hidden="true"></span>'
            . '<div class="min-w-0 flex-1">'
            . ($title !== '' ? '<p class="font-medium leading-snug">' . e($title) . '</p>' : '')
            . '<p class="' . ($title !== '' ? 'mt-0.5 text-xs opacity-75' : 'opacity-90') . '">' . e($message) . '</p>'
            . '</div></div>';
    }

    /**
     * Icon, e.g. `UI::icon('delete')`. UI_ICONS chooses how: `svg` (default) prints a drawing of the framework, with no
     * fonts and no internet; `material` uses the Google font; `none` prints the `fallback` option (trusted HTML) or ''.
     * Your own drawings go in `app/ui/icons/<name>.svg`.
     * Options: class, fallback, label (accessible name; without it the icon is aria-hidden).
     *
     * @param string $name Name in https://fonts.google.com/icons, e.g. 'home'. SVG brings the 214 most used.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::icon('home');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-icon
     */
    public static function icon(string $name, array $o = []): string
    {
        if (!View::iconsEnabled()) {
            return (string) ($o['fallback'] ?? '');
        }
        $name = (string) preg_replace('/[^a-z0-9_]/', '', strtolower($name));
        $label = (string) ($o['label'] ?? '');
        $font = View::iconFont();
        $attrs = ['class' => trim(($font ? 'material-icons ' : 'lila-icon ') . ($o['class'] ?? ''))]
            + ($label !== '' ? ['role' => 'img', 'aria-label' => $label] : ['aria-hidden' => 'true']);
        if ($font) {
            return '<span' . self::attrs($attrs) . '>' . $name . '</span>';
        }
        $svg = self::svgIcon($name);
        return $svg === null
            ? (string) ($o['fallback'] ?? '')
            : (string) preg_replace_callback('/<svg\b/', static fn (): string => '<svg' . self::attrs($attrs), $svg, 1);
    }

    /**
     * Inline SVG QR code (pure PHP, see Core\Qr), on a white tile so it scans in dark mode too.
     * Options: size (px, default 192), ecl (L|M|Q|H), label, class.
     *
     * @param string $value Text or URL.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::qr('https://ejemplo.com', ['size' => 160, 'label' => 'Sitio']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-qr
     */
    public static function qr(string $value, array $o = []): string
    {
        $svg = Qr::svg($value, [
            'size' => (int) ($o['size'] ?? 192),
            'ecl' => (string) ($o['ecl'] ?? 'M'),
            'label' => (string) ($o['label'] ?? 'QR'),
            'border' => 2,
        ]);
        return '<div class="' . e(trim('qr-box ' . ($o['class'] ?? ''))) . '">' . $svg . '</div>';
    }

    /**
     * Small label for states.
     *
     * @param string $text Text (escaped).
     * @param string $type neutral, success, warning, error or info.
     * @return string
     *
     * @example
     * ```php
     * echo UI::badge('Pagado', 'success');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-badge
     */
    public static function badge(string $text, string $type = 'neutral'): string
    {
        $dots = [
            'success' => 'bg-emerald-500',
            'warning' => 'bg-amber-500',
            'error' => 'bg-rose-500',
            'danger' => 'bg-rose-500',
            'info' => 'bg-sky-500',
        ];
        $safeType = preg_replace('/[^a-z0-9_-]/i', '', $type) ?: 'neutral';
        $dot = isset($dots[$type])
            ? '<span class="h-1.5 w-1.5 shrink-0 rounded-full ' . $dots[$type] . '" aria-hidden="true"></span>'
            : '';
        return '<span class="badge badge-' . $safeType . '">' . $dot . e($text) . '</span>';
    }

    /**
     * Server-side pagination links from BaseModel::paginate()['meta'].
     *
     * @param array{page:int, last_page:int} $meta page and last_page, as returned by TableQuery::paginate().
     * @param string|null $baseUrl URL of the links. Default: the current one.
     * @return string
     *
     * @example
     * ```php
     * echo UI::pagination($result['meta']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-pagination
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
            $cls = 'page-link' . ($active ? ' is-active' : '') . ($disabled ? ' is-disabled opacity-40' : '');
            if ($disabled) {
                return '<span class="' . $cls . '">' . e($label) . '</span>';
            }
            return '<a data-no-active data-scroll="false" class="' . $cls . '" href="' . e($baseUrl . '?' . http_build_query($query)) . '">' . e($label) . '</a>';
        };

        $html = $link(max(1, $page - 1), '«', false, $page === 1);
        for ($p = max(1, $page - 2); $p <= min($last, $page + 2); $p++) {
            $html .= $link($p, (string) $p, $p === $page);
        }
        $html .= $link(min($last, $page + 1), '»', false, $page === $last);
        return '<nav class="pagination" aria-label="Paginación">' . $html . '</nav>';
    }

    /**
     * Message for lists without rows.
     *
     * @param string $message Text (escaped).
     * @param callable|string $action HTML of a button.
     * @return string
     *
     * @example
     * ```php
     * echo UI::empty('Todavía no hay notas.', UI::button('Crear', ['modal' => 'nueva']));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-empty
     */
    public static function empty(string $message, string|callable $action = ''): string
    {
        return '<div class="empty-state">'
            . '<p class="text-sm opacity-75">' . e($message) . '</p>'
            . (($a = self::capture($action)) !== '' ? '<div class="mt-4">' . $a . '</div>' : '') . '</div>';
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Builds an attribute string. `null`/`false` values are skipped, `true` renders a bare attribute.
     *
     * @param array<string, mixed> $attrs Name => value. true prints only the name; false and null print nothing.
     * @return string
     *
     * @example
     * ```php
     * UI::attrs(['id' => 'x', 'disabled' => true]); // ' id="x" disabled'
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#core-ui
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
     *
     * @param mixed $value Any value.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#core-ui
     */
    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Returns HTML from a string or captures what a closure echoes/returns.
     *
     * @param callable|string $content HTML, or a function that prints or returns it.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/components.html#core-ui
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

    /**
     * Extra classes that only make sense with UI_FRAMEWORK=bootstrap.
     *
     * @param string $classes
     * @return string
     */
    private static function bs(string $classes): string
    {
        return View::framework() === 'bootstrap' ? ' ' . $classes : '';
    }

    /**
     * Theme picker to try every look on your own pages. Development only: in production it prints nothing.
     * The choice lives in a cookie of your browser; write the one you like with `php cli.php theme`.
     *
     * @param array $o Options: class.
     * @return string
     *
     * @example
     * ```php
     * <x-theme-switch />
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-theme-switch
     */
    public static function themeSwitch(array $o = []): string
    {
        if (!Config::isDev()) {
            return '';
        }
        $base = implode('-', Config::resolveTheme(Config::$UI_THEME, Config::$UI_ACCENT, Config::$UI_FRAMEWORK));
        $current = View::themeName() . '|' . View::accent() . '|' . View::framework();
        $options = '';
        foreach (Config::UI_FRAMEWORK_THEMES as $framework => $themes) {
            foreach ($themes as $theme) {
                $options .= '<optgroup label="' . e(ucfirst($theme) . ' · ' . ucfirst($framework)) . '">';
                foreach (Config::UI_THEME_ACCENTS[$theme] as $accent) {
                    $value = "{$theme}|{$accent}|{$framework}";
                    $options .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . '>' . "{$theme} · {$accent}" . '</option>';
                }
                $options .= '</optgroup>';
            }
        }
        $title = Config::$APP_LANG === 'en' ? 'Theme (development only)' : 'Tema (solo en desarrollo)';
        $onChange = "document.cookie='" . View::THEME_COOKIE . "='+encodeURIComponent(this.value+'|{$base}')+';path=/;max-age=31536000;samesite=lax';location.reload()";
        return '<select data-theme-switch autocomplete="off" aria-label="' . e($title) . '" title="' . e($title) . '" onchange="' . e($onChange) . '" class="'
            . trim('input select' . self::bs('form-select form-select-sm') . ' ' . e($o['class'] ?? 'w-44')) . '">' . $options . '</select>';
    }

    /**
     * Unique id for the elements of a component.
     *
     * @param string $prefix
     * @return string
     */
    private static function id(string $prefix): string
    {
        return 'bb-' . $prefix . '-' . (++self::$ids) . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    }

    /**
     * Card for login, register and similar screens: icon, title, subtitle, your form and links below.
     * Options: subtitle, icon (icon name), brand (small text on top), links (['/register' => 'Crear cuenta']), admin.
     *
     * @param string $title Title.
     * @param callable|string $body HTML of the form, or a function that prints it.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::authCard('Ingresar', $form, ['icon' => 'lock', 'links' => ['/register' => 'Crear cuenta']]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-auth-card
     */
    public static function authCard(string $title, string|callable $body, array $o = []): string
    {
        $admin = filter_var($o['admin'] ?? false, FILTER_VALIDATE_BOOL);
        $icon = self::icon((string) ($o['icon'] ?? ($admin ? 'admin_panel_settings' : 'lock')));
        $links = '';
        foreach ((array) ($o['links'] ?? []) as $href => $label) {
            $links .= self::button((string) $label, ['href' => (string) $href, 'variant' => 'flat-primary', 'size' => 'sm']);
        }
        return '<div class="auth-page"><section class="' . trim('card auth-card ' . ($admin ? 'auth-card-admin ' : '') . e($o['class'] ?? '')) . '">'
            . '<div class="auth-header">'
            . (($o['brand'] ?? '') !== '' ? '<p class="auth-brand">' . e($o['brand']) . '</p>' : '')
            . ($icon !== '' ? '<span class="auth-icon">' . $icon . '</span>' : '')
            . '<h1 class="auth-title">' . e($title) . '</h1>'
            . (($o['subtitle'] ?? '') !== '' ? '<p class="auth-subtitle">' . e($o['subtitle']) . '</p>' : '')
            . ($admin ? self::badge(Config::$APP_LANG === 'en' ? 'Restricted area' : 'Acceso restringido', 'warning') : '')
            . '</div><div class="auth-body">' . self::capture($body) . '</div>'
            . ($links !== '' ? '<div class="card-footer auth-links">' . $links . '</div>' : '')
            . '</section></div>';
    }

    /**
     * Frame of a panel: top bar, side menu (a drawer on the phone) and content. Goes inside <body> of a layout.
     *
     * Each link is `'/url' => 'Texto'` or `'/url' => ['label' => 'Texto', 'icon' => 'home', 'exact' => true, 'badge' => 3]`.
     * A text without URL is the title of a group: `['/a' => 'A', 'Ventas', '/b' => 'B']`. Links that the desktop build
     * excludes are not shown.
     * Options: brand (default APP_NAME), home (link of the brand), user (name), logout ('/logout' or false),
     * theme (false hides the light/dark button), actions (HTML at the right of the bar).
     *
     * @param array<int|string, string|array<string, mixed>> $links Menu.
     * @param callable|string $body Content: `$outlet` in a layout.
     * @param array<string, mixed> $o Options, see the list above.
     * @return string
     *
     * @example
     * ```php
     * echo UI::appShell(['/panel' => ['label' => 'Inicio', 'icon' => 'home']], $outlet, ['user' => Auth::user()['name'] ?? '']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-app-shell
     */
    public static function appShell(array $links, string|callable $body, array $o = []): string
    {
        $en = Config::$APP_LANG === 'en';
        $menu = '';
        foreach ($links as $href => $item) {
            if (is_int($href)) {
                $menu .= '<p class="app-shell-group">' . e(is_array($item) ? ($item['label'] ?? '') : $item) . '</p>';
                continue;
            }
            if (!route_enabled($href)) {
                continue;
            }
            $item = is_array($item) ? $item : ['label' => $item];
            $exact = (bool) ($item['exact'] ?? false);
            $active = is_active($href, $exact);
            $menu .= '<a href="' . e($href) . '" data-exact="' . ($exact ? 'true' : 'false') . '" class="app-nav-link' . ($active ? ' is-active" aria-current="page' : '') . '">'
                . self::icon((string) ($item['icon'] ?? 'chevron_right')) . '<span>' . e($item['label'] ?? $href) . '</span>'
                . (isset($item['badge']) && (string) $item['badge'] !== '' ? '<span class="badge badge-neutral app-shell-count">' . e($item['badge']) . '</span>' : '')
                . '</a>';
        }
        $logout = $o['logout'] ?? '/logout';
        $user = trim((string) ($o['user'] ?? ''));

        return '<header class="app-header"><nav class="app-shell-bar">'
            . '<a href="' . e($o['home'] ?? array_key_first(array_filter($links, 'is_string', ARRAY_FILTER_USE_KEY)) ?? '/') . '" data-no-active class="app-brand"><span>' . e($o['brand'] ?? Config::$APP_NAME) . '</span></a>'
            . '<div class="app-shell-tools">' . self::capture($o['actions'] ?? '')
            . (filter_var($o['theme'] ?? true, FILTER_VALIDATE_BOOL)
                ? '<button type="button" data-toggle="theme" class="app-nav-btn" aria-label="' . ($en ? 'Light or dark' : 'Claro u oscuro') . '">' . self::icon('dark_mode', ['fallback' => '◐']) . '</button>' : '')
            . ($user !== '' ? '<span class="app-shell-user">' . e($user) . '</span>' : '')
            . (is_string($logout) && !in_array($logout, ['', 'false'], true) && route_enabled($logout)
                ? '<a href="' . e($logout) . '" data-no-prefetch data-no-router data-no-active class="app-nav-btn">' . ($en ? 'Sign out' : 'Salir') . '</a>' : '')
            . '</div></nav></header>'
            . '<main class="app-shell"><aside data-auto-drawer data-keep-mobile-inline class="app-sidebar app-shell-side">' . $menu . '</aside>'
            . '<section class="app-shell-content">' . self::capture($body) . '</section></main>';
    }

    /**
     * Title of a page with its buttons at the right.
     *
     * @param string $title Title.
     * @param string $subtitle Text below the title.
     * @param callable|string $actions HTML of the buttons.
     * @return string
     *
     * @example
     * ```php
     * echo UI::pageHeader('Clientes', '128 activos', UI::button('Nuevo', ['href' => '/clientes/nuevo']));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#x-page-header
     */
    public static function pageHeader(string $title, string $subtitle = '', string|callable $actions = ''): string
    {
        $buttons = trim(self::capture($actions));
        return '<div class="page-header"><div><h1 class="page-title">' . e($title) . '</h1>'
            . ($subtitle !== '' ? '<p class="text-sm muted">' . e($subtitle) . '</p>' : '') . '</div>'
            . ($buttons !== '' ? '<div class="page-header-actions">' . $buttons . '</div>' : '') . '</div>';
    }

    /** @var array<string, string>|null Drawings of _core/assets/icons/icons.php. */
    private static ?array $svgIcons = null;

    /** Inline SVG of an icon: `app/ui/icons/<name>.svg` of the project first, then the ones of the framework. */
    private static function svgIcon(string $name): ?string
    {
        $own = Config::$DIR_APP . "/ui/icons/{$name}.svg";
        if ($name !== '' && is_file($own)) {
            return (string) file_get_contents($own);
        }
        self::$svgIcons ??= require Config::$DIR_CORE . '/assets/icons/icons.php';
        return isset(self::$svgIcons[$name])
            ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . self::$svgIcons[$name] . '</svg>'
            : null;
    }
}

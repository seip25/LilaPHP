<?php

use Core\UI;

page([
    'title' => 'Nosotros · LilaPHP',
    'description' => 'La filosofía de LilaPHP: simple, rápido y mantenible.',
    'canonical' => true,
]);
$simpleTab = <<<HTML
    <p>Un archivo por página. Lo que ves en <code>app/pages</code> es lo que responde el servidor.</p>
HTML;
$rapidoTab = <<<HTML
    <p>Sin framework pesado: OPcache, caché de HTML por página y navegación parcial del lado del cliente.</p>
HTML;

$portableTab = <<<HTML
    <p>php -S, php-fpm o FrankenPHP. En la web o como app de escritorio con SQLite local.</p>
HTML;
?>

<article class="mx-auto max-w-3xl">
    <h1 class="text-3xl font-bold tracking-tight text-zinc-950 dark:text-zinc-50">Por qué LilaPHP</h1>
    <p class="mt-4 text-zinc-500 dark:text-zinc-400">
        Muchos proyectos son paneles, landings y formularios para 10-50 usuarios por día. No necesitan 200 MB de RAM ni
        un pipeline de build.
    </p>

    <div class="mt-8">
        <?= UI::tabs([
            'Simple' => $simpleTab,
            'Rápido' => $rapidoTab,
            'Portable' => $portableTab,
        ]) ?>
    </div>

    <div class="mt-8 flex flex-wrap gap-2">
        <?= UI::button('Abrir modal', ['modal' => 'demo-modal', 'variant' => 'secondary']) ?>
        <?= UI::button('Success', ['variant' => 'ghost', 'attrs' => ['data-toast' => 'Cambios guardados correctamente.', 'data-toast-title' => 'Listo', 'data-toast-type' => 'success']]) ?>
        <?= UI::button('Info', ['variant' => 'ghost', 'attrs' => ['data-toast' => 'Hay una nueva versión disponible.', 'data-toast-title' => 'Información', 'data-toast-type' => 'info']]) ?>
        <?= UI::button('Warning', ['variant' => 'ghost', 'attrs' => ['data-toast' => 'Revisá los datos antes de continuar.', 'data-toast-title' => 'Atención', 'data-toast-type' => 'warning']]) ?>
        <?= UI::button('Danger', ['variant' => 'ghost', 'attrs' => ['data-toast' => 'No se pudo completar la acción.', 'data-toast-title' => 'Error', 'data-toast-type' => 'danger']]) ?>
    </div>

    <?= UI::modal('demo-modal', 'Modal nativo', '<p>Un <code>&lt;dialog&gt;</code> generado con <code>UI::modal()</code>.</p>', UI::button('Cerrar', ['variant' => 'secondary', 'attrs' => ['data-close-modal' => true]])) ?>
</article>
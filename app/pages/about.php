<?php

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
        <x-tabs :tabs="['Simple' => $simpleTab, 'Rápido' => $rapidoTab, 'Portable' => $portableTab]" />
    </div>

    <div class="mt-8 flex flex-wrap gap-2">
        <x-button modal="demo-modal" variant="outline">Abrir modal</x-button>
        <x-button variant="ghost" data-toast="Cambios guardados correctamente." data-toast-title="Listo" data-toast-type="success">Success</x-button>
        <x-button variant="ghost" data-toast="Hay una nueva versión disponible." data-toast-title="Información" data-toast-type="info">Info</x-button>
        <x-button variant="ghost" data-toast="Revisá los datos antes de continuar." data-toast-title="Atención" data-toast-type="warning">Warning</x-button>
        <x-button variant="ghost" data-toast="No se pudo completar la acción." data-toast-title="Error" data-toast-type="danger">Danger</x-button>
    </div>

    <x-modal id="demo-modal" title="Modal nativo">
        <p>Un <code>&lt;dialog&gt;</code> generado con <code>&lt;x-modal&gt;</code>.</p>
        <div class="mt-5 flex justify-end">
            <x-button variant="secondary" data-close-modal="true">Cerrar</x-button>
        </div>
    </x-modal>
</article>
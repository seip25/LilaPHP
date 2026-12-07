<?php

use Core\UI;

page([
    'title' => 'LilaPHP · Apps PHP rápidas, livianas y sin build',
    'description' => 'Framework PHP minimalista: páginas en un solo archivo, SPA sin JavaScript, SQLite y deploy en un comando.',
    'keywords' => 'php, framework, spa, sqlite, frankenphp',
    'canonical' => true,
    'image' => '/images/lila.png',
    'jsonLD' => [
        '@context' => 'https://schema.org',
        '@type' => 'SoftwareApplication',
        'name' => 'LilaPHP',
        'applicationCategory' => 'DeveloperApplication',
        'operatingSystem' => 'Linux, macOS, Windows',
    ],
    'cache' => 300,                                // cached HTML: CSRF token and toasts are injected per request
    'userKey' => (string) (\Core\Auth::id() ?? 'guest'), // the header changes when logged in
]);

// Server action: <form data-bb-form data-bb-action="contacto"> posts here (works without JS too).
action('contacto', function () {
    $data = validate([
        'nombre' => 'required|min_length:2|max_length:80',
        'email' => 'required|email',
        'mensaje' => 'required|min_length:10|max_length:1000',
    ]);
    \Core\Logger::info('Nuevo contacto', $data);
    return ['message' => "¡Gracias {$data['nombre']}! Te respondemos pronto."];
});

$features = [
    ['icon' => '📄', 'title' => 'Una página, un archivo', 'text' => 'Ruta, lógica, acciones y HTML juntos en app/pages. Sin controladores ni registro de rutas.'],
    ['icon' => '⚡', 'title' => 'SPA sin escribir JS', 'text' => 'Los links internos cambian solo el contenido; title, meta y JSON-LD se actualizan solos.'],
    ['icon' => '🗄️', 'title' => 'SQLite por defecto', 'text' => 'WAL, migraciones desde los modelos y backup con un comando. MySQL cambiando el .env.'],
    ['icon' => '🚀', 'title' => 'Deploy guiado', 'text' => 'sudo php cli.php deploy:setup crea systemd, Nginx y HTTPS con Certbot.'],
    ['icon' => '🖥️', 'title' => 'También escritorio', 'text' => 'El mismo código PHP corre como app offline con Tauri y SQLite local.'],
    ['icon' => '🪶', 'title' => '~20 MB de RAM', 'text' => 'Sin Node ni Docker en producción. Ideal para muchas apps chicas en un VPS.'],
];
?>
<section class="py-12 text-center sm:py-20">
    <span
        class="inline-flex items-center gap-2 rounded-full border border-zinc-200 bg-zinc-50 px-3 py-1 text-xs font-medium text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>
        PHP 8.3+ · sin build · sin Docker
    </span>
    <h1 class="mx-auto mt-6 max-w-3xl text-4xl font-bold tracking-tight text-zinc-950 sm:text-6xl dark:text-zinc-50">
        Apps web en PHP que se sienten <span
            class="bg-gradient-to-r from-violet-500 to-sky-500 dark:from-violet-400 dark:to-sky-400 bg-clip-text text-transparent">como una SPA</span>
    </h1>
    <p class="mx-auto mt-5 max-w-2xl text-lg text-zinc-500 dark:text-zinc-400">
        Escribí el 90% en PHP. Bluebird se encarga de la navegación sin recarga, formularios, toasts, tablas y modales.
    </p>
    <div class="mt-8 flex flex-wrap justify-center gap-3">
        <x-button variant="secondary" size="lg">
            <a href="/panel">Ver panel de ejemplo</a>
        </x-button>
        <x-button  variant="outline" size="lg">
           <a href="https://seip25.github.io/LilaPHP/" >Documentación</a> 
        </x-button>
        <?= UI::button('Ver el panel de ejemplo', ['href' => '/panel', 'size' => 'lg']) ?>
        <?= UI::button('Documentación', ['href' => 'https://seip25.github.io/LilaPHP/', 'variant' => 'secondary', 'size' => 'lg', 'external' => true]) ?>
    </div>
</section>

<section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
    <?php foreach ($features as $f): ?>
        <?= component('feature', $f) ?>
    <?php endforeach; ?>
</section>

<section class="mt-16">
    <h2 class="mb-4 text-xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Componentes desde PHP</h2>
    <?= UI::carousel([
        '<div class="grid h-44 place-items-center rounded-xl border border-zinc-200 bg-zinc-50/70 px-6 text-center dark:border-zinc-800 dark:bg-zinc-900/50"><div><p class="font-mono text-lg font-semibold text-zinc-950 dark:text-zinc-50">UI::carousel()</p><p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Deslizamiento nativo con snap y autoplay</p></div></div>',
        '<div class="grid h-44 place-items-center rounded-xl border border-zinc-200 bg-zinc-50/70 px-6 text-center dark:border-zinc-800 dark:bg-zinc-900/50"><div><p class="font-mono text-lg font-semibold text-zinc-950 dark:text-zinc-50">UI::datatable()</p><p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Búsqueda, paginación y tarjetas en móvil</p></div></div>',
        '<div class="grid h-44 place-items-center rounded-xl border border-zinc-200 bg-zinc-50/70 px-6 text-center dark:border-zinc-800 dark:bg-zinc-900/50"><div><p class="font-mono text-lg font-semibold text-zinc-950 dark:text-zinc-50">UI::form() + action()</p><p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Validación en el servidor sin recargar</p></div></div>',
    ], ['autoplay' => true, 'interval' => 3000]) ?>
</section>

<section class="mx-auto mt-16 max-w-xl">
    <?= UI::card('Contacto', function () { ?>
        <p class="mb-4">Este formulario se envía sin recargar, valida en el servidor y marca los campos con error. Sin
            JavaScript también funciona.</p>
        <?= UI::form(['action' => 'contacto', 'reset' => true, 'loading' => 'Enviando...'], function () { ?>
            <?= UI::input('nombre', 'Nombre', ['required' => true, 'autocomplete' => 'name']) ?>
            <?= UI::input('email', 'Email', ['type' => 'email', 'required' => true, 'autocomplete' => 'email']) ?>
            <?= UI::textarea('mensaje', 'Mensaje', ['required' => true]) ?>
            <?= UI::button('Enviar', ['type' => 'submit']) ?>
        <?php }) ?>
    <?php }) ?>
</section>
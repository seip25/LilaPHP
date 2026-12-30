<?php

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

$slides = [
    '<div class="empty-state grid h-44 place-items-center"><div><p class="font-mono text-lg font-semibold">&lt;x-carousel /&gt;</p><p class="mt-1 text-xs muted">Deslizamiento nativo con snap y autoplay</p></div></div>',
    '<div class="empty-state grid h-44 place-items-center"><div><p class="font-mono text-lg font-semibold">&lt;x-datatable /&gt;</p><p class="mt-1 text-xs muted">Búsqueda, paginación y tarjetas en móvil</p></div></div>',
    '<div class="empty-state grid h-44 place-items-center"><div><p class="font-mono text-lg font-semibold">&lt;x-form&gt; + action()</p><p class="mt-1 text-xs muted">Validación en el servidor sin recargar</p></div></div>',
];
?>
<section class="hero">
    <span class="hero-badge">
        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>
        PHP 8.3+ · sin build · sin Docker
    </span>
    <h1 class="hero-title">
        Apps web en PHP que se sienten <span class="gradient-text">como una SPA</span>
    </h1>
    <p class="hero-lead">
        Escribí el 90% en PHP. Bluebird se encarga de la navegación sin recarga, formularios, toasts, tablas y modales.
    </p>
    <div class="hero-actions">
        <x-button href="/panel" size="lg" variant="primary">Ver el panel de ejemplo</x-button>
        <x-button href="https://seip25.github.io/LilaPHP/" variant="outline" size="lg" external>Documentación</x-button>
    </div>
</section>

<section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
    <?php foreach ($features as $f): ?>
        <x-feature :icon="$f['icon']" :title="$f['title']" :text="$f['text']" />
    <?php endforeach; ?>
</section>

<section class="mt-16">
    <h2 class="mb-4 page-title">Componentes desde PHP</h2>
    <x-carousel :items="$slides" autoplay :interval="3000" />
</section>

<section class="mx-auto mt-16 max-w-xl">
    <x-card title="Contacto">
        <p class="mb-4">Este formulario se envía sin recargar, valida en el servidor y marca los campos con error. Sin
            JavaScript también funciona.</p>
        <x-form action="contacto" reset loading="Enviando...">
            <x-input name="nombre" label="Nombre" autocomplete="name" required />
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-textarea name="mensaje" label="Mensaje" required />
            <x-button type="submit">Enviar</x-button>
        </x-form>
    </x-card>
</section>
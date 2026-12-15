<?php
/**
 * Admin panel layout: sidebar + topbar. The <aside> inside <main> turns into a mobile
 * drawer automatically (bluebird-client.js) on small screens.
 */
$user = \Core\Auth::user();
$links = [
    '/panel' => 'Dashboard',
    '/panel/notas' => 'Notas',
];
?>
<!DOCTYPE html>
<html lang="<?= e(config('APP_LANG', 'es')) ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#09090b">
    <?= $head ?>
    <link rel="icon" href="<?= asset('/favicon.ico') ?>">
    <script>
        try {
            const t = localStorage.getItem('bluebird-theme');
            if (t) {
                document.documentElement.classList.toggle('dark', t === 'dark');
                document.documentElement.dataset.theme = t;
                const m = document.querySelector('meta[name="theme-color"]');
                if (m) m.setAttribute('content', t === 'dark' ? '#09090b' : '#ffffff');
            }
        } catch (e) {}
    </script>
    <?= \Core\View::tailwind() ?>
</head>
<body <?= $bodyAttrs ?> class="app-body">
    <header class="app-header">
        <nav class="flex h-14 items-center gap-3 px-4">
            <a href="/panel" data-no-active class="app-brand">
                <img src="<?= asset('/images/lila.png') ?>" alt="" width="24" height="24"> <?= e(config('APP_NAME')) ?>
            </a>
            <div class="ml-auto flex items-center gap-2 text-sm">
                <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Tema">◐</button>
                <span class="hidden opacity-85 sm:inline"><?= e($user['name'] ?? '') ?></span>
                <a href="/logout" data-no-prefetch data-no-router data-no-active class="app-nav-btn text-sm">Salir</a>
            </div>
        </nav>
    </header>

    <main class="flex">
        <aside data-auto-drawer class="app-sidebar sticky top-14 hidden h-[calc(100vh-3.5rem)] w-60 shrink-0 flex-col gap-1 p-3 md:flex">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>" data-exact="<?= $href === '/panel' ? 'true' : 'false' ?>"
                   class="app-nav-link <?= is_active($href, $href === '/panel') ? 'is-active' : '' ?>"
                   <?= is_active($href, $href === '/panel') ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </aside>

        <section class="min-w-0 flex-1 p-4 sm:p-8">
            <?= $outlet ?>
        </section>
    </main>

    <script src="<?= asset('/js/bluebird-client.js') ?>" data-persist="true"></script>
</body>
</html>

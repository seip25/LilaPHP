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
    <?= $head ?>
    <link rel="icon" href="<?= asset('/favicon.ico') ?>">
    <script>
        try { const t = localStorage.getItem('bluebird-theme'); if (t) { document.documentElement.classList.toggle('dark', t === 'dark'); document.documentElement.dataset.theme = t; } } catch (e) {}
    </script>
    <?= \Core\View::tailwind() ?>
</head>
<body <?= $bodyAttrs ?> class="min-h-screen bg-slate-100 text-slate-800 antialiased dark:bg-[#0b1020] dark:text-slate-200">
    <header class="sticky top-0 z-30 border-b border-slate-200 bg-white/80 backdrop-blur dark:border-slate-800 dark:bg-slate-950/70">
        <nav class="flex h-14 items-center gap-3 px-4">
            <a href="/panel" class="flex items-center gap-2 font-semibold">
                <img src="<?= asset('/images/lila.png') ?>" alt="" width="24" height="24"> <?= e(config('APP_NAME')) ?>
            </a>
            <div class="ml-auto flex items-center gap-2 text-sm">
                <button type="button" data-toggle="theme" class="rounded-lg p-2 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="Tema">◐</button>
                <span class="hidden text-slate-500 sm:inline"><?= e($user['name'] ?? '') ?></span>
                <a href="/logout" data-no-prefetch data-no-router class="rounded-lg px-3 py-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800">Salir</a>
            </div>
        </nav>
    </header>

    <main class="flex">
        <aside class="sticky top-14 hidden h-[calc(100vh-3.5rem)] w-60 shrink-0 flex-col gap-1 border-r border-slate-200 p-3 md:flex dark:border-slate-800">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>" data-exact="<?= $href === '/panel' ? 'true' : 'false' ?>"
                   class="rounded-lg px-3 py-2 text-sm <?= is_active($href, $href === '/panel') ? 'bg-sky-500/15 text-sky-400 border border-sky-500/30 font-semibold' : 'text-slate-400' ?> hover:bg-slate-200/60 dark:hover:bg-slate-800/60"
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

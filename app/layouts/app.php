<?php
/**
 * Public layout (landing, about, login...).
 *
 * Required pieces: `$head` inside <head>, `$bodyAttrs` on <body> and `$outlet` where the page goes.
 * Everything outside the outlet (header, footer, scripts) stays mounted during SPA navigation.
 */
?>
<!DOCTYPE html>
<html lang="<?= e(config('APP_LANG', 'es')) ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0b1020">
    <?= $head ?>
    <link rel="icon" href="<?= asset('/favicon.ico') ?>">
    <link rel="manifest" href="/manifest.json">
    <script>
        try { const t = localStorage.getItem('bluebird-theme'); if (t) { document.documentElement.classList.toggle('dark', t === 'dark'); document.documentElement.dataset.theme = t; } } catch (e) {}
    </script>
    <?= \Core\View::tailwind() ?>
</head>
<body <?= $bodyAttrs ?> class="min-h-screen bg-slate-50 text-slate-800 antialiased dark:bg-[#0b1020] dark:text-slate-200">
    <?= component('header') ?>

    <main class="mx-auto w-full max-w-6xl px-4 py-10 sm:px-6">
        <?= $outlet ?>
    </main>

    <?= component('footer') ?>

    <script src="<?= asset('/js/bluebird-client.js') ?>" data-persist="true"></script>
</body>
</html>

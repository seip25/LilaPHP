<?php
$links = ['/' => 'Inicio', '/about' => 'Nosotros'];
$user = \Core\Auth::user();
?>
<header class="sticky top-0 z-30 border-b border-slate-200/70 bg-white/80 backdrop-blur dark:border-slate-800/70 dark:bg-[#0b1020]/80">
    <nav class="mx-auto flex h-16 max-w-6xl items-center gap-6 px-4 sm:px-6">
        <a href="/" class="flex items-center gap-2 font-semibold text-slate-900 dark:text-white" data-bb-link>
            <img src="<?= asset('/images/lila.png') ?>" alt="LilaPHP" width="28" height="28">
            <?= e(config('APP_NAME', 'LilaPHP')) ?>
        </a>
        <div class="hidden items-center gap-1 text-sm sm:flex">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>" class="rounded-lg px-3 py-1.5 text-slate-400 hover:text-slate-900 dark:hover:text-white"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="ml-auto flex items-center gap-2">
            <button type="button" data-toggle="theme" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="Cambiar tema">◐</button>
            <?php if ($user): ?>
                <?= \Core\UI::button('Panel', ['href' => '/panel', 'size' => 'sm']) ?>
            <?php else: ?>
                <?= \Core\UI::button('Ingresar', ['href' => '/login', 'variant' => 'ghost', 'size' => 'sm']) ?>
                <?= \Core\UI::button('Crear cuenta', ['href' => '/register', 'size' => 'sm']) ?>
            <?php endif; ?>
        </div>
    </nav>
</header>

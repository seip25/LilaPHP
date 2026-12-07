<?php
$links = ['/' => 'Inicio', '/about' => 'Nosotros'];
$user = \Core\Auth::user();
?>
<header class="sticky top-0 z-30 border-b border-zinc-200/80 bg-white/80 backdrop-blur dark:border-zinc-800/80 dark:bg-zinc-950/80">
    <nav class="mx-auto flex h-14 max-w-6xl items-center gap-6 px-4 sm:px-6">
        <a href="/" data-no-active class="flex items-center gap-2 font-semibold tracking-tight text-zinc-950 dark:text-zinc-50" data-bb-link>
            <img src="<?= asset('/images/lila.png') ?>" alt="LilaPHP" width="24" height="24">
            <?= e(config('APP_NAME', 'LilaPHP')) ?>
        </a>
        <div class="hidden items-center gap-1 text-sm sm:flex">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>" class="rounded-md px-3 py-1.5 transition-colors <?= is_active($href, $href === '/') ? 'bg-zinc-100 text-zinc-950 font-medium dark:bg-zinc-800/80 dark:text-zinc-50' : 'text-zinc-500 dark:text-zinc-400' ?> hover:text-zinc-950 dark:hover:text-zinc-50"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="ml-auto flex items-center gap-2">
            <button type="button" data-toggle="theme" class="rounded-md p-2 text-zinc-500 hover:bg-zinc-100 hover:text-zinc-950 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-50 transition-colors cursor-pointer" aria-label="Cambiar tema">◐</button>
            <?php if ($user): ?>
                <?= \Core\UI::button('Panel', ['href' => '/panel', 'size' => 'sm']) ?>
            <?php else: ?>
                <?= \Core\UI::button('Ingresar', ['href' => '/login', 'variant' => 'ghost', 'size' => 'sm']) ?>
                <?= \Core\UI::button('Crear cuenta', ['href' => '/register', 'size' => 'sm']) ?>
            <?php endif; ?>
        </div>
    </nav>
</header>

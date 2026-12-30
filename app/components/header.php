<?php
$links = ['/' => 'Inicio', '/about' => 'Nosotros'];
$user = \Core\Auth::user();
?>
<header class="app-header">
    <nav class="mx-auto flex h-14 max-w-6xl items-center gap-6 px-4 sm:px-6">
        <a href="/" data-no-active class="app-brand" data-bb-link>
            <img src="<?= asset('/images/lila.png') ?>" alt="" width="24" height="24">
            <?= e(config('APP_NAME', 'LilaPHP')) ?>
        </a>
        <div class="hidden items-center gap-5 text-sm sm:flex">
            <?php foreach ($links as $href => $label): ?>
                <a href="<?= e($href) ?>" class="app-header-link <?= is_active($href, $href === '/') ? 'is-active' : '' ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="ml-auto flex items-center gap-2">
            <div class="hidden md:block"><x-theme-switch /></div>
            <button type="button" data-toggle="theme" class="app-nav-btn" aria-label="Cambiar entre claro y oscuro">◐</button>
            <?php if ($user): ?>
                <x-button href="/panel" size="sm">Panel</x-button>
            <?php else: ?>
                <x-button href="/login" variant="ghost" size="sm">Ingresar</x-button>
                <x-button href="/register" size="sm">Crear cuenta</x-button>
            <?php endif; ?>
        </div>
    </nav>
</header>

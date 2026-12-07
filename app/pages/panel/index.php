<?php

use Core\Auth;
use Core\UI;
use Models\Note;

page([
    'title' => 'Dashboard',
    'layout' => 'admin',
    'middleware' => [Middleware\Auth::class],
]);

$user = Auth::user();
$notes = Note::ofUser(Auth::id());
$done = count(array_filter($notes, static fn ($n) => (bool) $n->done));
?>
<h1 class="text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Hola, <?= e($user['name'] ?? '') ?> 👋</h1>
<p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Este panel es 100% PHP: navegá entre secciones y mirá cómo solo cambia el contenido.</p>

<div class="mt-6 grid gap-4 sm:grid-cols-3">
    <?= UI::stat('Notas', count($notes)) ?>
    <?= UI::stat('Completadas', $done, 'del total') ?>
    <?= UI::stat('Pendientes', count($notes) - $done) ?>
</div>

<div class="mt-8">
    <?= UI::card('Accesos rápidos', function () { ?>
        <div class="flex flex-wrap gap-2">
            <?= UI::button('Ver notas', ['href' => '/panel/notas']) ?>
            <?= UI::button('Inicio público', ['href' => '/', 'variant' => 'secondary']) ?>
        </div>
    <?php }) ?>
</div>

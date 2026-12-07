<?php
/** Generic error page (403, 405, 419, 429, 500...). @var int $status @var string $message */
?>
<div class="py-20 text-center">
    <p class="text-7xl font-bold tracking-tight text-rose-600 dark:text-rose-400"><?= (int) $status ?></p>
    <h1 class="mt-4 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50"><?= e(\Core\View::statusText($status)) ?></h1>
    <p class="mt-2 text-zinc-500 dark:text-zinc-400"><?= e($message) ?></p>
    <a href="/" class="mt-8 inline-flex items-center rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-zinc-50 shadow-xs hover:bg-zinc-900/90 dark:bg-zinc-50 dark:text-zinc-900 dark:hover:bg-zinc-50/90 transition-colors">Volver al inicio</a>
</div>

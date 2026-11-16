<?php
/** Generic error page (403, 405, 419, 429, 500...). @var int $status @var string $message */
?>
<div class="py-20 text-center">
    <p class="text-7xl font-bold text-red-400"><?= (int) $status ?></p>
    <h1 class="mt-4 text-2xl font-semibold text-slate-900 dark:text-white"><?= e(\Core\View::statusText($status)) ?></h1>
    <p class="mt-2 text-slate-500"><?= e($message) ?></p>
    <a href="/" class="mt-8 inline-block rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-500">Volver al inicio</a>
</div>

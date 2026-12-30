<?php
/** Generic error page (403, 405, 419, 429, 500...). @var int $status @var string $message */
?>
<div class="py-20 text-center">
    <p class="text-7xl font-bold tracking-tight text-rose-600 dark:text-rose-400"><?= (int) $status ?></p>
    <h1 class="mt-4 page-title"><?= e(\Core\View::statusText($status)) ?></h1>
    <p class="mt-2 muted"><?= e($message) ?></p>
    <a href="/" class="btn btn-md btn-primary mt-8">Volver al inicio</a>
</div>

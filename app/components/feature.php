<?php
/**
 * Example component: component('feature', ['icon' => '⚡', 'title' => '...', 'text' => '...'])
 *
 * @var string $icon
 * @var string $title
 * @var string $text
 */
?>
<div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs transition-colors hover:border-zinc-300 dark:border-zinc-800 dark:bg-zinc-950 dark:hover:border-zinc-700">
    <div class="mb-3 text-xl"><?= e($icon ?? '✨') ?></div>
    <h3 class="mb-1.5 font-semibold tracking-tight text-zinc-950 dark:text-zinc-50"><?= e($title ?? '') ?></h3>
    <p class="text-sm leading-relaxed text-zinc-500 dark:text-zinc-400"><?= e($text ?? '') ?></p>
    <?= $slot ?>
</div>

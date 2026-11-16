<?php
/**
 * Example component: component('feature', ['icon' => '⚡', 'title' => '...', 'text' => '...'])
 *
 * @var string $icon
 * @var string $title
 * @var string $text
 */
?>
<div class="rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900/60">
    <div class="mb-3 text-2xl"><?= e($icon ?? '✨') ?></div>
    <h3 class="mb-1 font-semibold text-slate-900 dark:text-white"><?= e($title ?? '') ?></h3>
    <p class="text-sm text-slate-500 dark:text-slate-400"><?= e($text ?? '') ?></p>
    <?= $slot ?>
</div>

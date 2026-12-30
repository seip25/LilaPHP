<?php
/**
 * Example component: component('feature', ['icon' => '⚡', 'title' => '...', 'text' => '...'])
 *
 * @var string $icon
 * @var string $title
 * @var string $text
 */
?>
<div class="card">
    <div class="mb-3 text-xl"><?= e($icon ?? '✨') ?></div>
    <h3 class="card-title"><?= e($title ?? '') ?></h3>
    <p class="text-sm leading-relaxed muted"><?= e($text ?? '') ?></p>
    <?= $slot ?>
</div>

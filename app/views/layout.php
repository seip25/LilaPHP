<!DOCTYPE html>
<html lang="en" data-theme="dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= \Core\View::escape($title ?? 'LilaPHP') ?></title>
    <?php if (!empty($description)): ?>
        <meta name="description" content="<?= \Core\View::escape($description) ?>">
    <?php endif; ?>
    <?php if (!empty($keywords)): ?>
        <meta name="keywords" content="<?= \Core\View::escape($keywords) ?>">
    <?php endif; ?>
    <?php if (!empty($canonical)): ?>
        <link rel="canonical" href="<?= \Core\View::escape($canonical) ?>">
    <?php endif; ?>
    <?php if (!empty($manifest)): ?>
        <link rel="manifest" href="<?= \Core\View::escape($manifest) ?>">
    <?php endif; ?>
    <?= $csrf_meta ?? '' ?>
    <link rel="icon" href="<?= \Core\View::asset('/favicon.ico') ?>" type="image/x-icon">
    <link rel="stylesheet" href="<?= \Core\View::asset('/css/bluebird.css') ?>">
    <?php if (!empty($jsonLD)): ?>
        <script type="application/ld+json">
            <?= is_array($jsonLD) ? json_encode($jsonLD, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $jsonLD ?>
        </script>
    <?php endif; ?>
</head>

<body>
    <?= Core\View::partial('header') ?>


    <main class="container mt-8">
        <?= Core\View::partial('aside') ?>
        <div>
            <?= $content ?? '' ?>
        </div>

    </main>

    <?= \Core\View::partial('footer') ?>

    <script src="<?= \Core\View::asset('/js/bluebird.js') ?>"></script>
</body>

</html>
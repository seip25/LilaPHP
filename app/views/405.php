<?php

declare(strict_types=1);

use Core\View;

$method = View::escape($method ?? ($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'));
$allowed = isset($allowed) && is_array($allowed) ? View::escape(implode(', ', $allowed)) : 'GET';
?>
<div class="text-center py-8">
    <h1 class="display-3 font-bold text-error mb-4">405</h1>
    <h2 class="mb-4">Method Not Allowed</h2>
    <p class="lead mx-auto mb-4">
        HTTP method <code><?= $method ?></code> is not permitted for this route.
    </p>
    <p class="text-muted mb-8">
        Allowed HTTP methods: <code><?= $allowed ?></code>
    </p>
    <a href="/" class="btn btn-secondary">Return to Home</a>
</div>

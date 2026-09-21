<?php

declare(strict_types=1);

use Core\View;

$uri = View::escape($uri ?? ($_SERVER['REQUEST_URI'] ?? '/'));
?>
<div class="text-center py-8">
    <h1 class="display-3 font-bold text-blue mb-4">404</h1>
    <h2 class="mb-4">Page Not Found</h2>
    <p class="lead mx-auto mb-8">
        The requested path <code><?= $uri ?></code> does not exist on this server.
    </p>
    <a href="/" class="btn btn-primary">Return to Home</a>
</div>

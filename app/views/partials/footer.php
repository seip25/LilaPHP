<?php

declare(strict_types=1);

use Core\View;

$year = date('Y');

echo View::html(function () use ($year) {
    return <<<HTML
<footer>
    <p class="text-muted text-center">
         LilaPHP &copy; {$year} &middot;
         High-Performance Zero-Dependency PHP 8.4 Framework &middot; 
         Styled with Bluebird CSS
    </p>
</footer>
HTML;
});

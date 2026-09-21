<?php

declare(strict_types=1);

use Core\View;

$logo = View::asset('/images/lila.png');

echo View::html(function () use ($logo) {
    return <<<HTML
<header>
    <nav>
        
                <a href="/" class="flex items-center gap-2 font-bold text-primary">
                <img src="{$logo}" alt="LilaPHP Logo" width="28" height="28" onerror="this.classList.add('hidden')" />
               
            </a>
    
    </nav>
</header>
HTML;
});

<?php

use Core\View;

echo View::html(function () {
    return <<<HTML
    <aside >
        <h4>Menu</h4>
        <a href="/">Home</a>
        <a href="/about">About</a>
        <a href="/api" target="_blank">REST API</a>
        <a href="https://seip25.github.io/LilaPHP/" target="_blank">Docs</a>
    </aside>

HTML;
});

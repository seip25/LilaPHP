<?php

declare(strict_types=1);

use Core\View;

$title = View::escape($title ?? 'About LilaPHP');
$csrfField = $csrf_input ?? '';

echo View::html(function () use ($title, $csrfField) {
    return <<<HTML
<div class="py-6">
    <div class="mb-6">
        <a href="/" class="text-blue">&larr; Back to Home</a>
    </div>

    <h1 class="display-6 font-bold mb-4">
        {$title}
    </h1>

    <p class="lead text-muted mb-8">
        LilaPHP is engineered for microsecond-level response times, zero external runtime dependencies, and maximum developer ergonomics.
    </p>

   <div class="grid">
     <div class="card mb-8">
        <h2 class="card-title text-blue mb-4">Core Architecture Principles</h2>
        <ul class="card-body docs-list">
            <li><strong>Decoupled Web &amp; API:</strong> Static assets served at line speed from <code>public/</code>, view routes in <code>app/routes/</code>, and JSON REST routes in <code>app/routes/api/</code>.</li>
            <li><strong>Auto 405 Method Handling:</strong> When an endpoint does not match the HTTP verb, a standardized 405 Method Not Allowed is emitted automatically.</li>
            <li><strong>Tiered Caching:</strong> Multi-layer caching hierarchy prioritizing APCu RAM, Redis cluster, and persistent file caching.</li>
            <li><strong>CSRF &amp; Security:</strong> Built-in AES-256 encryption, rate limiting, and automatic CSRF tokens passed to view scopes.</li>
            <li><strong>Zero Bloat:</strong> Full functionality with native PHP 8.4+ standard library constructs.</li>
        </ul>
    </div>

     
</div>
</div>
HTML;
});

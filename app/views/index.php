<?php

declare(strict_types=1);

use Core\View;

$appName = View::escape($app_name ?? 'LilaPHP');
$appEnv = View::escape($app_env ?? 'production');
$csrfField = $csrf_input ?? '';

echo View::html(function () use ($appName, $appEnv, $csrfField) {
    return <<<HTML
<div class="text-center py-8">
    <h1 class="text-4xl font-bold text-gradient mb-4">
        {$appName}
    </h1>
    <p class="text-muted mx-auto mb-8">
        Ultra-fast PHP 8.4 Full-Stack Framework with zero external dependencies, native tiered caching, and Bluebird CSS.
    </p>

    <div class="flex justify-center flex-wrap mb-8">
        <a href="/about" class="btn btn-primary">Learn About LilaPHP</a>
        <a href="/api/health" target="_blank" class="btn btn-secondary">System Health JSON</a>
    </div>

    <div class="grid cols-3 text-left">
        <div class="card">
            <h3 class="card-title text-blue">Native View Engine</h3>
            <p class="card-body m-0">
                Full layout support, reusable partials, heredoc components, and tiered caching across APCu, Redis, and disk storage.
            </p>
        </div>

        <div class="card">
            <h3 class="card-title text-blue">Unified REST &amp; Web Routing</h3>
            <p class="card-body m-0">
                Automatic 405 Method Not Allowed handling, parameter resolution, and instant REST APIs in <code>app/routes/api/</code>.
            </p>
        </div>

        <div class="card">
            <h3 class="card-title text-blue">Multi-Driver Database</h3>
            <p class="card-body m-0">
                Seamless switching between MySQL and standalone WAL SQLite for lightweight microservices, desktop, and mobile bundles.
            </p>
        </div>
    </div>

    <form method="POST" action="/api/users" class="hidden">
        {$csrfField}
    </form>
</div>
HTML;
});

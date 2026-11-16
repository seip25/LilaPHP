<?php

declare(strict_types=1);

/**
 * Fallback entry point for hosts whose document root is the project folder
 * (shared hosting with Apache). Prefer pointing the web server to public/.
 */

require __DIR__ . '/public/index.php';

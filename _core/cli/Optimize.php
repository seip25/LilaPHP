<?php

declare(strict_types=1);

namespace Cli;

use Core\Cache;
use Core\Config;

/**
 * `php cli.php optimize`          compiles .env, clears caches, resets OPcache.
 * `php cli.php cache:clear [--expired]` clears caches (or only expired file entries).
 */
class Optimize extends Command
{
    public function run(array $args): int
    {
        if ($this->hasFlag($args, 'expired')) {
            $this->success(Cache::prune() . $this->t(' entradas vencidas eliminadas.', ' expired entries removed.'));
            return 0;
        }

        Cache::clear();
        \Core\Template::clearCache();
        $this->success($this->t('Caché limpiada.', 'Cache cleared.'));

        $command = $_SERVER['argv'][1] ?? '';
        if ($command === 'cache:clear') {
            return 0;
        }

        if (Config::cache()) {
            $this->success($this->t('.env compilado en storage/cache/env.php', '.env compiled to storage/cache/env.php'));
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if (Config::$DEBUG) {
            $this->warning($this->t('APP_DEBUG=true: desactivalo en producción.', 'APP_DEBUG=true: disable it in production.'));
        }
        return 0;
    }
}

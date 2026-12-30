<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php routes` — prints the URL map of app/pages and app/routes.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Routes extends Command
{
    /**
     * Runs `php cli.php routes`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php routes
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public function run(array $args): int
    {
        $this->banner($this->t('Mapa de URLs', 'URL map'));
        $trees = [
            ['base' => Config::$DIR_APP . '/pages', 'prefix' => 'app/pages', 'kind' => 'pages', 'label' => "\033[35mPAGE \033[0m"],
            ['base' => Config::$DIR_APP . '/routes', 'prefix' => 'app/routes', 'kind' => 'routes', 'label' => "\033[36mROUTE\033[0m"],
        ];
        if (is_dir(Config::$DIR_PROJECT . '/desktop')) {
            $trees[] = ['base' => Config::$DIR_PROJECT . '/desktop/pages', 'prefix' => 'desktop/pages', 'kind' => 'pages', 'label' => "\033[33mDSK-P\033[0m"];
            $trees[] = ['base' => Config::$DIR_PROJECT . '/desktop/routes', 'prefix' => 'desktop/routes', 'kind' => 'routes', 'label' => "\033[33mDSK-R\033[0m"];
        }

        $seen = [];
        $collisions = [];
        foreach ($trees as $tree) {
            $base = $tree['base'];
            if (!is_dir($base)) {
                continue;
            }
            $rows = [];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                if (preg_match('#(^|/)_#', $rel)) {
                    continue;
                }
                $url = '/' . preg_replace(['#(^|/)index\.php$#', '#\.php$#'], ['', ''], $rel);
                $url = preg_replace('#\[\.\.\.(\w+)\]#', '{$1*}', (string) $url);
                $url = preg_replace('#\[(\w+)\]#', '{$1}', (string) $url);
                $url = rtrim((string) $url, '/') ?: '/';
                $methods = $tree['kind'] === 'pages' ? 'GET POST' : $this->methods((string) file_get_contents($file->getPathname()));
                $src = "{$tree['prefix']}/{$rel}";
                $rows[] = [$url, $methods, $src];
                if (str_starts_with($tree['prefix'], 'app/')) {
                    $key = $tree['kind'] . ':' . $url;
                    if (isset($seen[$key])) {
                        $collisions[] = [$url, $seen[$key], $src];
                    } else {
                        $seen[$key] = $src;
                    }
                }
            }
            usort($rows, static fn ($a, $b) => strcmp($a[0], $b[0]));
            foreach ($rows as [$url, $methods, $file]) {
                printf("  %s  %-34s \033[2m%-16s %s\033[0m\n", $tree['label'], $url, $methods, $file);
            }
        }
        if ($collisions !== []) {
            echo PHP_EOL;
            foreach ($collisions as [$url, $first, $second]) {
                $this->warning($this->t(
                    "Colisión de ruta {$url}: {$first} y {$second} (el archivo plano tiene prioridad).",
                    "Route collision on {$url}: {$first} and {$second} (flat file wins)."
                ));
            }
        }
        echo PHP_EOL;
        return 0;
    }

    /**
     * Verbs declared in a route file.
     *
     * @param string $code
     * @return string
     */
    private function methods(string $code): string
    {
        preg_match_all('/Request::(GET|POST|PUT|PATCH|DELETE|OPTIONS|HEAD|any|match)\s*\(/i', $code, $m);
        $list = array_unique(array_map('strtoupper', $m[1]));
        return $list ? implode(' ', $list) : '*';
    }
}

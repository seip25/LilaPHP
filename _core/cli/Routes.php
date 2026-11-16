<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php routes` — prints the URL map of app/pages and app/routes.
 */
class Routes extends Command
{
    public function run(array $args): int
    {
        $this->banner($this->t('Mapa de URLs', 'URL map'));
        foreach (['pages' => "\033[35mPAGE \033[0m", 'routes' => "\033[36mROUTE\033[0m"] as $tree => $label) {
            $base = Config::$DIR_APP . '/' . $tree;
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
                $url = preg_replace('#\[\.\.\.(\w+)\]#', '{$1*}', $url);
                $url = preg_replace('#\[(\w+)\]#', '{$1}', (string) $url);
                $methods = $tree === 'pages' ? 'GET POST' : $this->methods((string) file_get_contents($file->getPathname()));
                $rows[] = [rtrim((string) $url, '/') ?: '/', $methods, "app/{$tree}/{$rel}"];
            }
            usort($rows, static fn ($a, $b) => strcmp($a[0], $b[0]));
            foreach ($rows as [$url, $methods, $file]) {
                printf("  %s  %-34s \033[2m%-16s %s\033[0m\n", $label, $url, $methods, $file);
            }
        }
        echo PHP_EOL;
        return 0;
    }

    private function methods(string $code): string
    {
        preg_match_all('/Request::(GET|POST|PUT|PATCH|DELETE|OPTIONS|HEAD|any|match)\s*\(/i', $code, $m);
        $list = array_unique(array_map('strtoupper', $m[1]));
        return $list ? implode(' ', $list) : '*';
    }
}

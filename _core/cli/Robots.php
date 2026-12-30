<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php robots` — writes public/robots.txt (blocks /api and protected sections).
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#produccion
 */
class Robots extends Command
{
    /**
     * Runs `php cli.php robots`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php robots
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public function run(array $args): int
    {
        $disallow = ['/api/', '/_lila/'];
        foreach (glob(Config::$DIR_APP . '/pages/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $index = $dir . '/index.php';
            if (is_file($index) && preg_match("/'middleware'|noindex|'layout'\s*=>\s*'admin'/", (string) file_get_contents($index))) {
                $disallow[] = '/' . basename($dir) . '/';
            }
        }

        $txt = "User-agent: *\n";
        foreach (array_unique($disallow) as $path) {
            $txt .= "Disallow: {$path}\n";
        }
        $txt .= "\nSitemap: " . rtrim(Config::$APP_URL, '/') . "/sitemap.xml\n";

        file_put_contents(Config::$DIR_PUBLIC . '/robots.txt', $txt);
        $this->success('public/robots.txt');
        echo $txt;
        return 0;
    }
}

<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php sitemap` — builds public/sitemap.xml from app/pages.
 *
 * Skipped automatically: private files (`_404.php`), dynamic pages (`[id].php`) and pages that
 * declare `'robots' => 'noindex'`, `middleware` or the admin layout.
 * Dynamic URLs: create `app/sitemap.php` returning an array of paths, e.g.
 *   return array_map(fn ($p) => '/blog/' . $p['slug'], DB::fetchAll('SELECT slug FROM posts'));
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#produccion
 */
class Sitemap extends Command
{
    /**
     * Runs `php cli.php sitemap`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php sitemap
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public function run(array $args): int
    {
        $base = rtrim(Config::$APP_URL, '/');
        $paths = [];

        foreach (self::publicPages() as $path) {
            $paths[$path] = true;
        }

        $extra = Config::$DIR_APP . '/sitemap.php';
        if (is_file($extra)) {
            foreach ((array) (require $extra) as $path) {
                $paths['/' . ltrim((string) $path, '/')] = true;
            }
        }

        $date = date('Y-m-d');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (array_keys($paths) as $path) {
            $loc = htmlspecialchars($base . ($path === '/' ? '/' : $path), ENT_XML1, 'UTF-8');
            $priority = $path === '/' ? '1.0' : '0.8';
            $xml .= "  <url><loc>{$loc}</loc><lastmod>{$date}</lastmod><priority>{$priority}</priority></url>\n";
        }
        $xml .= "</urlset>\n";

        file_put_contents(Config::$DIR_PUBLIC . '/sitemap.xml', $xml);
        $this->success(count($paths) . ' URLs → public/sitemap.xml');
        return 0;
    }

    /**
     * Indexable static page paths.
     *
     * @return array<int, string>
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public static function publicPages(): array
    {
        $dir = Config::$DIR_APP . '/pages';
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            if ($file->getExtension() !== 'php' || preg_match('#(^|/)(_|\[)#', $rel)) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match("/noindex|'middleware'|\"middleware\"|'layout'\s*=>\s*'admin'/", $code)) {
                continue;
            }
            $path = '/' . preg_replace(['#(^|/)index\.php$#', '#\.php$#'], ['', ''], $rel);
            $out[] = rtrim((string) $path, '/') ?: '/';
        }
        sort($out);
        return $out;
    }
}

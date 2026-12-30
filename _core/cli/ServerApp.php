<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * What deploy:setup, deploy:update and deploy:status|restart|remove need to know about the app installed on this server.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
 */
trait ServerApp
{
    /**
     * The PHP-FPM pool file of this app, if any.
     *
     * @param string $service SERVICE_NAME of the app.
     * @return array{file: string, version: string, user: string}|null
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
     */
    protected function fpmPool(string $service): ?array
    {
        foreach (glob("/etc/php/*/fpm/pool.d/{$service}.conf") ?: [] as $file) {
            preg_match('/^user\s*=\s*(\S+)/m', (string) @file_get_contents($file), $m);
            return ['file' => $file, 'version' => basename(dirname($file, 3)), 'user' => $m[1] ?? 'www-data'];
        }
        return null;
    }

    /**
     * Domain of APP_URL.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
     */
    protected function domain(): string
    {
        return strtolower((string) parse_url(Config::$APP_URL, PHP_URL_HOST));
    }

    /**
     * Whether the installed Nginx site of this domain listens on 443.
     *
     * @param string $domain Domain of the app.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
     */
    protected function siteHasHttps(string $domain): bool
    {
        foreach (["/etc/nginx/sites-enabled/{$domain}.conf", "/etc/nginx/conf.d/{$domain}.conf"] as $file) {
            if (preg_match('/^[^#\n]*listen[^;\n]*443/m', (string) @file_get_contents($file)) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * FPM apps have no port of their own: ping through the local Nginx. The scheme must be the one this site
     * has: with another one, a different app of the same server would answer.
     *
     * @param string $domain Domain of the app.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#gestionar
     */
    protected function pingNginx(string $domain): bool
    {
        $options = [
            'http' => ['timeout' => 5, 'header' => "Host: {$domain}\r\n", 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['peer_name' => $domain, 'verify_peer' => false, 'verify_peer_name' => false],
        ];
        $scheme = $this->siteHasHttps($domain) ? 'https' : 'http';
        for ($i = 0; $i < 6; $i++) {
            $res = @file_get_contents("{$scheme}://127.0.0.1/_lila/ping", false, stream_context_create($options));
            if (is_string($res) && str_contains($res, '"ok"')) {
                $this->success($this->t("La app responde vía Nginx ({$scheme}://{$domain})", "The app answers through Nginx ({$scheme}://{$domain})"));
                return true;
            }
            usleep(400000);
        }
        $this->error($this->t("La app no responde vía Nginx ({$domain})", "The app is not answering through Nginx ({$domain})"));
        return false;
    }
}

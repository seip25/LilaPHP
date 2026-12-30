<?php

declare(strict_types=1);

namespace Cli;

use Core\Ws;

/**
 * `php cli.php ws:serve [port]`: WebSocket server of the app (Core\Ws).
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#segundo-plano
 */
class WsServe extends Command
{
    /**
     * Executes the WebSocket server.
     *
     * @param array $args Command arguments (optional port number)
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php ws:serve
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#segundo-plano
     */
    public function run(array $args): int
    {
        $port = isset($args[0]) && is_numeric($args[0]) ? (int) $args[0] : Ws::port();
        $this->banner('ws:serve');
        $this->info($this->t("WebSocket en 127.0.0.1:{$port} (Ctrl+C para cortar)", "WebSocket on 127.0.0.1:{$port} (Ctrl+C to stop)"));
        Ws::serve($port);
        return 0;
    }
}

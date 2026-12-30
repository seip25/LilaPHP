<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;
use Core\Task;

/**
 * `php cli.php task:work [--max=N]`   Processes queued jobs (QUEUE_DRIVER=database|redis).
 * `php cli.php task:run <job> [json]` Runs one job immediately.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#segundo-plano
 */
class TaskWork extends Command
{
    /**
     * Runs `php cli.php task:work`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php task:work --max=100
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#segundo-plano
     */
    public function run(array $args): int
    {
        if (($args[0] ?? '') !== '' && !str_starts_with($args[0], '--')) {
            $payload = json_decode($args[1] ?? '{}', true);
            $this->info("Running job `{$args[0]}`...");
            return Task::execute($args[0], is_array($payload) ? $payload : []) ? 0 : 1;
        }

        $max = (int) ($this->option($args, 'max') ?? 0);
        $this->banner('LilaPHP task worker');
        $this->info('Driver: ' . Config::$QUEUE_DRIVER . ($max > 0 ? " · max {$max} jobs" : ' · Ctrl+C to stop'));

        $count = Task::work(null, $max);
        $this->success("Processed {$count} jobs.");
        return 0;
    }
}

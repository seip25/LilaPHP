<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php test [filter]`
 *
 * Zero-dependency test runner for `tests/*Test.php`.
 * Each test file returns an associative array `['test name' => fn () => ...]`.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Test extends Command
{
    /**
     * Runs `php cli.php test`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php test auth
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public function run(array $args): int
    {
        self::defineHelpers();

        $filter = isset($args[0]) && !str_starts_with((string) $args[0], '-') ? strtolower((string) $args[0]) : '';
        $dir = Config::$DIR_PROJECT . '/tests';
        $files = glob($dir . '/*Test.php') ?: [];
        sort($files);

        if ($files === []) {
            $this->warning($this->t('No hay tests en tests/*Test.php.', 'No tests found in tests/*Test.php.'));
            return 0;
        }

        $this->banner('LilaPHP Test Runner');

        $passed = 0;
        $failed = 0;
        $start = microtime(true);

        foreach ($files as $file) {
            $suite = basename($file, '.php');
            $cases = require $file;
            if (!is_array($cases)) {
                continue;
            }

            foreach ($cases as $name => $fn) {
                if (!is_callable($fn)) {
                    continue;
                }
                $fullName = "{$suite}::{$name}";
                if ($filter !== '' && !str_contains(strtolower($fullName), $filter)) {
                    continue;
                }

                try {
                    $fn();
                    $passed++;
                    $this->line("  \033[32m✓\033[0m {$fullName}");
                } catch (\Throwable $e) {
                    $failed++;
                    $this->line("  \033[31m✗\033[0m {$fullName}");
                    $this->line("    \033[31m" . $e->getMessage() . "\033[0m (" . basename($e->getFile()) . ':' . $e->getLine() . ')');
                }
            }
        }

        $elapsed = round((microtime(true) - $start) * 1000, 1);
        $this->line();
        if ($failed === 0) {
            $this->success("{$passed} passed ({$elapsed} ms)");
            return 0;
        }

        $this->error("{$passed} passed, {$failed} failed ({$elapsed} ms)");
        return 1;
    }

    /** Loads assert_true(), assert_eq() and the rest. */
    private static function defineHelpers(): void
    {
        if (function_exists('assert_true')) {
            return;
        }

        require_once __DIR__ . '/TestAssertions.php';
    }
}

<?php

declare(strict_types=1);

namespace Core;

/**
 * Daily file logger: `storage/logs/YYYY-MM-DD/{info|warning|error|debug}.log`.
 */
class Logger
{
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        if (Config::$DEBUG) {
            self::write('debug', $message, $context);
        }
    }

    /**
     * Directory holding today's log files.
     */
    public static function dir(?string $date = null): string
    {
        return Config::storage('logs/' . ($date ?? date('Y-m-d')));
    }

    private static function write(string $type, string $message, array $context): void
    {
        $contextStr = $context !== [] ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '';

        if (PHP_SAPI === 'cli' && in_array($type, ['warning', 'error'], true) && !defined('LILA_CLI_QUIET')) {
            fwrite(STDERR, '[' . date('H:i:s') . "] [{$type}] {$message}" . PHP_EOL);
        }

        if (!Config::$LOG_ENABLED) {
            return;
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        @file_put_contents(
            "{$dir}/{$type}.log",
            '[' . date('Y-m-d H:i:s') . "] [{$type}] {$message}{$contextStr}\n",
            FILE_APPEND | LOCK_EX
        );
    }
}

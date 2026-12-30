<?php

declare(strict_types=1);

namespace Core;

/**
 * Daily file logger: `storage/logs/YYYY-MM-DD/{info|warning|error|debug}.log`.
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
 */
class Logger
{
    /**
     * Writes to storage/logs/<date>/info.log.
     *
     * @param string $message What happened.
     * @param array $context Extra data, saved as JSON.
     *
     * @example
     * ```php
     * Logger::info('Factura emitida', ['id' => $id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /**
     * Writes to storage/logs/<date>/warning.log.
     *
     * @param string $message What happened.
     * @param array $context Extra data, saved as JSON.
     *
     * @example
     * ```php
     * Logger::warning('Stock bajo', ['producto' => $id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /**
     * Writes to storage/logs/<date>/error.log.
     *
     * @param string $message What happened.
     * @param array $context Extra data, saved as JSON.
     *
     * @example
     * ```php
     * Logger::error('Falló el pago', ['error' => $e->getMessage()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /**
     * Writes to storage/logs/<date>/debug.log.
     *
     * @param string $message What happened.
     * @param array $context Extra data, saved as JSON.
     *
     * @example
     * ```php
     * Logger::debug('payload', $payload);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
     */
    public static function debug(string $message, array $context = []): void
    {
        if (Config::$DEBUG) {
            self::write('debug', $message, $context);
        }
    }

    /**
     * Directory holding today's log files.
     *
     * @param string|null $date Day (YYYY-MM-DD). Default: today.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#logs-eventos
     */
    public static function dir(?string $date = null): string
    {
        return Config::storage('logs/' . ($date ?? date('Y-m-d')));
    }

    /**
     * Adds one line to the file of the day.
     *
     * @param string $type
     * @param string $message What happened.
     * @param array $context Extra data, saved as JSON.
     */
    private static function write(string $type, string $message, array $context): void
    {
        // One entry per line: a newline in user input must not forge another entry.
        $message = strtr($message, ["\r" => '\r', "\n" => '\n']);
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

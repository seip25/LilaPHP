<?php

declare(strict_types=1);

/**
 * @param bool $condition
 * @param string $message Text.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
function assert_true(bool $condition, string $message = 'Expected condition to be true'): void
{
    if (!$condition) {
        throw new \AssertionError($message);
    }
}

/**
 * @param mixed $expected Expected value.
 * @param mixed $actual Value to check.
 * @param string $message Text.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
function assert_eq(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $exp = var_export($expected, true);
        $act = var_export($actual, true);
        throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected {$exp}, got {$act}");
    }
}

/**
 * @param string $needle
 * @param string $haystack
 * @param string $message Text.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected string to contain `{$needle}`");
    }
}

/**
 * @param mixed $actual Value to check.
 * @param string $message Text.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
function assert_null(mixed $actual, string $message = 'Expected null'): void
{
    if ($actual !== null) {
        throw new \AssertionError($message . ', got ' . var_export($actual, true));
    }
}

/**
 * @param string $exceptionClass
 * @param callable $fn
 * @param string $message Text.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
function assert_throws(string $exceptionClass, callable $fn, string $message = ''): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $exceptionClass) {
            return;
        }
        throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected {$exceptionClass}, got " . get_class($e));
    }
    throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected {$exceptionClass} to be thrown");
}

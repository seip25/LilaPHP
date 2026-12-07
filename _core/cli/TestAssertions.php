<?php

declare(strict_types=1);

function assert_true(bool $condition, string $message = 'Expected condition to be true'): void
{
    if (!$condition) {
        throw new \AssertionError($message);
    }
}

function assert_eq(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $exp = var_export($expected, true);
        $act = var_export($actual, true);
        throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected {$exp}, got {$act}");
    }
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new \AssertionError(($message !== '' ? "{$message}: " : '') . "Expected string to contain `{$needle}`");
    }
}

function assert_null(mixed $actual, string $message = 'Expected null'): void
{
    if ($actual !== null) {
        throw new \AssertionError($message . ', got ' . var_export($actual, true));
    }
}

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

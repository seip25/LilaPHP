<?php

declare(strict_types=1);

namespace Core;

/**
 * Thrown once a response has been fully written.
 *
 * Replaces `exit` so the framework works the same under php-fpm, `php -S`,
 * FrankenPHP classic mode and FrankenPHP worker mode (where `exit` would kill the worker).
 * `Core\App` catches it and finishes the request cleanly.
 *
 * Do not catch it in application code. If you use `catch (\Exception $e)` around code
 * that may send a response, rethrow it: `catch (HaltResponse $h) { throw $h; }`.
 *
 * @link https://seip25.github.io/LilaPHP/routes.html#respuestas
 */
final class HaltResponse extends \Exception
{
}

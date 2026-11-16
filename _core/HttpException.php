<?php

declare(strict_types=1);

namespace Core;

/**
 * Exception carrying an HTTP status code (404, 403...). Thrown by `abort()`
 * when called outside a request context, or by application code.
 */
class HttpException extends \RuntimeException
{
    public function __construct(int $status = 500, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : View::statusText($status), $status, $previous);
    }
}

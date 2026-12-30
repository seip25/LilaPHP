<?php

declare(strict_types=1);

namespace Core;

/**
 * Exception carrying an HTTP status code (404, 403...). Thrown by `abort()`
 * when called outside a request context, or by application code.
 *
 * @link https://seip25.github.io/LilaPHP/pages.html#errores
 */
class HttpException extends \RuntimeException
{
    /**
     * Error with an HTTP status: the framework renders the matching page or JSON.
     *
     * @param int $status HTTP status.
     * @param string $message Text for the visitor.
     * @param \Throwable|null $previous Original exception.
     *
     * @example
     * ```php
     * throw new HttpException(404, 'No existe esa factura');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/pages.html#errores
     */
    public function __construct(int $status = 500, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : View::statusText($status), $status, $previous);
    }
}

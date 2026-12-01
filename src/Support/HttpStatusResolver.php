<?php

/**
 * Resolves the HTTP status for a Blunder error response.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use MaplePHP\Blunder\Interfaces\HttpStatusExceptionInterface;
use Throwable;

/** @internal */
final class HttpStatusResolver
{
    /**
     * Prefer an explicit HTTP error status from the reported exception or the configured response.
     * @param Throwable $error Top-level exception, which may implement the HTTP status contract.
     * @param int $originalStatus Status of the configured response.
     * @return int The first valid 4xx or 5xx status, or 500 when neither supplies one.
     * @throws Throwable If the exception's status provider fails.
     */
    public static function resolve(Throwable $error, int $originalStatus): int
    {
        if ($error instanceof HttpStatusExceptionInterface) {
            $status = $error->getHttpStatusCode();
            if ($status >= 400 && $status <= 599) {
                return $status;
            }
        }

        return ErrorResponse::status($originalStatus);
    }
}

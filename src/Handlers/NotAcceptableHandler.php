<?php

/**
 * Emits an empty response when no error representation is acceptable.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class NotAcceptableHandler extends AbstractHandler implements HandlerInterface
{
    /**
     * Prepare an empty body so the HTTP response and event still go through normal emission.
     * @param ExceptionItem $exception Error that triggered the response.
     * @return string An empty body.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        return '';
    }

    /**
     * Keep the 406 body empty when production formatting is enabled.
     * @param int $status HTTP status of the response.
     * @return string An empty body.
     */
    #[\Override]
    protected function formatProduction(int $status): string
    {
        return '';
    }

    /**
     * Report that no representation is acceptable regardless of the diagnostic's own HTTP status.
     * @param ExceptionItem $item Reported error.
     * @param int $originalStatus Status of the configured response.
     * @return int HTTP 406.
     */
    #[\Override]
    protected function responseStatus(ExceptionItem $item, int $originalStatus): int
    {
        return 406;
    }

    /**
     * Remove the media type because the 406 response has no representation.
     * @param ResponseInterface $response Prepared error response.
     * @return ResponseInterface Empty 406 response.
     */
    #[\Override]
    protected function prepareResponse(ResponseInterface $response): ResponseInterface
    {
        return $response->withoutHeader('Content-Type');
    }
}

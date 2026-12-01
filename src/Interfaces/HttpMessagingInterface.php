<?php

/**
 * Interface HttpMessagingInterface
 *
 * Defines the contract for interacting with PSR-7 HTTP message components within Blunder.
 * Ensures consistent access to request, response, and stream objects,
 * whether injected externally or created internally by the error handler.
 *
 * Implementations like `HttpMessaging` allow handlers to remain PSR-7 compatible
 * while abstracting away underlying HTTP message details.
 *
 * @package    MaplePHP\Blunder\Interfaces
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Interfaces;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

interface HttpMessagingInterface
{
    /**
     * Access the current PSR-7 response.
     * @return ResponseInterface Response associated with the error context.
     */
    public function response(): ResponseInterface;

    /**
     * Access the current PSR-7 request.
     * @return ServerRequestInterface Request associated with the error context.
     */
    public function request(): ServerRequestInterface;

    /**
     * Open a stream or return the current response body.
     * @param mixed|null $stream Source accepted by the stream implementation, or null to use the response body.
     * @param string $permission Open mode used for a supplied source. The default is r+.
     * @return StreamInterface The stream for the supplied source or the response body.
     * @throws \RuntimeException If the implementation cannot open the supplied source.
     */
    public function stream(mixed $stream = null, string $permission = "r+"): StreamInterface;
}

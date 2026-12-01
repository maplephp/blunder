<?php

/**
 * Exposes a prepared error response while keeping the caller's request and stream factory.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/** @internal */
final class PreparedHttpMessaging implements HttpMessagingInterface
{
    /**
     * Set the original context and the response prepared for dispatch.
     * @param HttpMessagingInterface $source Context supplying the request and stream creation.
     * @param ResponseInterface $response Prepared error response.
     * @return void
     */
    public function __construct(private HttpMessagingInterface $source, private ResponseInterface $response)
    {
    }

    /**
     * Access the response prepared for this error.
     * @return ResponseInterface The current response with its own error body.
     */
    #[\Override]
    public function response(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Access the caller's original request.
     * @return ServerRequestInterface Request associated with the error.
     */
    #[\Override]
    public function request(): ServerRequestInterface
    {
        return $this->source->request();
    }

    /**
     * Access the error body or create a stream using the caller's context.
     * @param mixed|null $stream Stream source, or null to return the current error body.
     * @param string $permission Mode used when opening a supplied stream source.
     * @return StreamInterface The prepared body or a stream for the supplied source.
     * @throws \RuntimeException If the original context cannot open the supplied source.
     */
    #[\Override]
    public function stream(mixed $stream = null, string $permission = 'r+'): StreamInterface
    {
        return $stream === null ? $this->response->getBody() : $this->source->stream($stream, $permission);
    }
}

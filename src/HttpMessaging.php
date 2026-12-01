<?php

/**
 * Class HttpMessaging
 *
 * A PSR-7 messaging handler that provides access to standard HTTP
 * request and response interfaces. Allows passing custom instances
 * or generates default ones using MaplePHP HTTP components.
 *
 * Useful as a bridge between PSR-compliant libraries and error handling,
 * debugging, or general application-level HTTP workflows.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder;

use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Http\Environment;
use MaplePHP\Http\Response;
use MaplePHP\Http\ServerRequest;
use MaplePHP\Http\Stream;
use MaplePHP\Http\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

final class HttpMessaging implements HttpMessagingInterface
{
    protected ?ResponseInterface $response = null;
    protected ?ServerRequestInterface $request = null;

    /**
     * Use supplied PSR-7 messages and create defaults lazily for any omitted message.
     * @param ResponseInterface|null $response Response supplying the original status, headers, and body.
     * @param ServerRequestInterface|null $request Request carrying the method and environment.
     * @return void
     */
    public function __construct(?ResponseInterface $response = null, ?ServerRequestInterface $request = null)
    {
        $this->response = $response;
        $this->request = $request;
    }

    /**
     * Access the supplied response or lazily create a default with an empty body.
     * @return ResponseInterface Original or default PSR-7 response.
     * @throws \RuntimeException If the default body stream cannot be opened.
     */
    #[\Override]
    public function response(): ResponseInterface
    {
        if (!($this->response instanceof ResponseInterface)) {
            $stream = new Stream(Stream::TEMP);
            $this->response = new Response($stream);
        }

        return $this->response;
    }

    /**
     * Access the supplied request or lazily create one from the current PHP environment.
     * @return ServerRequestInterface Original or default PSR-7 request.
     */
    #[\Override]
    public function request(): ServerRequestInterface
    {
        if (!($this->request instanceof ServerRequestInterface)) {
            $env = new Environment();
            $this->request = new ServerRequest(new Uri($env->getUriParts()), $env);
        }

        return $this->request;
    }

    /**
     * Open a stream or return the current response body.
     * @param mixed|null $stream Source accepted by MaplePHP Http, or null to use the response body.
     * @param string $permission Open mode used for a supplied source. The default is r+.
     * @return StreamInterface The stream for the supplied source or the response body.
     * @throws \RuntimeException If the selected stream cannot be opened.
     */
    #[\Override]
    public function stream(mixed $stream = null, string $permission = "r+"): StreamInterface
    {
        if ($stream !== null) {
            return new Stream($stream, $permission);
        }

        return $this->response()->getBody();
    }

}

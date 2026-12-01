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
     * Get PSR response
     * @return ResponseInterface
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
     * Get PSR request
     * @return ServerRequestInterface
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
     * Inherit or create new stream instance from PSR-7
     * @param mixed|null $stream
     * @param string $permission
     * @return StreamInterface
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

<?php

/**
 * Sends error responses using only their PSR-7 contract.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use Psr\Http\Message\ResponseInterface;

/** @internal */
final class ResponseEmitter
{
    private const CHUNK_BYTES = 8192;

    /**
     * Set the output implementation for HTTP fields and body chunks.
     * @param ResponseOutput $output Destination, using PHP when omitted.
     * @return void
     */
    public function __construct(private ResponseOutput $output = new PhpResponseOutput())
    {
    }

    /**
     * Queue headers when possible and send the body in bounded chunks.
     *
     * @param ResponseInterface $response The response to emit.
     * @param string $method Request method, used to identify responses without content.
     * @param bool $preparedError True to discard previously queued metadata for a replacement error body.
     * @return void
     * @throws \RuntimeException If the response stream cannot be rewound or read.
     */
    public function emit(ResponseInterface $response, string $method, bool $preparedError = false): void
    {
        $status = $response->getStatusCode();
        $noFraming = $status < 200 || in_array($status, [204, 205], true) || ($method === 'CONNECT' && $status < 300);
        if (!$this->output->headersSent()) {
            $this->sendHeaders($response, $status, $noFraming, $preparedError);
        }
        if ($noFraming || $method === 'HEAD' || $status === 304) {
            return;
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK_BYTES);
            if ($chunk === '') {
                // A stream can return an empty read before EOF. Stop instead of polling indefinitely.
                break;
            }
            $this->output->write($chunk);
        }
    }

    /**
     * Replace stale fields while keeping each repeated field value separate.
     * @param ResponseInterface $response Response supplying the protocol and headers.
     * @param int $status Status code selected for this response.
     * @param bool $noFraming True for statuses and methods that must omit body framing headers.
     * @param bool $preparedError True when replacing the application response with a fresh error response.
     * @return void
     */
    private function sendHeaders(ResponseInterface $response, int $status, bool $noFraming, bool $preparedError): void
    {
        $replaced = $preparedError ? ErrorResponse::REPLACED_HEADERS : ['Location', 'Content-Length', 'Content-Encoding', 'Transfer-Encoding'];
        foreach ($replaced as $name) {
            $this->output->removeHeader($name);
        }
        $this->output->status($response->getProtocolVersion(), $status, $response->getReasonPhrase());

        foreach ($response->getHeaders() as $name => $values) {
            $field = strtolower($name);
            if ($field === 'location' || ($noFraming && in_array($field, ['content-length', 'transfer-encoding'], true))) {
                continue;
            }
            // Cookies already queued by PHP, including the session cookie, remain valid.
            $replace = $field !== 'set-cookie';
            foreach ($values as $value) {
                $this->output->header($name, $value, $replace);
                $replace = false;
            }
        }
    }
}

<?php

/**
 * Prepares an error response with a fresh body and the original response's metadata.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** @internal */
final class ErrorResponse
{
    public const REPLACED_HEADERS = [
        'Location', 'Content-Length', 'Content-Encoding', 'Transfer-Encoding',
        'ETag', 'Last-Modified', 'Content-Range', 'Digest', 'Content-Digest', 'Repr-Digest', 'Content-MD5',
        'Cache-Control', 'CDN-Cache-Control', 'Surrogate-Control', 'Expires', 'Pragma', 'Age',
    ];

    /**
     * Use the original response's error status or the default server-error status.
     * @param int $originalStatus Status of the original response.
     * @return int The original 4xx or 5xx status, or 500.
     */
    public static function status(int $originalStatus): int
    {
        return ($originalStatus >= 400 && $originalStatus <= 599) ? $originalStatus : 500;
    }

    /**
     * Prepare the formatted error without changing the configured response.
     *
     * @param ResponseInterface $source Response providing protocol, headers, and an existing error status.
     * @param string $content Formatted error body.
     * @param string $contentType Media type, with its charset when applicable.
     * @param int|null $status Explicit status, taking precedence over the existing status.
     * @param bool $production True to replace a custom reason phrase with the standard status phrase.
     * @return ResponseInterface Prepared response with its own rewound body.
     * @throws RuntimeException If the formatted content cannot be written in full.
     */
    public static function prepare(
        ResponseInterface $source,
        string $content,
        string $contentType,
        ?int $status = null,
        bool $production = false
    ): ResponseInterface {
        $originalStatus = $source->getStatusCode();
        $status ??= self::status($originalStatus);
        $reason = $production ? (Response::PHRASE[$status] ?? ProductionRenderer::message($status)) : null;
        $body = new Stream(Stream::TEMP);
        if ($body->write($content) !== strlen($content)) {
            throw new RuntimeException('Could not write the complete error response.');
        }
        $body->rewind();

        if ($source instanceof Response) {
            // MaplePHP Http through 2.2.1 shares its Headers object when cloning a Response.
            $response = new Response(
                $body,
                new Headers($source->getHeaders()),
                $status,
                $reason ?? ($status === $originalStatus ? $source->getReasonPhrase() : null),
                $source->getProtocolVersion()
            );
        } else {
            $response = $source->withBody($body);
            if ($status !== $originalStatus || $reason !== null) {
                $response = $response->withStatus($status, $reason ?? '');
            }
        }

        foreach (self::REPLACED_HEADERS as $header) {
            $response = $response->withoutHeader($header);
        }

        return $response->withHeader('Content-Type', [$contentType])->withHeader('Cache-Control', ['no-store']);
    }
}

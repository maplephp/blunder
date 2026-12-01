<?php

/**
 * Writes a minimal diagnostic when the configured exception handler fails.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use MaplePHP\Blunder\CapturedError;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use Throwable;

/** @internal */
final class FallbackRenderer
{
    private const MAX_MESSAGE_BYTES = 512;

    /**
     * Write a generic web response or a bounded console diagnostic without invoking listeners.
     *
     * @param Throwable $exception The original error that the handler could not render.
     * @param bool $handlerFailed False when the normal handler could not be attempted.
     * @param bool $production True to avoid including exception data in console diagnostics.
     * @return void
     */
    public static function write(Throwable $exception, bool $handlerFailed = true, bool $production = false): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            @file_put_contents('php://stderr', self::body($exception, $production, $handlerFailed));
            return;
        }

        if (!headers_sent()) {
            // A native fatal can already have queued a status line. Replace it without raising another error.
            header('HTTP/1.1 500 Internal Server Error', true, 500);
            foreach (ErrorResponse::REPLACED_HEADERS as $name) {
                header_remove($name);
            }
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=utf-8');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
            echo 'Internal Server Error';
        }
    }

    /**
     * Format the emergency body without writing it or consulting application renderers.
     * @param Throwable $exception The original error.
     * @param bool $production True to suppress console detail.
     * @param bool $handlerFailed False when memory exhaustion prevented rendering.
     * @return string Bounded terminal diagnostic or generic web message.
     */
    public static function body(Throwable $exception, bool $production, bool $handlerFailed = true): string
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            return ProductionRenderer::message();
        }

        $message = $production ? ProductionRenderer::message() : substr($exception->getMessage(), 0, self::MAX_MESSAGE_BYTES);
        $message = preg_replace('/[\x00-\x1f\x7f]|\xC2[\x80-\x9F]/', ' ', $message) ?? '';
        $prefix = $handlerFailed ? 'Blunder handler failed: ' : 'Blunder fatal error: ';
        return $prefix . $message . PHP_EOL;
    }

    /**
     * Capture a minimal failure response independent of the application's stream factories and callbacks.
     * @param ExceptionItem $item Original reported error.
     * @param int|null $exitCode Exit requested by the owning run, if configured.
     * @param bool $production True to limit the diagnostic to generic text.
     * @param bool $silent True to preserve outputless dispatch.
     * @return CapturedError Safe fallback result with a 500 no-store text response, or no response when silent.
     * @throws \RuntimeException If the emergency body stream cannot be opened or written.
     */
    public static function capture(ExceptionItem $item, ?int $exitCode, bool $production, bool $silent): CapturedError
    {
        if ($silent) {
            return new CapturedError($item, '', null, $exitCode);
        }
        $body = self::body($item->getException(), $production);
        $stream = new Stream(Stream::TEMP);
        $stream->write($body);
        $stream->rewind();
        $response = new Response($stream, new Headers([
            'Content-Type' => ['text/plain; charset=utf-8'],
            'Cache-Control' => ['no-store'],
        ]), 500);
        return new CapturedError($item, $body, $response, $exitCode);
    }
}

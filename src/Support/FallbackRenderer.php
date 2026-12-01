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
     * @return void
     */
    public static function write(Throwable $exception, bool $handlerFailed = true): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $message = substr($exception->getMessage(), 0, self::MAX_MESSAGE_BYTES);
            $message = preg_replace('/[\x00-\x1f\x7f]/', ' ', $message) ?? '';
            $prefix = $handlerFailed ? 'Blunder handler failed: ' : 'Blunder fatal error: ';
            @file_put_contents('php://stderr', $prefix . $message . PHP_EOL);
            return;
        }

        if (!headers_sent()) {
            http_response_code(500);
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
}

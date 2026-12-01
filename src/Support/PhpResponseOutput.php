<?php

/**
 * Emits status, headers, and body chunks through PHP.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use RuntimeException;

/** @internal */
final class PhpResponseOutput implements ResponseOutput
{
    /**
     * Select the stream that receives body bytes.
     * @param resource|null $stream An explicit stream, or null to use PHP's normal output.
     * @return void
     */
    public function __construct(private mixed $stream = null)
    {
    }

    /**
     * Check whether PHP has started sending the response.
     * @return bool True if headers can no longer be changed.
     */
    #[\Override]
    public function headersSent(): bool
    {
        return headers_sent();
    }

    /**
     * Queue the HTTP status line.
     * @param string $version PSR-7 protocol version.
     * @param int $status HTTP status code.
     * @param string $reason Optional HTTP reason phrase.
     * @return void
     */
    #[\Override]
    public function status(string $version, int $status, string $reason): void
    {
        header("HTTP/$version $status $reason", true, $status);
    }

    /**
     * Remove a previously queued PHP header.
     * @param string $name Case-insensitive field name.
     * @return void
     */
    #[\Override]
    public function removeHeader(string $name): void
    {
        header_remove($name);
    }

    /**
     * Queue a header field in PHP.
     * @param string $name Header field name.
     * @param string $value Individual field value to queue.
     * @param bool $replace True to replace values previously queued for this field.
     * @return void
     */
    #[\Override]
    public function header(string $name, string $value, bool $replace): void
    {
        header("$name: $value", $replace);
    }

    /**
     * Write a chunk through PHP's normal output stream.
     * @param string $chunk Bytes to write.
     * @return void
     * @throws RuntimeException If the chosen stream cannot accept all bytes.
     */
    #[\Override]
    public function write(string $chunk): void
    {
        if ($this->stream === null) {
            echo $chunk;
            return;
        }

        while ($chunk !== '') {
            $written = fwrite($this->stream, $chunk);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not write the error to the selected stream.');
            }
            $chunk = substr($chunk, $written);
        }
    }
}

<?php

/**
 * Output operations used to emit a PSR-7 response.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

/** @internal */
interface ResponseOutput
{
    /**
     * Check whether PHP can still change the headers.
     * @return bool True if headers have already been sent.
     */
    public function headersSent(): bool;

    /**
     * Set the HTTP status line.
     * @param string $version PSR-7 HTTP protocol version.
     * @param int $status HTTP status code.
     * @param string $reason Optional reason phrase for the status.
     * @return void
     */
    public function status(string $version, int $status, string $reason): void;

    /**
     * Remove any queued values for a header.
     * @param string $name Case-insensitive field name.
     * @return void
     */
    public function removeHeader(string $name): void;

    /**
     * Queue one header field value.
     * @param string $name Header field name.
     * @param string $value One value for that field.
     * @param bool $replace True to replace values already queued under this name.
     * @return void
     */
    public function header(string $name, string $value, bool $replace): void;

    /**
     * Send a chunk of response content.
     * @param string $chunk Bytes to write.
     * @return void
     */
    public function write(string $chunk): void;
}

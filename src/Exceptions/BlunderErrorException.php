<?php

/**
 * Class BlunderErrorException
 *
 * Extends PHP's ErrorException with support for a custom "pretty" message,
 * and allows preserving original exception file and line information when
 * rethrowing exceptions with modified types.
 *
 * Useful for enhanced exception handling, presentation, and debugging
 * within the Blunder framework.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Exceptions;

use ErrorException;
use Exception;
use ReflectionClass;
use Throwable;

final class BlunderErrorException extends ErrorException
{
    protected ?string $prettyMessage = null;

    private array $traceLine = [];

    /**
     * Attach trace metadata for consumers that report a specific source frame.
     *
     * @param array<array-key, mixed> $trace Frame data to retain with its original keys.
     * @return self The exception with the supplied frame data.
     */
    public function setTracedLine(array $trace): self
    {
        $this->traceLine = $trace;
        return $this;
    }

    /**
     * Return the trace metadata attached to this exception.
     *
     * @return array<array-key, mixed> The original frame data, or an empty array before it is set.
     */
    public function getTracedLine(): array
    {
        return $this->traceLine;
    }

    /**
     * Return the message prepared by the error handler.
     *
     * @return string|null The prepared message, with the original exception message as the fallback.
     */
    public function getPrettyMessage(): ?string
    {
        return ($this->prettyMessage !== null) ? $this->prettyMessage : $this->message;
    }

    /**
     * Set the formatted message available to error handlers and callers.
     *
     * @param string $message Formatted diagnostic to store separately from the original message.
     * @return void
     */
    public function setPrettyMessage(string $message): void
    {
        $this->prettyMessage = $message;
    }

    /**
     * Preserves the original exception's file and line number
     * when rethrowing with a different exception type.
     *
     * @param Throwable $exception The replacement exception that receives the original file and line number.
     * @return void
     * @throws \Error If the replacement is a PHP Error whose location properties cannot be set through Exception.
     */
    public function preserveExceptionOrigin(Throwable $exception): void
    {
        $reflection = new ReflectionClass(Exception::class);
        $fileProp = $reflection->getProperty('file');
        $fileProp->setValue($exception, $this->getFile());
        $lineProp = $reflection->getProperty('line');
        $lineProp->setValue($exception, $this->getLine());
    }
}

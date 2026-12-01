<?php

/**
 * Class JsonHandler
 *
 * Handles exceptions by returning a structured JSON response with details
 * such as status, message, severity, trace, and file/line metadata.
 *
 * Designed for use in APIs or systems where JSON is the preferred output format.
 * Integrates with PSR-7 response interfaces and supports trace depth control.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use RuntimeException;

final class JsonHandler extends AbstractHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'application/json; charset=utf-8';

    /**
     * Format the exception as JSON without emitting it.
     * @param ExceptionItem $exception Error data to format.
     * @return string JSON error object.
     * @throws RuntimeException If the error data cannot be encoded as JSON.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        $throwable = $exception->getException();
        $trace = $this->enabledTraceLines ? $exception->getTrace($this->getMaxTraceLevel()) : [];

        $jsonString = json_encode([
            "status" => $exception->getStatus(),
            "message" => $throwable->getMessage(),
            "flag" => $exception->getSeverityConstant(),
            "file" => $throwable->getFile(),
            "line" => $throwable->getLine(),
            "code" => $throwable->getCode(),
            "trace" => $trace,
        ]);

        if ($jsonString === false) {
            throw new RuntimeException('JSON encoding failed: ' . json_last_error_msg(), json_last_error());
        }
        return $jsonString;
    }
}

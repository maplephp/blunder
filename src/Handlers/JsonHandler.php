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
use MaplePHP\Blunder\Support\ErrorResponse;
use RuntimeException;

final class JsonHandler extends AbstractHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'application/json; charset=utf-8';
    private bool $jsonApi = false;

    /**
     * Select the JSON:API error envelope instead of the default Blunder schema.
     * @param bool $enable True for JSON:API. False restores the legacy JSON fields.
     * @return $this
     */
    public function useJsonApi(bool $enable = true): self
    {
        $this->jsonApi = $enable;
        return $this;
    }

    /**
     * Send a media type matching the selected JSON schema.
     * @return string JSON:API media type or the default JSON media type.
     */
    #[\Override]
    protected function getContentType(): string
    {
        return $this->jsonApi ? 'application/vnd.api+json' : parent::getContentType();
    }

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

        $report = [
            "status" => $exception->getStatus(),
            "message" => $throwable->getMessage(),
            "flag" => $exception->getSeverityConstant(),
            "file" => $throwable->getFile(),
            "line" => $throwable->getLine(),
            "code" => $throwable->getCode(),
            "trace" => $trace,
        ];
        $previous = [];
        foreach ($exception->getPreviousExceptions() as $cause) {
            $previous[] = [
                'type' => $cause::class,
                'message' => $cause->getMessage(),
                'file' => $cause->getFile(),
                'line' => $cause->getLine(),
                'code' => $cause->getCode(),
            ];
        }
        if ($previous !== []) {
            $report['previous'] = $previous;
        }

        if ($this->jsonApi) {
            $meta = ['file' => $report['file'], 'line' => $report['line'], 'flag' => $report['flag']];
            if ($this->enabledTraceLines) {
                $meta['trace'] = $trace;
            }
            if ($previous !== []) {
                $meta['previous'] = $previous;
            }
            $report = ['errors' => [[
                'status' => (string) ErrorResponse::status($this->getHttp()->response()->getStatusCode()),
                'code' => (string) $report['code'],
                'title' => $exception->getSeverityTitle(),
                'detail' => $report['message'],
                'meta' => $meta,
            ]]];
        }

        $jsonString = json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE);

        if ($jsonString === false) {
            throw new RuntimeException('JSON encoding failed: ' . json_last_error_msg(), json_last_error());
        }
        return $jsonString;
    }
}

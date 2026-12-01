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
use MaplePHP\Blunder\Support\HttpStatusResolver;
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
        $original = $this->jsonApi ? $this->getHttp()->response()->getStatusCode() : 500;
        return $this->formatForStatus($exception, HttpStatusResolver::resolve($exception->getException(), $original));
    }

    /**
     * Format the JSON document with the same status selected for HTTP emission.
     * @param ExceptionItem $item Error data to format.
     * @param int $status Effective HTTP status for the JSON:API error object.
     * @return string Serialized JSON document.
     * @throws RuntimeException If the error data cannot be encoded as JSON.
     */
    #[\Override]
    protected function formatForStatus(ExceptionItem $item, int $status): string
    {
        $throwable = $item->getException();
        $trace = $this->enabledTraceLines ? $item->getTrace($this->getMaxTraceLevel()) : [];

        $report = [
            "status" => $item->getStatus(),
            "message" => $throwable->getMessage(),
            "flag" => $item->getSeverityConstant(),
            "file" => $throwable->getFile(),
            "line" => $throwable->getLine(),
            "code" => $throwable->getCode(),
            "trace" => $trace,
        ];
        $previous = [];
        foreach ($item->getPreviousExceptions() as $cause) {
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
                'status' => (string)$status,
                'code' => (string) $report['code'],
                'title' => $item->getSeverityTitle(),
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

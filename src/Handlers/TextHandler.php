<?php

/**
 * Class TextHandler
 *
 * Handles exceptions by generating a preformatted plain-text error message
 * including a full stack trace and metadata about the exception.
 *
 * Useful for environments where simple text output is desired, such as CLI,
 * log files, or fallback renderers in case HTML/JSON output fails.
 * Also serves as a base class for other handlers like PlainTextHandler and SilentHandler.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Trace\FrameCollection;
use Throwable;

class TextHandler extends AbstractHandler implements HandlerInterface
{
    /**
     * Format the preformatted text report without emitting it.
     *
     * @param ExceptionItem $exception Error data to format.
     * @return string|null HTML preformatted report. A subclass may suppress the body with null.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): ?string
    {
        return '<pre>' . htmlspecialchars($this->getErrorMessage($exception), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
    }

    /**
     * Generate the plain-text report before any format-specific escaping.
     *
     * @param ExceptionItem|Throwable $exception Error to describe, including any previous causes.
     * @return string The report with literal error messages and paths.
     */
    #[\Override]
    protected function getErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($exception instanceof Throwable) {
            $exception = new ExceptionItem($exception);
        }

        $traceLine = "#%s %s(%s): %s(%s)";
        $msg = "PHP Fatal error:  Uncaught exception '%s (%s)' with message '%s' in %s:%s%s\n  thrown in %s on line %s";

        $key = 0;
        $result = [];
        $trace = $this->enabledTraceLines ? $exception->getTrace($this->getMaxTraceLevel()) : [];

        foreach ($trace as $key => $stackPoint) {
            $function = $stackPoint['function'] ?? null;
            $result[] = sprintf(
                $traceLine,
                $key,
                $stackPoint['file'] ?? '0',
                (string)($stackPoint['line'] ?? 0),
                is_string($function) ? $function : 'void',
                implode(', ', $stackPoint['args'])
            );
        }

        // trace always ends with {main}
        $stack = '';
        if ($this->enabledTraceLines) {
            $result[] = '#' . ($key + 1) . ' {main}';
            $stack = "\nStack trace:\n" . implode("\n", $result);
        }

        $file = $this->getExceptionPath($exception->getException());
        return sprintf(
            $msg,
            get_class($exception->getException()),
            (string)$exception->getSeverityConstant(),
            $exception->getMessage(),
            $file,
            $exception->getLine(),
            $stack,
            $file,
            $exception->getLine()
        ) . $this->formatCauses($exception);
    }

    /**
     * Summarize previous exceptions even when stack traces are disabled.
     * @param ExceptionItem $exception The current error and its causes.
     * @return string A newline-prefixed cause report, or an empty string when there are no causes.
     */
    protected function formatCauses(ExceptionItem $exception): string
    {
        $report = '';
        foreach ($exception->getPreviousExceptions() as $cause) {
            $report .= "\n" . sprintf('Caused by %s: %s in %s:%d', $cause::class, $cause->getMessage(), $this->getExceptionPath($cause), $cause->getLine());
        }
        return $report;
    }

    /**
     * Show the error's source path relative to the configured project when possible.
     * @param Throwable $exception The exception carrying the original source path.
     * @return string Original or project-relative file path.
     */
    protected function getExceptionPath(Throwable $exception): string
    {
        if ($this->projectRoot === null) {
            return $exception->getFile();
        }
        $origin = FrameCollection::fromTrace(FrameCollection::legacyTrace($exception, 1), $this->projectRoot)->all()[0];
        return $origin->getDisplayPath() ?? $exception->getFile();
    }
}

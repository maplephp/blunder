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
        return "<pre>" . $this->getErrorMessage($exception) . "</pre>";
    }

    /**
     * Generate error message
     *
     * @param ExceptionItem|Throwable $exception
     * @return string
     */
    #[\Override]
    protected function getErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($exception instanceof Throwable) {
            $exception = new ExceptionItem($exception);
        }

        $traceLine = "#%s %s(%s): %s(%s)";
        $msg = "<strong>PHP Fatal error:</strong>  Uncaught exception '%s (%s)' with message '%s' in %s:<strong>%s</strong>%s\n  thrown in %s on <strong>line %s</strong>";

        $key = 0;
        $result = [];
        $trace = $this->enabledTraceLines ? $exception->getTrace($this->getMaxTraceLevel()) : [];
        //$severityLevel = $exception->getSeverity();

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

        // write trace-lines into main template
        return sprintf(
            $msg,
            get_class($exception->getException()),
            (string)$exception->getSeverityConstant(),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $stack,
            $exception->getFile(),
            $exception->getLine()
        );
    }
}

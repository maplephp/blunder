<?php

/**
 * Class CliHandler
 *
 * Handles exceptions for CLI environments by outputting a colorized and formatted
 * ANSI-compatible error message. Includes file info, severity, stack trace (optional),
 * and message formatting for improved readability in terminal applications.
 *
 * Inherits from TextHandler and uses the Ansi helper class for terminal styling.
 * Ideal for command-line tools, artisan scripts, or cron jobs.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Prompts\Themes\Ansi;
use Throwable;

final class CliHandler extends TextHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'text/plain; charset=utf-8';

    protected ?Ansi $ansi = null;

    /**
     * Format the CLI report without writing it to a stream.
     *
     * @param ExceptionItem $exception Error data to format.
     * @return string The rendered report.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        return $this->getErrorMessage($exception);
    }

    /**
     * Generate error message
     *
     * @param ExceptionItem|Throwable $exception
     * @return string
     */
    #[\Override]
    public function getErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($exception instanceof Throwable) {
            $exception = new ExceptionItem($exception);
        }

        $msg = "\n";
        $msg .= $this->ansi()->red("%s ") . $this->ansi()->italic("(%s)") . ": ";
        $msg .= $this->ansi()->bold("%s ") . " \n\n";
        $msg .= $this->ansi()->bold("File: ") . "%s:" . $this->ansi()->bold("%s") . "\n\n";
        //$severityLevel = $exception->getSeverity();

        $result = [];
        if ($this->enabledTraceLines) {
            $trace = $exception->getTrace($this->getMaxTraceLevel());
            $result = $this->getTraceResult($trace);
            $msg .= $this->ansi()->bold("Stack trace:") . "\n";
            $msg .= "%s\n";
        }

        $message = preg_replace('/[^\S\n]+/', ' ', $exception->getMessage()) ?? $exception->getMessage();
        if ($exception->getException() instanceof BlunderSoftException) {
            return $this->ansi()->style(["bold", "red"], "Notice: ") . $message;
        }
        return sprintf(
            $msg,
            get_class($exception->getException()),
            (string)$exception->getSeverityConstant(),
            $message,
            $exception->getFile(),
            $exception->getLine(),
            implode("\n", $result),
            $exception->getFile(),
            $exception->getLine()
        )."\n";
    }

    /**
     * Generate an small error message on one line
     *
     * @param ExceptionItem|Throwable $exception
     * @return string
     */
    public function getSmallErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($exception instanceof Throwable) {
            $exception = new ExceptionItem($exception);
        }

        $msg = "\n";
        $msg .= $this->ansi()->red("%s ") . $this->ansi()->italic("(%s)") . ": ";
        $msg .= $this->ansi()->bold("%s ");

        $message = preg_replace('/[^\S\n]+/', ' ', $exception->getMessage()) ?? $exception->getMessage();
        if ($exception->getException() instanceof BlunderSoftException) {
            return $this->ansi()->style(["bold", "red"], "Notice: ") . $message;
        }
        return sprintf(
                $msg,
                get_class($exception->getException()),
                (string)$exception->getSeverityConstant(),
                $message,
            );
    }

    /**
     * Get trace result
     * @param array $traceArr
     * @return array
     */
    protected function getTraceResult(array $traceArr): array
    {
        $key = 0;
        $result = [];
        $traceLine = $this->ansi()->bold("#%s ") . "%s:" . $this->ansi()->bold("%s") . ": %s(%s)";
        foreach ($traceArr as $key => $stackPoint) {
            if (is_array($stackPoint)) {
                $args = is_array($stackPoint['args']) ? $stackPoint['args'] : [];
                $result[] = sprintf(
                    $traceLine,
                    $key,
                    (string)($stackPoint['file'] ?? "0"),
                    (string)($stackPoint['line'] ?? "0"),
                    $this->getTracedMethodName($stackPoint),
                    implode(', ', $args)
                );
            }
        }
        // trace always ends with {main}
        $result[] = $this->ansi()->bold('#' . ((int)$key + 1)). ' {main}';

        return $result;
    }

    /**
     * Get traced method name
     *
     * @param array $stackPoint
     * @return string
     */
    protected function getTracedMethodName(array $stackPoint): string
    {
        $class = ($stackPoint['class'] ?? '');
        $type = ($stackPoint['type'] ?? ':');
        $function = ($stackPoint['function'] ?? 'void');
        return "{$class}{$type}{$function}";
    }

    /**
     * Get this handler's terminal formatter.
     * @return Ansi The cached formatter, created when first used.
     */
    protected function ansi(): Ansi
    {
        return $this->ansi ??= new Ansi();
    }
}

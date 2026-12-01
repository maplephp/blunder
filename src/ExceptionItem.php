<?php

/**
 * Class ExceptionItem
 *
 * ExceptionItem wraps a Throwable and enriches it with severity context.
 * It provides utilities to access exception details, determine error levels,
 * generate PSR-3 compatible status messages, and return filtered stack traces.
 * Useful for structured error handling and logging.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder;

use BadMethodCallException;
use ErrorException;
use MaplePHP\Blunder\Enums\BlunderErrorType;
use MaplePHP\Blunder\Trace\FrameCollection;
use Throwable;

/**
 * @method string getMessage()
 * @method string getFile()
 * @method int getLine()
 * @method Throwable|null getPrevious()
 * @psalm-import-type TraceRow from FrameCollection
 */
final class ExceptionItem
{
    private int $flag;
    private Throwable $exception;
    private SeverityLevelPool $pool;

    private ?BlunderErrorType $severityError;

    /**
     * Wrap a Throwable and associate it with a severity pool.
     *
     * @param Throwable $exception Throwable to report and inspect.
     * @param SeverityLevelPool|null $pool Severity configuration. Null creates a default pool.
     * @return void
     */
    public function __construct(Throwable $exception, ?SeverityLevelPool $pool = null)
    {
        $this->exception = $exception;
        $this->severityError = BlunderErrorType::fromErrorLevel(1);
        $this->flag = (method_exists($exception, "getSeverity")) ? $exception->getSeverity() : 0;
        if ($pool === null) {
            $pool = new SeverityLevelPool();
        }
        $this->pool = $pool;
    }

    /**
     * Will return an error message
     *
     * @return string The wrapped exception's message.
     */
    public function __toString(): string
    {
        return $this->exception->getMessage();
    }

    /**
     * Access the exception
     *
     * @param string $name Name of the method on the wrapped Throwable.
     * @param array<array-key, mixed> $args Arguments to pass to that method.
     * @return mixed The method's return value.
     * @throws BadMethodCallException If the wrapped Throwable does not define the method.
     */
    public function __call(string $name, array $args): mixed
    {
        if (!method_exists($this->exception, $name)) {
            throw new BadMethodCallException("Method '$name' does not exist in Throwable class");
        }
        return $this->exception->{$name}(...$args);
    }

    /**
     * Get Exception
     *
     * @return Throwable The original Throwable.
     */
    public function getException(): Throwable
    {
        return $this->exception;
    }

    /**
     * Get Severity Pool
     *
     * @return SeverityLevelPool The severity pool associated with this item.
     */
    public function getSeverityPool(): SeverityLevelPool
    {
        return $this->pool;
    }

    /**
     * Get an exception type
     *
     * @return string The fully qualified name of the wrapped exception's class.
     */
    public function getType(): string
    {
        return get_class($this->exception);
    }

    /**
     * Delete a severity level
     *
     * @return bool Whether the item's severity was removed from the pool.
     */
    public function deleteSeverity(): bool
    {
        return $this->pool->deleteSeverityLevel($this->flag);
    }

    /**
     * Check if an error type is supported
     *
     * @return bool Whether the item's severity is in the allowed list.
     */
    public function hasSeverity(): bool
    {
        return ($this->pool->has($this->flag) !== false);
    }

    /**
     * Get severity level title name if severity is callable else will return an exception type
     *
     * @return string|null PHP severity name, exception class when no code is set, or null for an unknown code.
     */
    public function getSeverity(): ?string
    {
        if ($this->flag === 0) {
            return $this->getType();
        }

        return SeverityLevelPool::getSeverityLevel($this->flag);
    }

    /**
     * Get the numeric severity flag.
     *
     * @return int PHP error constant, or zero when the Throwable carries no severity.
     */
    public function getMask(): int
    {
        return $this->flag;
    }

    /**
     * This will return a status for severity flag that will follow and return a
     * status title that follows PSR-3 log for easily logging errors
     *
     * @return string PSR-3 log level for this item.
     */
    public function getStatus(): string
    {
        return match ($this->flag) {
            E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, 0 => "error",
            E_WARNING, E_USER_WARNING, E_COMPILE_WARNING => "warning",
            E_NOTICE, E_USER_NOTICE => "notice",
            E_DEPRECATED, E_USER_DEPRECATED => "info",
            default => "debug",
        };

    }

    /**
     * Will return an expected severity type as enum
     *
     * @return BlunderErrorType The error type of an ErrorException, or the default ERROR type for other Throwables.
     */
    public function getSeverityError(): BlunderErrorType
    {
        $this->severityError = BlunderErrorType::fromErrorLevel(1);
        if ($this->exception instanceof ErrorException) {
            $this->severityError = BlunderErrorType::fromErrorLevel($this->exception->getSeverity());
        }
        return $this->severityError;
    }

    /**
     * Get severity flag title
     *
     * @return string|null PHP constant name supplied by the severity type.
     */
    public function getSeverityConstant(): ?string
    {
        return $this->getSeverityError()->getErrorLevelKey();
    }

    /**
     * Create a title from exception severity
     *
     * @return string Human-readable severity title.
     */
    public function getSeverityTitle(): string
    {
        return $this->getSeverityError()->getErrorLevelTitle();
    }


    /**
     * Return the legacy trace for the current exception.
     *
     * @param int $maxTraceLevel Original trace position limit. Zero leaves the trace unlimited.
     * @return array<int, TraceRow> Frames keyed by position with full paths and type-only arguments.
     */
    public function getTrace(int $maxTraceLevel = 0): array
    {
        return FrameCollection::legacyTrace($this->exception, $maxTraceLevel);
    }

    /**
     * Inspect frames for the current exception and its previous causes without reading source.
     *
     * @param int $maxTraceLevel Original trace position limit per exception. Zero uses only the collection limits.
     * @param string|null $projectRoot Optional project directory for display paths and source reads.
     * @return FrameCollection Up to 128 frames from the first 32 exceptions in the chain, newest first.
     */
    public function getFrames(int $maxTraceLevel = 0, ?string $projectRoot = null): FrameCollection
    {
        return FrameCollection::fromThrowable($this->exception, $maxTraceLevel, $projectRoot);
    }

    /**
     * Return each previous exception, including causes without readable source.
     *
     * @return list<Throwable> Up to 31 original causes in chain order, immediate cause first.
     */
    public function getPreviousExceptions(): array
    {
        return array_slice(iterator_to_array(FrameCollection::exceptionChain($this->exception), false), 1);
    }

    /**
     * Get an exception array with the right items
     *
     * @param array $arr Available stack frame fields to merge over the defaults.
     * @return array Stack frame with file, line, class, function, type and args fields.
     */
    public function pollyFillException(array $arr): array
    {
        return array_merge([
            'file' => "",
            'line' => "",
            'class' => "",
            'function' => null,
            'type' => null,
            'args' => []
        ], $arr);
    }

    /**
     * Check if PHP's native handling of the wrapped severity aborts execution.
     *
     * @return bool Whether the wrapped Throwable carries a PHP fatal severity.
     */
    final public function isLevelFatal(): bool
    {
        return BlunderErrorType::isFatalLevel($this->flag);
    }
}

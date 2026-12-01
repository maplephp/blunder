<?php

/**
 * Class Run
 *
 * Main entry point for initializing the Blunder error handling framework.
 * Registers error, exception, and shutdown handlers with severity filtering,
 * event hooks, and optional PSR-7 HTTP support.
 *
 * Provides control over exit behavior, redirection prevention, and
 * severity level customization.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder;

use Closure;
use ErrorException;
use LogicException;
use MaplePHP\Blunder\Enums\BlunderErrorType;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\AbstractHandler;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\Support\FallbackRenderer;
use Throwable;

final class Run
{
    private const SHUTDOWN_MEMORY_BYTES = 65536;

    /** @var list<self> */
    private static array $registered = [];
    private static ?string $shutdownMemory = null;
    private static bool $shutdownRegistered = false;

    private AbstractHandlerInterface $handler;
    private ?SeverityLevelPool $severity = null;
    private bool $removeLocationHeader = false;
    private ?int $exitCode = null;
    private ?Closure $registeredErrorHandler = null;
    private ?Closure $registeredExceptionHandler = null;
    private ?Throwable $renderingException = null;
    private bool $fallbackReported = false;

    /**
     * Configure the handler and optionally pass it an existing pair of HTTP messages.
     *
     * @param AbstractHandlerInterface $handler Handler for errors and uncaught exceptions.
     * @param HttpMessagingInterface|null $http HTTP messages to use instead of the handler's defaults.
     * @return void
     * @throws LogicException If HTTP messages are supplied for a handler registered by a different run.
     */
    public function __construct(AbstractHandlerInterface $handler, ?HttpMessagingInterface $http = null)
    {
        $this->handler = $handler;
        if ($http !== null) {
            $this->assertHandlerAvailable();
            $this->handler->setHttp($http);
        }
    }

    /**
     * Set the exit status to use when the handler terminates execution.
     *
     * @param int|bool|null $code Integer exit status, true for 1, or null or false to leave exit disabled.
     * @return $this
     * @throws LogicException If another run is using the handler.
     */
    public function setExitCode(int|null|bool $code): self
    {
        $this->assertHandlerAvailable();
        $this->handler->setExitCode($code);
        if (!$this->handler instanceof AbstractHandler) {
            $this->exitCode = is_int($code) ? $code : ($code === true ? 1 : null);
        }
        return $this;
    }

    /**
     * Disable exit on failure
     *
     * @return $this
     * @throws LogicException If another run is using the handler.
     */
    public function disableExitCode(): self
    {
        return $this->setExitCode(false);
    }

    /**
     * Enable or disable the removal of the 'Location' header to prevent redirections.
     *
     * @param bool $removeRedirect
     * @return $this
     */
    public function removeLocationHeader(bool $removeRedirect): self
    {
        $this->removeLocationHeader = $removeRedirect;
        return $this;
    }

    /**
     * Access severity instance to set or exclude severity levels from error handler
     *
     * @return SeverityLevelPool
     */
    public function severity(): SeverityLevelPool
    {
        if ($this->severity === null) {
            $this->severity = new SeverityLevelPool();
        }

        return $this->severity;
    }

    /**
     * The event callable will be triggered when an error occur.
     * Note: Will add PSR-14 support for dispatch in the future.
     *
     * @param Closure $event
     * @return void
     * @throws LogicException If another run is using the handler.
     */
    public function event(Closure $event): void
    {
        $this->assertHandlerAvailable();
        $this->handler->event($event);
    }

    /**
     * Install the handlers if this run is not already registered.
     *
     * @return void
     * @throws LogicException If another run is using the handler.
     */
    public function load(): void
    {
        $this->register();
    }

    /**
     * Install this run's handlers over the current PHP callbacks.
     *
     * The run stays registered until it is unregistered or PHP shuts down.
     * Configure the severity mask before registration.
     *
     * @return $this
     * @throws LogicException If another run is using the handler.
     */
    public function register(): self
    {
        if ($this->registeredErrorHandler !== null) {
            return $this;
        }
        $this->assertHandlerAvailable();

        if ($this->removeLocationHeader && !headers_sent()) {
            header_remove('location');
        }

        $severity = $this->severity();
        $this->handler->setSeverity($severity);
        if (!self::$shutdownRegistered) {
            // Load the emergency renderer before a request can exhaust its memory.
            class_exists(FallbackRenderer::class);
            register_shutdown_function(self::dispatchShutdown(...));
            self::$shutdownRegistered = true;
        }
        self::$shutdownMemory ??= str_repeat(' ', self::SHUTDOWN_MEMORY_BYTES);

        $this->registeredErrorHandler = $this->handleError(...);
        $this->registeredExceptionHandler = $this->handleException(...);
        set_error_handler($this->registeredErrorHandler, $severity->getSeverityLevelMask());
        set_exception_handler($this->registeredExceptionHandler);
        self::$registered[] = $this;

        return $this;
    }

    /**
     * Keep each registered run's mutable handler settings independent.
     *
     * @return void
     * @throws LogicException If another registered run uses this handler instance.
     */
    private function assertHandlerAvailable(): void
    {
        foreach (self::$registered as $registered) {
            if ($registered !== $this && $registered->handler === $this->handler) {
                throw new LogicException('Use a different handler for each registered Blunder run.');
            }
        }
    }

    /**
     * Restore the callbacks that were active before this run was registered.
     *
     * @return void
     * @throws LogicException If a later run or a foreign PHP callback must be removed first.
     */
    public function unregister(): void
    {
        if ($this->registeredErrorHandler === null || $this->registeredExceptionHandler === null) {
            return;
        }

        if (end(self::$registered) !== $this) {
            throw new LogicException('Unregister Blunder runs in reverse registration order.');
        }

        // Inspect both stacks before restoring either. Popping the probes preserves the previous error mask.
        $errorHandler = set_error_handler($this->registeredErrorHandler);
        restore_error_handler();
        $exceptionHandler = set_exception_handler($this->registeredExceptionHandler);
        restore_exception_handler();
        if ($errorHandler !== $this->registeredErrorHandler || $exceptionHandler !== $this->registeredExceptionHandler) {
            throw new LogicException('Restore the later PHP handlers before unregistering Blunder.');
        }

        restore_error_handler();
        restore_exception_handler();
        array_pop(self::$registered);
        $this->registeredErrorHandler = null;
        $this->registeredExceptionHandler = null;
        if (self::$registered === []) {
            self::$shutdownMemory = null;
        }
    }

    /**
     * Dispatch the last PHP error during shutdown if it is an eligible fatal error.
     *
     * @return void
     */
    private static function dispatchShutdown(): void
    {
        // Free the reserve before constructing the exception or invoking the application handler.
        self::$shutdownMemory = null;
        $run = end(self::$registered);
        $error = error_get_last();
        if ($run === false || $error === null || !BlunderErrorType::isFatalLevel($error['type']) ||
            ($error['type'] & error_reporting()) === 0) {
            return;
        }

        $severity = $run->severity();
        if (($error['type'] & $severity->getSeverityLevelMask()) === 0 ||
            $severity->hasRemovedSeverity($error['type']) || $severity->isSilenced($error['file'], $error['type'])) {
            return;
        }

        $exception = new BlunderErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']);
        // A full renderer may repeat the allocation that exhausted PHP's memory.
        if ($error['type'] === E_ERROR && (str_starts_with($error['message'], 'Allowed memory size of ') ||
            str_starts_with($error['message'], 'Out of memory '))) {
            $run->reportFallback($exception, true, false);
            return;
        }
        $run->render($exception, $run->handler->shutdownHandler(...), true);
    }

    /**
     * Pass a PHP error to the configured callback or stop a renderer that raised an error.
     *
     * @param int $severity PHP error level.
     * @param string $message Error message supplied by PHP.
     * @param string $file Source file supplied by PHP.
     * @param int $line Source line supplied by PHP.
     * @return mixed The handler result. False delegates to PHP.
     * @throws ErrorException If an unsuppressed error occurs while rendering.
     */
    private function handleError(int $severity, string $message, string $file, int $line): mixed
    {
        if ($this->renderingException !== null) {
            if (($severity & error_reporting()) !== 0) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return false;
        }

        return $this->handler->errorHandler($severity, $message, $file, $line);
    }

    /**
     * Dispatch an uncaught exception through the configured handler.
     *
     * @param Throwable $exception Exception provided by PHP.
     * @return void
     */
    private function handleException(Throwable $exception): void
    {
        $this->render($exception, fn () => $this->handler->exceptionHandler($exception));
    }

    /**
     * Invoke a renderer once and use a bounded diagnostic if rendering fails or re-enters.
     *
     * @param Throwable $exception Original exception or native fatal error.
     * @param Closure(): void $callback Calls the handler with the original error information.
     * @param bool $shutdown Preserve PHP's fatal exit status if no status was configured.
     * @return void
     */
    private function render(Throwable $exception, Closure $callback, bool $shutdown = false): void
    {
        if ($this->renderingException !== null) {
            $this->reportFallback($this->renderingException, $shutdown);
            return;
        }

        $this->renderingException = $exception;
        $this->fallbackReported = false;
        try {
            $callback();
        } catch (Throwable) {
            $this->reportFallback($exception, $shutdown);
        } finally {
            $this->renderingException = null;
        }
    }

    /**
     * Write a single fallback diagnostic and apply the exit status for a failed handler.
     *
     * @param Throwable $exception Original exception or native fatal error.
     * @param bool $shutdown Preserve PHP's fatal exit status if no status was configured.
     * @param bool $handlerFailed False when memory exhaustion prevented calling the handler.
     * @return void
     */
    private function reportFallback(Throwable $exception, bool $shutdown, bool $handlerFailed = true): void
    {
        if (!$this->fallbackReported) {
            $this->fallbackReported = true;
            FallbackRenderer::write($exception, $handlerFailed);
        }
        $exitCode = $this->handler instanceof AbstractHandler ? $this->handler->getConfiguredExitCode() : $this->exitCode;
        if ($exitCode !== null) {
            exit($exitCode);
        }
        if (!$shutdown) {
            exit(1);
        }
    }

}

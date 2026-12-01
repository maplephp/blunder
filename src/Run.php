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
use MaplePHP\Blunder\Enums\HandlerDecision;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\AbstractHandler;
use MaplePHP\Blunder\Handlers\CaptureHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\Support\DispatchUnavailable;
use MaplePHP\Blunder\Support\ErrorResponse;
use MaplePHP\Blunder\Support\FallbackRenderer;
use MaplePHP\Blunder\Support\HandlerFactory;
use MaplePHP\Blunder\Support\NativePhpRuntime;
use MaplePHP\Blunder\Support\PhpRuntime;
use MaplePHP\Blunder\Support\ProductionRenderer;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use WeakMap;

final class Run
{
    private const SHUTDOWN_MEMORY_BYTES = 65536;

    /** @var list<self> */
    private static array $registered = [];
    private static ?string $shutdownMemory = null;
    private static bool $shutdownRegistered = false;
    /** @var WeakMap<PhpRuntime, true>|null */
    private static ?WeakMap $shutdownRuntimes = null;

    private AbstractHandlerInterface $handler;
    private bool $nativeCallbacks;
    private ?HttpMessagingInterface $configuredHttp = null;
    private ?SeverityLevelPool $severity = null;
    private bool $removeLocationHeader = false;
    private ?int $exitCode = null;
    private ?Closure $registeredErrorHandler = null;
    private ?Closure $registeredExceptionHandler = null;
    private ?Throwable $renderingException = null;
    private bool $fallbackReported = false;
    private bool $production = false;
    private bool $varyAccept = false;
    private ?ExceptionItem $lastHandledItem = null;
    /** @var list<Closure|HandlerInterface> */
    private array $handlers = [];
    /** @var list<Closure> */
    private array $listeners = [];

    /**
     * Configure the handler and optionally pass it an existing pair of HTTP messages.
     *
     * @param AbstractHandlerInterface $handler Handler for errors and uncaught exceptions.
     * @param HttpMessagingInterface|null $http HTTP messages to use instead of the handler's defaults.
     * @param PhpRuntime $runtime PHP callback and exit operations. Defaults to native PHP behavior.
     * @return void
     * @throws LogicException If HTTP messages are supplied for a handler registered by a different run.
     */
    public function __construct(
        AbstractHandlerInterface $handler,
        ?HttpMessagingInterface $http = null,
        private PhpRuntime $runtime = new NativePhpRuntime()
    )
    {
        $this->handler = $handler;
        $this->nativeCallbacks = $this->runtime->usesNativeCallbacks();
        $this->configuredHttp = $http;
        if ($http !== null) {
            $this->assertHandlerAvailable();
            $this->handler->setHttp($http);
        }
    }

    /**
     * Select a handler from PHP's SAPI and the request's Accept header.
     * @param HttpMessagingInterface|null $http Caller-supplied HTTP request and response, or null for the current request.
     * @param bool $production True, the default, renders generic reports.
     * @return self A configured run ready to register or use for rendering.
     * @throws Throwable If the supplied HTTP context cannot provide the request for content negotiation.
     */
    public static function auto(?HttpMessagingInterface $http = null, bool $production = true): self
    {
        $run = new self(HandlerFactory::create($http), $http);
        $run->varyAccept = HandlerFactory::isWeb();
        return $run->production($production);
    }

    /**
     * Select generic production rendering or detailed development reports.
     * @param bool $enable True for generic production reports. False restores diagnostics.
     * @return $this
     * @throws LogicException If another run is using the configured handler.
     */
    public function production(bool $enable = true): self
    {
        $this->assertHandlerAvailable();
        $this->production = $enable;
        if ($this->handler instanceof AbstractHandler) {
            $this->handler->setProductionMode($enable);
        }
        return $this;
    }

    /**
     * Push a handler that runs before earlier entries and the base handler.
     * @param Closure|HandlerInterface $handler A terminal handler or a callback receiving the ExceptionItem
     *     and original HTTP context, which may be null. Return HandlerDecision::Stop to handle without a body,
     *     or HandlerDecision::Continue or null to try the next entry. A callback with no return also continues.
     * @return $this
     */
    public function pushHandler(Closure|HandlerInterface $handler): self
    {
        $this->handlers[] = $handler;
        return $this;
    }

    /**
     * Format a string using the configured base formatter.
     * @param Throwable $exception Error to format.
     * @return string The body, an empty string for a silent formatter, or bounded fallback text if formatting fails.
     * @throws LogicException If the base handler has no controlled formatting API or is already rendering.
     */
    public function render(Throwable $exception): string
    {
        $handler = $this->handler;
        if (!$handler instanceof AbstractHandler || !$handler->supportsComposition()) {
            throw new LogicException('This Blunder handler does not support rendering without output.');
        }
        try {
            return $handler->guarded(fn () => $handler->formatOnly(new ExceptionItem($exception, $this->severity()), $this->production));
        } catch (DispatchUnavailable $failure) {
            throw $failure;
        } catch (Throwable) {
            return FallbackRenderer::body($exception, $this->production);
        }
    }

    /**
     * Handle an exception and notify listeners without emitting the result or requesting process exit.
     * @param Throwable $exception Error supplied to the handler stack and listeners.
     * @return CapturedError Handled item, body, optional response and intended exit status. Dispatch failures produce a fallback result.
     * @throws LogicException If the selected handler has no controlled capture API or dispatch is already running.
     * @throws \RuntimeException If the emergency fallback body cannot be prepared.
     */
    public function capture(Throwable $exception): CapturedError
    {
        if ($this->renderingException !== null) {
            throw new DispatchUnavailable('Blunder is already handling an exception.');
        }
        $this->renderingException = $exception;
        try {
            return $this->dispatch(new ExceptionItem($exception, $this->severity()), false);
        } finally {
            $this->renderingException = null;
        }
    }

    /**
     * Retrieve the most recently handled exception item.
     * @return ExceptionItem|null The handled item, or null before handling or capturing an error.
     */
    public function getLastHandledItem(): ?ExceptionItem
    {
        return $this->lastHandledItem;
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
     * Disable explicit process exit when an error is reported.
     *
     * @return $this
     * @throws LogicException If another run is using the handler.
     */
    public function disableExitCode(): self
    {
        return $this->setExitCode(false);
    }

    /**
     * Configure removal of a queued Location header when this run registers.
     *
     * @param bool $removeRedirect True to remove Location if PHP has not sent headers yet.
     * @return $this
     */
    public function removeLocationHeader(bool $removeRedirect): self
    {
        $this->removeLocationHeader = $removeRedirect;
        return $this;
    }

    /**
     * Access the pool used to select, exclude, redirect, or collect PHP diagnostics.
     *
     * @return SeverityLevelPool The owning run's severity pool, created on first access.
     */
    public function severity(): SeverityLevelPool
    {
        if ($this->severity === null) {
            $this->severity = new SeverityLevelPool();
        }

        return $this->severity;
    }

    /**
     * Append a listener that runs in registration order for each handled error.
     * @param Closure(ExceptionItem, ?HttpMessagingInterface, ?ResponseInterface): mixed $event Listener receiving the original
     *     exception item, HTTP context when available, and prepared response or null. Its return value is ignored.
     * @return void
     * @throws LogicException If another run is using the handler.
     */
    public function event(Closure $event): void
    {
        $this->assertHandlerAvailable();
        $this->listeners[] = $event;
    }

    /**
     * Install the handlers if this run is not already registered.
     *
     * @return void
     * @throws LogicException If another run is using the handler.
     * @throws Throwable If the handler or runtime cannot install the callbacks.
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
     * @throws Throwable If the handler or runtime cannot install the callbacks.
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
        if ($this->handler instanceof AbstractHandler) {
            $this->handler->setProductionMode($this->production);
        }
        $this->installShutdownCallback();
        self::$shutdownMemory ??= str_repeat(' ', self::SHUTDOWN_MEMORY_BYTES);

        $error = $this->handleError(...);
        $exception = $this->handleException(...);
        $this->runtime->setErrorHandler($error, $severity->getSeverityLevelMask());
        try {
            $this->runtime->setExceptionHandler($exception);
        } catch (Throwable $failure) {
            $this->runtime->restoreErrorHandler();
            throw $failure;
        }
        $this->registeredErrorHandler = $error;
        $this->registeredExceptionHandler = $exception;
        self::$registered[] = $this;

        return $this;
    }

    /**
     * Install one shutdown trampoline for native PHP or the provided overridable runtime.
     * @return void
     */
    private function installShutdownCallback(): void
    {
        // The emergency path must not enter the autoloader after a request exhausts its memory.
        class_exists(BlunderErrorException::class);
        class_exists(FallbackRenderer::class);
        class_exists(ErrorResponse::class);
        class_exists(ProductionRenderer::class);
        if ($this->nativeCallbacks) {
            if (!self::$shutdownRegistered) {
                $this->runtime->registerShutdown(static fn () => self::dispatchShutdown(null));
                self::$shutdownRegistered = true;
            }
            return;
        }

        if (self::$shutdownRuntimes === null) {
            /** @var WeakMap<PhpRuntime, true> $runtimes */
            $runtimes = new WeakMap();
            self::$shutdownRuntimes = $runtimes;
        }
        $runtime = $this->runtime;
        if (!isset(self::$shutdownRuntimes[$runtime])) {
            $runtime->registerShutdown(static fn () => self::dispatchShutdown($runtime));
            self::$shutdownRuntimes[$runtime] = true;
        }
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
     * Restore the callbacks that were active before this run was registered. An inactive run needs no restoration.
     *
     * @return void
     * @throws LogicException If a later run or a foreign PHP callback must be removed first.
     */
    public function unregister(): void
    {
        if ($this->registeredErrorHandler === null || $this->registeredExceptionHandler === null) {
            return;
        }

        if (self::latestRun($this->nativeCallbacks ? null : $this->runtime) !== $this) {
            throw new LogicException('Unregister Blunder runs in reverse registration order.');
        }

        // Inspect both stacks before restoring either. Popping the probes preserves the previous error mask.
        $errorHandler = $this->runtime->setErrorHandler($this->registeredErrorHandler);
        $this->runtime->restoreErrorHandler();
        $exceptionHandler = $this->runtime->setExceptionHandler($this->registeredExceptionHandler);
        $this->runtime->restoreExceptionHandler();
        if ($errorHandler !== $this->registeredErrorHandler || $exceptionHandler !== $this->registeredExceptionHandler) {
            throw new LogicException('Restore the later PHP handlers before unregistering Blunder.');
        }

        $this->runtime->restoreErrorHandler();
        $this->runtime->restoreExceptionHandler();
        $position = array_search($this, self::$registered, true);
        if ($position !== false) {
            array_splice(self::$registered, $position, 1);
        }
        $this->registeredErrorHandler = null;
        $this->registeredExceptionHandler = null;
        if (self::$registered === []) {
            self::$shutdownMemory = null;
        }
    }

    /**
     * Find the latest registered run for one callback registry.
     * @param PhpRuntime|null $runtime Explicit registry, or null for shared native PHP callbacks.
     * @return self|null Latest run for that runtime, if any.
     */
    private static function latestRun(?PhpRuntime $runtime): ?self
    {
        for ($index = count(self::$registered) - 1; $index >= 0; $index--) {
            $run = self::$registered[$index];
            if ($runtime === null ? $run->nativeCallbacks : $run->runtime === $runtime) {
                return $run;
            }
        }
        return null;
    }

    /**
     * Dispatch the last PHP error during shutdown if it is an eligible fatal error.
     *
     * @param PhpRuntime|null $runtime Runtime associated with this callback, or null for native PHP.
     * @return void
     */
    private static function dispatchShutdown(?PhpRuntime $runtime): void
    {
        $run = self::latestRun($runtime);
        if ($run === null) {
            return;
        }

        // Free the reserve before constructing the exception or invoking the application handler.
        self::$shutdownMemory = null;
        $error = error_get_last();
        if ($error === null || !BlunderErrorType::isFatalLevel($error['type']) ||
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
        $run->renderGuarded($exception, fn () => $run->dispatch(new ExceptionItem($exception, $severity), true, shutdown: true), true);
    }

    /**
     * Pass a PHP error to the configured callback or stop a renderer that raised an error.
     *
     * @param int $severity PHP error level.
     * @param string $message Error message supplied by PHP.
     * @param string $file Source file supplied by PHP.
     * @param int $line Source line supplied by PHP.
     * @return mixed The handler result. False delegates to PHP.
     * @throws ErrorException If an unsuppressed error occurs while rendering or the handler converts a reportable diagnostic.
     * @throws Throwable If a custom handler or its redirect throws.
     */
    private function handleError(int $severity, string $message, string $file, int $line): mixed
    {
        if ($this->renderingException !== null) {
            if (($severity & error_reporting()) !== 0) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return false;
        }

        $handler = $this->handler;
        if ($this->production && (!$handler instanceof AbstractHandler || !$handler->supportsComposition())) {
            $handler = new PlainTextHandler();
            $handler->setSeverity($this->severity());
            $handler->setProductionMode(true);
        }
        if ($handler instanceof AbstractHandler) {
            return $handler->routeError($severity, $message, $file, $line, $this->handleImmediate(...));
        }
        return $handler->errorHandler($severity, $message, $file, $line);
    }

    /**
     * Dispatch an uncaught exception through the configured handler.
     *
     * @param Throwable $exception Exception provided by PHP.
     * @return void
     */
    private function handleException(Throwable $exception): void
    {
        $this->renderGuarded($exception, fn () => $this->dispatch(new ExceptionItem($exception, $this->severity()), true));
    }

    /**
     * Dispatch a converted PHP error immediately, optionally through a severity redirect.
     * @param Throwable $exception Original converted warning or notice.
     * @param HandlerInterface|null $redirect Alternate handler, or null to use the normal stack.
     * @return void
     */
    private function handleImmediate(Throwable $exception, ?HandlerInterface $redirect): void
    {
        $this->renderGuarded($exception, fn () => $this->dispatch(new ExceptionItem($exception, $this->severity()), true, $redirect), true);
    }

    /**
     * Select a stack handler and deliver its report, or capture it with the same listener ordering.
     * @param ExceptionItem $item Error being handled.
     * @param bool $emit True to emit and apply the configured process exit.
     * @param HandlerInterface|null $redirect Explicit severity redirect target. Null uses the stack.
     * @param bool $shutdown True for a native fatal shutdown error.
     * @return CapturedError Result and intended process status.
     * @throws LogicException If capture would have to execute a raw legacy handler.
     * @throws Throwable If live dispatch fails or the capture fallback cannot be prepared.
     */
    private function dispatch(ExceptionItem $item, bool $emit, ?HandlerInterface $redirect = null, bool $shutdown = false): CapturedError
    {
        $http = $this->handler instanceof AbstractHandler ? $this->handler->getConfiguredHttp() : $this->configuredHttp;
        $target = $this->handler;
        try {
            $target = $this->selectHandler($item, $http, $redirect);
            return $this->deliver($item, $target, $http, $emit, $redirect !== null || $shutdown, $shutdown);
        } catch (Throwable $failure) {
            if ($emit || $failure instanceof DispatchUnavailable) {
                throw $failure;
            }
            $this->lastHandledItem = $item;
            $fallback = FallbackRenderer::capture($item, $this->configuredExitCode(), $this->production, $target === null || $target instanceof SilentHandler);
            if ($target instanceof CaptureHandler) {
                $target->remember($fallback);
            }
            return $fallback;
        }
    }

    /**
     * Deliver the selected result using the owner's listeners and exit policy.
     * @param ExceptionItem $item Original error being delivered.
     * @param HandlerInterface|AbstractHandlerInterface|null $target Selected handler, or null for a stop.
     * @param HttpMessagingInterface|null $http Original message context.
     * @param bool $emit True to emit and request exit when configured.
     * @param bool $applyExitWithoutBody True for redirects and native fatal errors.
     * @param bool $shutdown True for a native fatal shutdown error.
     * @return CapturedError Result and intended process status.
     * @throws DispatchUnavailable If a raw handler would have to execute during capture.
     * @throws Throwable If selection, formatting, notification, or emission fails.
     */
    private function deliver(
        ExceptionItem $item,
        HandlerInterface|AbstractHandlerInterface|null $target,
        ?HttpMessagingInterface $http,
        bool $emit,
        bool $applyExitWithoutBody,
        bool $shutdown
    ): CapturedError {
        $exitCode = $this->configuredExitCode();
        if ($target === null) {
            $this->lastHandledItem = $item;
            $this->notifyListeners($item, $http, null);
            if ($emit && $exitCode !== null) {
                $this->runtime->terminate($exitCode);
            }
            return new CapturedError($item, '', null, $exitCode);
        }

        $canCompose = $target instanceof AbstractHandler && $target->supportsComposition();
        if (!$canCompose && !$emit) {
            throw new DispatchUnavailable('This Blunder handler does not support capture without output.');
        }
        if (!$canCompose && $this->production) {
            $target = new PlainTextHandler();
            $canCompose = true;
        }
        $this->lastHandledItem = $item;

        if (!$canCompose || !$target instanceof AbstractHandler) {
            $this->notifyListeners($item, $http, null);
            $exception = $item->getException();
            if ($shutdown && $target === $this->handler) {
                $this->handler->shutdownHandler();
            } elseif ($target instanceof AbstractHandler) {
                $target->dispatchWithoutExit($exception);
            } else {
                $target->exceptionHandler($exception);
            }
            if ($exitCode !== null) {
                $this->runtime->terminate($exitCode);
            }
            return new CapturedError($item, '', null, $exitCode);
        }

        $result = $target->guarded(fn () => $target->withHttpContext($http, function () use ($target, $item, $emit, $exitCode): CapturedError {
            $report = $target->composeError($item, $this->production, $exitCode, $this->varyAccept);
            return $target->deliverError($report, $emit, $this->notifyListeners(...));
        }));

        $requestedExit = $result->exitCode;
        if ($applyExitWithoutBody && !$target instanceof CaptureHandler) {
            $requestedExit = $exitCode;
        }
        if ($emit && $requestedExit !== null) {
            $this->runtime->terminate($requestedExit);
        }
        return $result;
    }

    /**
     * Select the latest terminal stack entry, falling back to the configured base handler.
     * @param ExceptionItem $item Error supplied to each stack callback.
     * @param HttpMessagingInterface|null $http Original message context supplied to stack observers.
     * @param HandlerInterface|null $redirect Severity handler used instead of the base fallback when available.
     * @return HandlerInterface|AbstractHandlerInterface|null Handler to deliver, or null for an explicit stop.
     * @throws Throwable If a stack callback throws while deciding whether to continue.
     */
    private function selectHandler(ExceptionItem $item, ?HttpMessagingInterface $http, ?HandlerInterface $redirect): HandlerInterface|AbstractHandlerInterface|null
    {
        foreach (array_reverse($this->handlers) as $handler) {
            if ($handler instanceof HandlerInterface) {
                return $handler;
            }
            if ($handler($item, $http) === HandlerDecision::Stop) {
                return null;
            }
        }
        return $redirect ?? $this->handler;
    }

    /**
     * Notify each Run listener with the same original error and optional prepared response.
     * @param ExceptionItem $item Original reported item.
     * @param HttpMessagingInterface|null $http Original message context, if one is available.
     * @param ResponseInterface|null $response Prepared response, if the handler produced one.
     * @return void
     * @throws Throwable If a listener throws. The remaining listeners are skipped for this dispatch.
     */
    private function notifyListeners(ExceptionItem $item, ?HttpMessagingInterface $http, ?ResponseInterface $response): void
    {
        foreach ($this->listeners as $listener) {
            $listener($item, $http, $response);
        }
    }

    /**
     * Read the exit status currently set on the base handler or the external handler adapter.
     * @return int|null Process exit status, or null to continue.
     */
    private function configuredExitCode(): ?int
    {
        return $this->handler instanceof AbstractHandler ? $this->handler->getConfiguredExitCode() : $this->exitCode;
    }

    /**
     * Invoke a renderer once and use a bounded diagnostic if rendering fails or re-enters.
     *
     * @param Throwable $exception Original exception or native fatal error.
     * @param Closure(): void $callback Calls the handler with the original error information.
     * @param bool $shutdown Let PHP retain its status at shutdown or let an immediate diagnostic return when no exit was configured.
     * @return void
     */
    private function renderGuarded(Throwable $exception, Closure $callback, bool $shutdown = false): void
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
     * @param bool $shutdown Let PHP retain its status at shutdown or let an immediate diagnostic return when no exit was configured.
     * @param bool $handlerFailed False when memory exhaustion prevented calling the handler.
     * @return void
     */
    private function reportFallback(Throwable $exception, bool $shutdown, bool $handlerFailed = true): void
    {
        if (!$this->fallbackReported) {
            $this->fallbackReported = true;
            FallbackRenderer::write($exception, $handlerFailed, $this->production);
        }
        $exitCode = $this->configuredExitCode();
        if ($exitCode !== null) {
            $this->runtime->terminate($exitCode);
        } elseif (!$shutdown) {
            $this->runtime->terminate(1);
        }
    }

}

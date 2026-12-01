<?php

/**
 * Class AbstractHandler
 *
 * Base class for all Blunder error handlers. Implements core logic for capturing,
 * redirecting, formatting, and emitting exceptions and errors using PSR-7 messaging.
 *
 * Provides default implementations for shutdown handling, error/exception management,
 * event triggering, and severity masking. Supports redirect-able error types and custom
 * exit codes. Intended to be extended by specific output handlers (e.g. JSON, HTML, etc.).
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use BadMethodCallException;
use Closure;
use LogicException;
use MaplePHP\Blunder\CapturedError;
use MaplePHP\Blunder\Enums\BlunderErrorType;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Support\DispatchUnavailable;
use MaplePHP\Blunder\Support\ErrorResponse;
use MaplePHP\Blunder\Support\FallbackRenderer;
use MaplePHP\Blunder\Support\HandlerFactory;
use MaplePHP\Blunder\Support\HttpStatusResolver;
use MaplePHP\Blunder\Support\NativePhpRuntime;
use MaplePHP\Blunder\Support\PhpResponseOutput;
use MaplePHP\Blunder\Support\PreparedHttpMessaging;
use MaplePHP\Blunder\Support\ProductionRenderer;
use MaplePHP\Blunder\Support\ResponseEmitter;
use MaplePHP\Blunder\Support\ResponseOutput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

abstract class AbstractHandler implements AbstractHandlerInterface
{
    /**
     * Maximum trace depth (memory improvement)
     * @var int
     */
    protected const MAX_TRACE_LEVEL = 40;

    /** @var string */
    protected const CONTENT_TYPE = 'text/html; charset=utf-8';

    protected ?int $exitCode = null;
    protected bool $enabledTraceLines = true;
    protected ?string $projectRoot = null;
    protected bool $production = false;

    protected bool $throwException = true;
    protected ?Throwable $exception = null;
    protected ?HttpMessagingInterface $http = null;
    protected ?Closure $eventCallable = null;
    /** @var list<Closure> */
    private array $eventListeners = [];
    protected ?SeverityLevelPool $severityLevelPool = null;
    protected int $severity = E_ALL;
    private ?HttpMessagingInterface $dispatchHttp = null;
    /** @var (Closure(ExceptionItem, ?HttpMessagingInterface, ?ResponseInterface): void)|null */
    private ?Closure $runNotification = null;
    /** @var (Closure(Throwable, ?HandlerInterface): void)|null */
    private ?Closure $errorRoute = null;
    private bool $exitDeferred = false;
    private static bool $rendering = false;

    /**
     * Sets the exit code to be used when an error occurs.
     * If you want Blunder to trigger a specific exit code on error,
     * specify the code using this method.
     *
     * @param int|bool|null $code The exit code to use.
     * @return $this
     */
    #[\Override]
    public function setExitCode(int|null|bool $code): self
    {
        if (is_bool($code)) {
            $code = ($code === false) ? null : 1;
        }
        $this->exitCode = $code;
        return $this;
    }

    /**
     * Read the exit status currently configured on this handler.
     * @return int|null The exit status, or null when exit is disabled.
     */
    public function getConfiguredExitCode(): ?int
    {
        return $this->exitCode;
    }

    /**
     * Configure whether direct formatter helpers may reveal exception details.
     * @param bool $production True for generic reports.
     * @return void
     * @internal
     */
    final public function setProductionMode(bool $production): void
    {
        $this->production = $production;
    }

    /**
     * Will enable trance lines
     * @param bool $enable
     * @return $this
     */
    public function enableTraceLines(bool $enable): self
    {
        $this->enabledTraceLines = $enable;
        return $this;
    }

    /**
     * Shorten paths within a project and confine source excerpts to that directory.
     * @param string|null $projectRoot Project directory, or null to use the handler's default path behavior.
     * @return $this
     */
    public function setProjectRoot(?string $projectRoot): self
    {
        $this->projectRoot = $projectRoot;
        return $this;
    }


    /**
     * Get the max trace level
     *
     * @return int
     */
    protected function getMaxTraceLevel(): int
    {
        return ($this->enabledTraceLines) ? static::MAX_TRACE_LEVEL : 0;
    }

    /**
     * Register a listener that runs before Blunder emits an error response.
     * @param Closure $event Receives the error item and original HTTP context, which may be null for silent errors.
     *                       Built-in handlers also pass the prepared PSR-7 response when they format a body.
     * @return void
     */
    #[\Override]
    public function event(Closure $event): void
    {
        $this->eventCallable = $event;
        $this->eventListeners[] = $event;
    }

    /**
     * Inherit your PSR-7 HTTP message instance instead of creating a new one
     * @param HttpMessagingInterface $http
     * @return void
     */
    #[\Override]
    public function setHttp(HttpMessagingInterface $http): void
    {
        $this->http = $http;
    }

    /**
     * Get the HTTP context for the current error or the configured context outside dispatch.
     * @return HttpMessagingInterface Context supplying the response, request, and streams.
     */
    #[\Override]
    public function getHttp(): HttpMessagingInterface
    {
        return $this->dispatchHttp ?? ($this->http ??= new HttpMessaging());
    }

    /**
     * Read the original HTTP context without creating a default for silent delivery.
     * @return HttpMessagingInterface|null The original context, when configured or previously created.
     * @internal
     */
    final public function getConfiguredHttp(): ?HttpMessagingInterface
    {
        return $this->http;
    }

    /**
     * Identify a formatter that can be composed without calling a legacy rendering override.
     * @return bool True for the built-in formatters with controlled output.
     * @internal
     */
    final public function supportsComposition(): bool
    {
        return in_array($this::class, [
            CaptureHandler::class, CliHandler::class, HtmlHandler::class, JsonHandler::class,
            NotAcceptableHandler::class, PlainTextHandler::class, SilentHandler::class,
            TextHandler::class, XmlHandler::class,
        ], true);
    }

    /**
     * Let a Run apply its own exit policy around a legacy handler.
     * @param Throwable $exception The exception to pass to the legacy handler.
     * @return void
     * @internal
     */
    final public function dispatchWithoutExit(Throwable $exception): void
    {
        $previous = $this->exitDeferred;
        $this->exitDeferred = true;
        try {
                $this->exceptionHandler($exception);
        } finally {
            $this->exitDeferred = $previous;
        }
    }

    /**
     * Run a handler operation with an inherited HTTP context for one dispatch.
     * @template TResult
     * @param HttpMessagingInterface|null $http Run's original context, or null to retain the handler context.
     * @param Closure(): TResult $operation Operation that uses the scoped context.
     * @return TResult The operation's result.
     * @internal
     */
    final public function withHttpContext(?HttpMessagingInterface $http, Closure $operation): mixed
    {
        if ($http === null) {
            return $operation();
        }
        $original = $this->http;
        $this->http = $http;
        try {
            return $operation();
        } finally {
            $this->http = $original;
        }
    }

    /**
     * Will get valid stream
     *
     * @param mixed|null $stream
     * @param string $permission
     * @return StreamInterface
     */
    final protected function getStream(mixed $stream = null, string $permission = "r+"): StreamInterface
    {
        $http = $this->dispatchHttp ?? $this->http;
        if ($http === null) {
            throw new BadMethodCallException("You Must initialize the stream before calling this method");
        }
        return $http->stream($stream, $permission);
    }

    /**
     * Get exception if has been initiated
     *
     * @return Throwable|null
     */
    public function getException(): ?Throwable
    {
        return $this->exception;
    }

    /**
     * Set expected severity mask
     * @param SeverityLevelPool $severity
     * @return self
     */
    #[\Override]
    final public function setSeverity(SeverityLevelPool $severity): self
    {
        $this->severityLevelPool = $severity;
        $this->severity = $this->severityLevelPool->getSeverityLevelMask();
        return $this;
    }

    /**
     * Main error handler script
     *
     * @param int $errNo
     * @param string $errStr
     * @param string $errFile
     * @param int $errLine
     * @param array $context
     * @return bool
     * @throws Throwable
     */
    #[\Override]
    public function errorHandler(int $errNo, string $errStr, string $errFile, int $errLine = 0, array $context = []): bool
    {
        if (($errNo & error_reporting()) === 0) {
            return false;
        }
        if ($this->severityLevelPool?->isSilenced($errFile, $errNo) === true) {
            return true;
        }

        $redirectHandler = $this->redirectExceptionHandler($errNo, $errStr, $errFile, $errLine, $context);
        if ($redirectHandler !== null) {
            return $redirectHandler;
        }

        $exception = new BlunderErrorException($errStr, 0, $errNo, $errFile, $errLine);
        if (($errNo === E_DEPRECATED || $errNo === E_USER_DEPRECATED) && $this->collectDeprecation($exception)) {
            return true;
        }

        // PHP 8.4 raises its deprecation before the E_USER_ERROR itself. Let PHP report an unredirected notice.
        if ($errNo === E_DEPRECATED && str_starts_with($errStr, 'Passing E_USER_ERROR to trigger_error() is deprecated')) {
            return false;
        }

        $this->exception = $exception;
        if ($this->throwException) {
            try {
                $exception->setPrettyMessage($this->production ? ProductionRenderer::message() : $this->getErrorMessage($exception));
            } catch (Throwable) {
                // Preserve the catchable PHP error if an optional pretty message cannot be produced.
            }
            throw $exception;
        }

        if ($this->errorRoute === null) {
            $this->exceptionHandler($exception);
        } else {
            ($this->errorRoute)($exception, null);
        }
        return true;
    }

    /**
     * Record a deprecation in the severity pool when collection is enabled.
     * @param BlunderErrorException $exception Converted PHP deprecation.
     * @return bool True when the collector consumed the diagnostic.
     */
    private function collectDeprecation(BlunderErrorException $exception): bool
    {
        $pool = $this->severityLevelPool;
        return $pool !== null && $pool->recordDeprecation(new ExceptionItem($exception, $pool));
    }

    /**
     * Apply the usual PHP error policy and route immediate handling through the owning Run.
     * @param int $severity PHP error level.
     * @param string $message Error message supplied by PHP.
     * @param string $file Error origin file.
     * @param int $line Error origin line.
     * @param Closure(Throwable, ?HandlerInterface): void $route Receives the error and an optional redirect target.
     * @return bool False delegates to PHP. True consumes the error.
     * @throws Throwable If the error policy converts the warning into a catchable exception.
     * @internal
     */
    final public function routeError(int $severity, string $message, string $file, int $line, Closure $route): bool
    {
        $previous = $this->errorRoute;
        $this->errorRoute = $route;
        try {
            return $this->errorHandler($severity, $message, $file, $line);
        } finally {
            $this->errorRoute = $previous;
        }
    }

    /**
     * Render an exception once and report the original error if the renderer fails.
     *
     * @param Throwable $exception The exception to render.
     * @return void
     * @throws LogicException If invoked from another active renderer.
     */
    #[\Override]
    public function exceptionHandler(Throwable $exception): void
    {
        if (self::$rendering) {
            throw new LogicException('Blunder is already rendering an exception.');
        }

        try {
            $this->guarded(fn () => $this->renderException($exception));
        } catch (Throwable $failure) {
            if ($this->exitDeferred) {
                throw $failure;
            }
            FallbackRenderer::write($exception, production: $this->production);
            $this->sendExitCode();
        }
    }

    /**
     * Run one built-in operation without allowing recursive rendering.
     * @template TResult
     * @param Closure(): TResult $operation Formatting or delivery operation.
     * @return TResult The operation's result.
     * @throws LogicException If invoked from another built-in render.
     * @internal
     */
    final public function guarded(Closure $operation): mixed
    {
        if (self::$rendering) {
            throw new DispatchUnavailable('Blunder is already rendering an exception.');
        }
        self::$rendering = true;
        try {
            return $operation();
        } finally {
            self::$rendering = false;
        }
    }

    /**
     * Render an exception from within the guarded dispatch.
     *
     * @param Throwable $exception Exception provided by the caller or PHP.
     * @return void
     * @throws LogicException If the handler implements neither rendering entry point.
     * @throws Throwable If formatting, response preparation, or emission fails.
     */
    protected function renderException(Throwable $exception): void
    {
        $item = new ExceptionItem($exception, $this->severityLevelPool);
        $report = $this->composeError($item, $this->production, $this->exitCode);
        $this->deliverError($report, true);
        if ($report->exitCode !== null) {
            $this->sendExitCode();
        }
    }

    /**
     * Format the report without notifying listeners or performing output.
     * @param ExceptionItem $item Error to format.
     * @param bool $production True to bypass diagnostic formatters.
     * @return string Formatted body, or an empty string for a silent handler.
     * @internal
     */
    final public function formatOnly(ExceptionItem $item, bool $production): string
    {
        if (!$this->willFormatError($item) || ($production && $this instanceof SilentHandler)) {
            return '';
        }
        $status = $this->responseStatus($item, $this->getHttp()->response()->getStatusCode());
        return ($production ? $this->formatProduction($status) : $this->formatForStatus($item, $status)) ?? '';
    }

    /**
     * Prepare an error result with the intended output and exit policy.
     * @param ExceptionItem $item Error to report.
     * @param bool $production True to use generic formatting and headers.
     * @param int|null $exitCode Exit code supplied by the owning dispatch, or null to continue.
     * @param bool $varyAccept True to add Accept to the response's existing Vary values.
     * @return CapturedError Body, response and intended exit status, without dispatching them.
     * @internal
     */
    final public function composeError(ExceptionItem $item, bool $production, ?int $exitCode, bool $varyAccept = false): CapturedError
    {
        if (!$this->willFormatError($item) || ($production && $this instanceof SilentHandler)) {
            return new CapturedError($item, '', null, null);
        }
        $source = $this->getHttp()->response();
        $status = $this->responseStatus($item, $source->getStatusCode());
        $body = $production ? $this->formatProduction($status) : $this->formatForStatus($item, $status);
        if ($body === null) {
            return new CapturedError($item, '', null, null);
        }
        $response = ErrorResponse::prepare($source, $body, $this->getContentType(), $status, $production);
        if (!$production || $this instanceof NotAcceptableHandler) {
            $response = $this->prepareResponse($response);
        }
        if ($varyAccept) {
            $response = HandlerFactory::varyByAccept($response);
        }
        return new CapturedError($item, $body, $response, $this instanceof CaptureHandler ? null : $exitCode);
    }

    /**
     * Notify listeners and optionally emit a prepared report without applying its exit status.
     * @param CapturedError $report Prepared error data.
     * @param bool $emit True to send body and headers to the configured output.
     * @param (Closure(ExceptionItem, ?HttpMessagingInterface, ?ResponseInterface): void)|null $notify Owning Run's listeners.
     * @return CapturedError The report, refreshed after listeners for captured delivery.
     * @internal
     */
    final public function deliverError(CapturedError $report, bool $emit, ?Closure $notify = null): CapturedError
    {
        $this->runNotification = $notify;
        if ($report->response !== null) {
            $this->dispatchHttp = new PreparedHttpMessaging($this->getHttp(), $report->response);
        }
        try {
            if ($emit && $report->response !== null && !$this instanceof CaptureHandler) {
                $this->emitter($report->item);
            } else {
                $this->dispatchEvent($report->item, $this->http, $report->response);
                $report = $report->refreshBody();
            }
            if ($this instanceof CaptureHandler) {
                $this->remember($report);
            }
            return $report;
        } finally {
            $this->dispatchHttp = null;
            $this->runNotification = null;
        }
    }

    /**
     * Decide whether this formatter needs a response context for the error.
     * @param ExceptionItem $item Error about to be formatted.
     * @return bool True when this handler prepares a response.
     */
    protected function willFormatError(ExceptionItem $item): bool
    {
        return true;
    }

    /**
     * Select the response status before formatting its content.
     * @param ExceptionItem $item Error whose status contract may supply a code.
     * @param int $originalStatus HTTP status of the configured response.
     * @return int Effective HTTP status for this report.
     */
    protected function responseStatus(ExceptionItem $item, int $originalStatus): int
    {
        return HttpStatusResolver::resolve($item->getException(), $originalStatus);
    }

    /**
     * Format an error using the selected HTTP status when the format needs it.
     * @param ExceptionItem $item Error data to format.
     * @param int $status Effective HTTP status.
     * @return string|null Formatted body, or null for a silent response.
     */
    protected function formatForStatus(ExceptionItem $item, int $status): ?string
    {
        return $this->formatException($item);
    }

    /**
     * Format a public response without calling any diagnostic formatter.
     * @param int $status Effective HTTP status.
     * @return string Generic message matching this handler's media type.
     */
    protected function formatProduction(int $status): string
    {
        return ProductionRenderer::format($this->getContentType(), $status);
    }

    /**
     * Format an error without emitting it or calling listeners.
     *
     * @param ExceptionItem $exception Error data to format.
     * @return string|null Formatted body, or null when only the event should run.
     * @throws LogicException If a subclass uses the built-in dispatch but provides no formatter.
     */
    protected function formatException(ExceptionItem $exception): ?string
    {
        throw new LogicException('The Blunder handler does not implement a renderer.');
    }

    /**
     * Return the media type used for a formatted error body.
     * @return string Content-Type field value.
     */
    protected function getContentType(): string
    {
        return static::CONTENT_TYPE;
    }

    /**
     * Add format-specific headers to the prepared response before listeners inspect it.
     * @param ResponseInterface $response Error response with its own rendered body.
     * @return ResponseInterface Prepared response to pass to the listener and emitter.
     */
    protected function prepareResponse(ResponseInterface $response): ResponseInterface
    {
        return $response;
    }

    /**
     * Select where the formatted response is sent.
     * @return ResponseOutput Output sink for headers and body chunks.
     */
    protected function getResponseOutput(): ResponseOutput
    {
        return new PhpResponseOutput();
    }

    /**
     * Handle the errorHandler or redirect to PHP error to a new handler or
     *
     * @param int $errNo
     * @param string $errStr
     * @param string $errFile
     * @param int $errLine
     * @param array $context
     * @return bool|null
     * @throws Throwable If the redirect callback throws.
     */
    public function redirectExceptionHandler(
        int $errNo,
        string $errStr,
        string $errFile,
        int $errLine = 0,
        array $context = []
    ): null|bool {
        if ($this->severityLevelPool && $this->severityLevelPool->hasRemovedSeverity($errNo)) {
            $redirectCall = $this->severityLevelPool->getRedirectCall();
            if ($redirectCall !== null) {
                $ret = $redirectCall($errNo, $errStr, $errFile, $errLine, $context);
                if ($ret !== null) {
                    if ($ret instanceof HandlerInterface) {
                        $exception = new BlunderErrorException($errStr, 0, $errNo, $errFile, $errLine);
                        if ($this->errorRoute === null) {
                            $this->renderRedirect($ret, $exception);
                        } else {
                            ($this->errorRoute)($exception, $ret);
                        }
                        return true;
                    }
                    return !!$ret;
                }
            }
        }
        return null;
    }

    /**
     * Render a native fatal error that belongs to this handler.
     *
     * @return void
     * @throws Throwable
     */
    #[\Override]
    public function shutdownHandler(): void
    {
        $error = error_get_last();
        $pool = $this->severityLevelPool;
        if ($error === null || !BlunderErrorType::isFatalLevel($error['type']) || ($error['type'] & error_reporting()) === 0 ||
            ($error['type'] & ($pool?->getSeverityLevelMask() ?? $this->severity)) === 0) {
            return;
        }
        if ($pool !== null && ($pool->hasRemovedSeverity($error['type']) || $pool->isSilenced($error['file'], $error['type']))) {
            return;
        }

        $this->exception = new BlunderErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']);
        $this->exceptionHandler($this->exception);
        $this->sendExitCode();
    }

    /**
     * Render with the selected handler and then apply the original handler's exit code.
     *
     * @param HandlerInterface $handler Alternate handler selected by the redirect callback.
     * @param BlunderErrorException $exception The error passed to the alternate handler.
     * @return void
     */
    private function renderRedirect(HandlerInterface $handler, BlunderErrorException $exception): void
    {
        if ($this->production && (!$handler instanceof self || !$handler->supportsComposition())) {
            $handler = new PlainTextHandler();
        }
        try {
            if ($handler instanceof self) {
                $previousMode = $handler->production;
                $handler->production = $this->production || $previousMode;
                try {
                    $handler->dispatchWithoutExit($exception);
                } finally {
                    $handler->production = $previousMode;
                }
            } else {
                $handler->exceptionHandler($exception);
            }
        } catch (Throwable) {
            FallbackRenderer::write($exception, production: $this->production);
        }
        $this->sendExitCode();
    }

    /**
     * Emit the current response, including a raw response supplied by an overriding handler.
     *
     * The listener runs before the status, headers, or body are emitted so a listener failure can fall back cleanly.
     *
     * @param ExceptionItem $exceptionItem Data supplied to the error listener.
     * @return void
     */
    protected function emitter(ExceptionItem $exceptionItem): void
    {
        $http = $this->getHttp();
        $this->dispatchEvent($exceptionItem, $this->http, $this->dispatchHttp?->response());
        (new ResponseEmitter($this->getResponseOutput()))->emit(
            $http->response(),
            $http->request()->getMethod(),
            $this->dispatchHttp !== null
        );
        if ($this->dispatchHttp === null) {
            $this->sendExitCode();
        }
    }

    /**
     * Notify the registered listener with the error and its HTTP context.
     *
     * @param ExceptionItem $item Error data supplied to the listener.
     * @param HttpMessagingInterface|null $http Original configured context, or null when none was needed.
     * @param ResponseInterface|null $response The new response, omitted when no response was prepared.
     * @return void
     */
    private function dispatchEvent(ExceptionItem $item, ?HttpMessagingInterface $http, ?ResponseInterface $response = null): void
    {
        $listeners = $this->eventListeners;
        if ($this->eventCallable !== null && !in_array($this->eventCallable, $listeners, true)) {
            $listeners[] = $this->eventCallable;
        }
        foreach ($listeners as $listener) {
            $listener($item, $http, $response);
        }
        $this->runNotification?->__invoke($item, $http, $response);
    }

    /**
     * Will send an exit code if specified
     *
     * @return void
     */
    protected function sendExitCode(): void
    {
        if ($this->exitCode !== null && !$this->exitDeferred) {
            (new NativePhpRuntime())->terminate($this->exitCode);
        }
    }

    /**
     * Generate error message (placeholder)
     *
     * @param ExceptionItem|Throwable $exception
     * @return string
     */
    protected function getErrorMessage(ExceptionItem|Throwable $exception): string
    {
        return "";
    }

    /**
     * This will clean all active output buffers
     *
     * @return void
     */
    final public function cleanOutputBuffers(): void
    {
        while (ob_get_level() > 0) {
            $flags = ob_get_status()['flags'] ?? 0;
            if (!is_int($flags) || ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                return;
            }
            ob_end_clean();
        }
    }
}

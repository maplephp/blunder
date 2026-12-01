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
use MaplePHP\Blunder\Enums\BlunderErrorType;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Support\ErrorResponse;
use MaplePHP\Blunder\Support\FallbackRenderer;
use MaplePHP\Blunder\Support\PhpResponseOutput;
use MaplePHP\Blunder\Support\PreparedHttpMessaging;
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

    protected bool $throwException = true;
    protected ?Throwable $exception = null;
    protected ?HttpMessagingInterface $http = null;
    protected ?Closure $eventCallable = null;
    protected ?SeverityLevelPool $severityLevelPool = null;
    protected int $severity = E_ALL;
    private ?HttpMessagingInterface $dispatchHttp = null;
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

        // PHP 8.4 raises its deprecation before the E_USER_ERROR itself. Let PHP report an unredirected notice.
        if ($errNo === E_DEPRECATED && str_starts_with($errStr, 'Passing E_USER_ERROR to trigger_error() is deprecated')) {
            return false;
        }

        $exception = $this->exception = new BlunderErrorException($errStr, 0, $errNo, $errFile, $errLine);
        if ($this->throwException) {
            try {
                $exception->setPrettyMessage($this->getErrorMessage($exception));
            } catch (Throwable) {
                // Preserve the catchable PHP error if an optional pretty message cannot be produced.
            }
            throw $exception;
        }

        $this->exceptionHandler($exception);
        return true;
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

        self::$rendering = true;
        try {
            $this->renderException($exception);
        } catch (Throwable $failure) {
            if ($this->exitDeferred) {
                throw $failure;
            }
            FallbackRenderer::write($exception);
            $this->sendExitCode();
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
        $item = new ExceptionItem($exception);
        $formatted = $this->formatException($item);
        if ($formatted === null) {
            $this->dispatchEvent($item, $this->http);
            return;
        }

        $http = $this->getHttp();
        $response = $this->prepareResponse(ErrorResponse::prepare($http->response(), $formatted, $this->getContentType()));
        $this->dispatchHttp = new PreparedHttpMessaging($http, $response);
        try {
            $this->emitter($item);
        } finally {
            $this->dispatchHttp = null;
        }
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
                        $this->renderRedirect($ret, $exception);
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
        $previousExitDeferred = $handler instanceof self && $handler->exitDeferred;
        if ($handler instanceof self) {
            $handler->exitDeferred = true;
        }
        try {
            $handler->exceptionHandler($exception);
        } catch (Throwable) {
            FallbackRenderer::write($exception);
        } finally {
            if ($handler instanceof self) {
                $handler->exitDeferred = $previousExitDeferred;
            }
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
        $this->sendExitCode();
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
        if ($response === null) {
            $this->eventCallable?->__invoke($item, $http);
        } else {
            $this->eventCallable?->__invoke($item, $http, $response);
        }
    }

    /**
     * Will send an exit code if specified
     *
     * @return void
     */
    protected function sendExitCode(): void
    {
        if ($this->exitCode !== null && !$this->exitDeferred) {
            exit($this->exitCode);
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

<?php

namespace MaplePHP\Blunder\Support;

use Closure;
use ReflectionMethod;

/**
 * Native PHP operations used to install callbacks, restore ownership, and request exit.
 * @internal
 */
abstract class PhpRuntime
{
    /**
     * Identify runtimes that share PHP's native callback stack and shutdown trampoline.
     * Subclasses opting into a different shutdown registration use their own registry by default.
     * @return bool True when this runtime uses the native PHP callback registry.
     */
    public function usesNativeCallbacks(): bool
    {
        return (new ReflectionMethod($this, 'registerShutdown'))->getDeclaringClass()->getName() === self::class;
    }

    /**
     * Install an error callback and return the previous PHP callback.
     * @param Closure(int, string, string, int): mixed $handler Receives severity, message, file, and line.
     *     Returning false delegates to PHP. Other returned values consume the diagnostic.
     * @param int $mask Severity bits enabled for the callback. Defaults to all.
     * @return callable|null Previous callback, or null if PHP used its default.
     */
    public function setErrorHandler(Closure $handler, int $mask = E_ALL): ?callable
    {
        return set_error_handler($handler, $mask);
    }

    /**
     * Install an exception callback and return the previous PHP callback.
     * @param Closure(\Throwable): void $handler Callback receiving an uncaught exception.
     * @return callable|null Previous callback, or null if PHP used its default.
     */
    public function setExceptionHandler(Closure $handler): ?callable
    {
        return set_exception_handler($handler);
    }

    /**
     * Restore the previous PHP error callback and its severity mask.
     * @return void
     */
    public function restoreErrorHandler(): void
    {
        restore_error_handler();
    }

    /**
     * Restore the previous PHP exception callback.
     * @return void
     */
    public function restoreExceptionHandler(): void
    {
        restore_exception_handler();
    }

    /**
     * Register a callback that PHP invokes during shutdown.
     * @param Closure(): void $callback Shutdown callback.
     * @return void
     */
    public function registerShutdown(Closure $callback): void
    {
        register_shutdown_function($callback);
    }

    /**
     * Request process termination with a specific exit status.
     * @param int $status Code returned to the calling process.
     * @return void
     */
    public function terminate(int $status): void
    {
        exit($status);
    }
}

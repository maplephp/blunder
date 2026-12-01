<?php

/**
 * Interface AbstractHandlerInterface
 *
 * Defines the contract for all Blunder error handlers. Ensures consistent support
 * for exception handling, error handling, shutdown behavior, severity masking,
 * PSR-7 HTTP messaging, and event-based callbacks.
 *
 * Intended to be implemented by base handler classes such as AbstractHandler,
 * and extended by concrete output handlers like HtmlHandler, JsonHandler, etc.
 *
 * @package    MaplePHP\Blunder\Interfaces
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Interfaces;

use Closure;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\SeverityLevelPool;
use Psr\Http\Message\ResponseInterface;
use Throwable;

interface AbstractHandlerInterface
{
    /**
     * Configure the HTTP messages used to report errors.
     * @param HttpMessagingInterface $http Original request, response, and stream context to use.
     * @return void
     */
    public function setHttp(HttpMessagingInterface $http): void;

    /**
     * Access the HTTP messages available during rendering.
     * @return HttpMessagingInterface Current request, response, and stream context.
     */
    public function getHttp(): HttpMessagingInterface;

    /**
     * Handle an exception or an error converted to an exception.
     * @param Throwable $exception Original exception to report.
     * @return void
     * @throws Throwable If the handler cannot render or dispatch the exception.
     */
    public function exceptionHandler(Throwable $exception): void;

    /**
     * Apply the error policy for a PHP diagnostic.
     * @param int $errNo PHP error severity constant.
     * @param string $errStr Diagnostic message supplied by PHP.
     * @param string $errFile File where the error occurred.
     * @param int $errLine One-based line number where the error occurred.
     * @return mixed False delegates to PHP. Other returned values consume the diagnostic.
     * @throws Throwable If the handler turns the error into a catchable exception or its dispatch fails.
     */
    public function errorHandler(int $errNo, string $errStr, string $errFile, int $errLine): mixed;

    /**
     * Handle an eligible native fatal error at shutdown.
     * @return void
     * @throws Throwable If the implementation cannot report the fatal error.
     */
    public function shutdownHandler(): void;

    /**
     * Register a callback for handled errors.
     * @param Closure(ExceptionItem, ?HttpMessagingInterface, ?ResponseInterface): mixed $event Listener receiving the error item,
     *     the original HTTP context when available, and the prepared response when one exists. Its return value is ignored.
     * @return void
     */
    public function event(Closure $event): void;

    /**
     * Configure the severity and filtering policy for PHP errors.
     * @param SeverityLevelPool $severity Pool supplying level, redirect, and silence rules.
     * @return self The configured handler.
     */
    public function setSeverity(SeverityLevelPool $severity): self;

    /**
     * Configure the process status requested when a report terminates execution.
     *
     * @param int|bool|null $code Integer process status, true for 1, or null or false to disable explicit exit.
     * @return $this
     */
    public function setExitCode(int|null|bool $code): self;
}

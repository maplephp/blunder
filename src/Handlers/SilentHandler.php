<?php

/**
 * Class SilentHandler
 *
 * Silently handles all non-fatal exceptions without outputting them,
 * while still allowing them to be captured via the event callback mechanism.
 * Fatal errors can optionally be shown using the constructor flag.
 *
 * Useful for production environments or unit tests where non-critical
 * errors should not interrupt the application flow but still be traceable.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;

final class SilentHandler extends TextHandler implements HandlerInterface
{
    protected bool $showFatalErrors;
    protected bool $enabledTraceLines = false;

    /**
     * Keep reporting errors to the event listener while suppressing normal output.
     * @param bool $showFatalErrors True to format an error body for fatal errors.
     * @return void
     */
    public function __construct(bool $showFatalErrors = false)
    {
        // I am turning off thrown exception and make regular call to exceptionHandler
        $this->throwException = false;
        $this->showFatalErrors = $showFatalErrors;
    }

    /**
     * Format fatal errors only when configured to display them.
     *
     * @param ExceptionItem $exception Error data to inspect.
     * @return string|null The fatal error report, or null for event-only dispatch.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): ?string
    {
        return $this->willFormatError($exception) ? parent::formatException($exception) : null;
    }

    /**
     * Decide whether this silent handler should format a fatal error in development.
     * @param ExceptionItem $item Reported error.
     * @return bool True only when fatal output is enabled and the error should be displayed.
     */
    #[\Override]
    protected function willFormatError(ExceptionItem $item): bool
    {
        return $this->showFatalErrors && ($item->isLevelFatal() || $item->getStatus() === 'error');
    }
}

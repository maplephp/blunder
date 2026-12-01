<?php

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\CapturedError;
use MaplePHP\Blunder\ExceptionItem;

/** Retains the latest plain-text report for programmatic inspection. */
final class CaptureHandler extends TextHandler
{
    protected const CONTENT_TYPE = 'text/plain; charset=utf-8';

    private ?CapturedError $lastCaptured = null;

    /**
     * Retrieve the most recent report delivered to this handler.
     * @return CapturedError|null Captured report or null before the first error.
     */
    public function getLastCapturedError(): ?CapturedError
    {
        return $this->lastCaptured;
    }

    /**
     * Retain the report for the caller instead of emitting it.
     * @param CapturedError $report Prepared report, including its response and exception item.
     * @return void
     * @internal
     */
    public function remember(CapturedError $report): void
    {
        $this->lastCaptured = $report;
    }

    /**
     * Build the captured body as a plain-text report.
     * @param ExceptionItem $exception Exception data to format.
     * @return string Plain-text error report.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        return $this->getErrorMessage($exception);
    }
}

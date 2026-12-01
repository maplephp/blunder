<?php

namespace MaplePHP\Blunder\Interfaces;

use MaplePHP\Blunder\ExceptionItem;

/**
 * Provides an optional solution for a debug error page.
 */
interface SolutionProviderInterface
{
    /**
     * Suggest a solution for the current exception.
     *
     * @param ExceptionItem $exception Exception being displayed.
     * @return string|null Plain text guidance, or null to let the next provider try.
     */
    public function getSolution(ExceptionItem $exception): ?string;
}

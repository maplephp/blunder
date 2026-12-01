<?php

namespace MaplePHP\Blunder\Interfaces;

/**
 * Supplies a solution message directly from an exception.
 */
interface SolutionInterface
{
    /**
     * Get guidance for handling the exception.
     *
     * @return string|null Plain text guidance, or null when the exception has none.
     */
    public function getSolution(): ?string;
}

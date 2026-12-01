<?php

namespace MaplePHP\Blunder\Support;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\SolutionProviderInterface;

/**
 * Recognizes common PHP diagnostics using only their messages.
 *
 * @internal
 */
final class LocalSolutionProvider implements SolutionProviderInterface
{
    /**
     * Find a hint from a local PHP diagnostic.
     *
     * @param ExceptionItem $exception Exception whose message is checked.
     * @return string|null Plain text guidance for a recognized diagnostic, or null otherwise.
     */
    #[\Override]
    public function getSolution(ExceptionItem $exception): ?string
    {
        $message = $exception->getMessage();

        return match (true) {
            str_starts_with($message, 'Undefined variable $') =>
                'Define the variable before using it, or guard access with isset() if it is optional.',
            str_starts_with($message, 'Call to undefined method ') =>
                'Check the method spelling and confirm that the object provides the expected method.',
            preg_match('/^(?:Class|Interface|Trait|Enum) "[^"\r\n]+" not found$/', $message) === 1 =>
                'Check the name, namespace and Composer autoload configuration.',
            default => null,
        };
    }
}

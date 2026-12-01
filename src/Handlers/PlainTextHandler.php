<?php

/**
 * Class PlainTextHandler
 *
 * Handles exceptions by outputting a stripped-down plain text message.
 * Suitable for CLI environments, APIs, or systems where HTML and JSON
 * output is not appropriate.
 *
 * Inherits formatting logic from TextHandler and ensures response bodies
 * are clean, readable, and free from markup.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;

final class PlainTextHandler extends TextHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'text/plain; charset=utf-8';

    /**
     * Format the error as plain text without emitting it.
     * @param ExceptionItem $exception Error data to format.
     * @return string The report without markup.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        return strip_tags($this->getErrorMessage($exception));
    }
}

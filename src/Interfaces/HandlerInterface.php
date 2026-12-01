<?php

/**
 * Interface HandlerInterface
 *
 * Accepts an exception as a terminal handler in Blunder's dispatch stack or severity redirect.
 *
 * Commonly implemented by: HtmlHandler, JsonHandler, PlainTextHandler, etc.
 *
 * @package    MaplePHP\Blunder\Interfaces
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Interfaces;

use Throwable;

interface HandlerInterface
{
    /**
     * Handle the supplied exception through the implementation's normal output or logging path.
     *
     * @param Throwable $exception Original exception or converted PHP error to handle.
     * @return void
     * @throws Throwable If the implementation cannot handle the exception.
     */
    public function exceptionHandler(Throwable $exception): void;
}

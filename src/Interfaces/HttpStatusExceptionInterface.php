<?php

/**
 * Allows an exception to provide the HTTP status for its error response.
 *
 * @package    MaplePHP\Blunder\Interfaces
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Interfaces;

interface HttpStatusExceptionInterface
{
    /**
     * Supply an HTTP error status when this is the exception being reported.
     * @return int HTTP status from 400 through 599. Other values defer to the configured response.
     */
    public function getHttpStatusCode(): int;
}

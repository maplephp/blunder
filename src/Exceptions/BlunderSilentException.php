<?php

/**
 * Class BlunderSilentException
 *
 * Identifies an exception that a caller can handle without reporting a diagnostic.
 * Uses PHP's ErrorException constructor and severity metadata.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Exceptions;

use ErrorException;

final class BlunderSilentException extends ErrorException
{
}

<?php

/**
 * Class BlunderSoftException
 *
 * Identifies an exception that the development CLI formatter reports as a notice.
 * Uses PHP's ErrorException constructor and severity metadata.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Exceptions;

use ErrorException;

final class BlunderSoftException extends ErrorException
{
}

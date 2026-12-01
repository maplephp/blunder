<?php

use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\HtmlHandler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$handler = new HtmlHandler();
$handler->setExitCode(false);
if ($argv[1] === 'trace-disabled') {
    $handler->enableTraceLines(false);
}

$marker = '<script id="trace-source">fixture()</script>';
$previous = new BlunderErrorException('previous cause', 0, E_WARNING, __FILE__ . '-missing', 5);
$handler->exceptionHandler(new BlunderErrorException('current exception', 0, E_WARNING, __FILE__, __LINE__ - 2, $previous));

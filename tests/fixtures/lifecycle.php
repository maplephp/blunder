<?php

use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Run;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

switch ($argv[1]) {
    case 'suppressed-warning':
        $run = new Run(new PlainTextHandler());
        $run->setExitCode(23)->load();
        @file_get_contents(__FILE__ . '/missing');
        echo 'continued' . PHP_EOL;
        break;

    case 'caught-warning':
        ob_start();
        $level = ob_get_level();
        echo 'before' . PHP_EOL;
        $run = new Run(new PlainTextHandler());
        $run->load();
        echo 'during' . PHP_EOL;
        try {
            trigger_error('catchable warning', E_USER_WARNING);
        } catch (BlunderErrorException $exception) {
            echo 'caught ' . $exception->getMessage() . PHP_EOL;
        }
        echo 'buffer change: ' . (ob_get_level() - $level) . PHP_EOL;
        break;

    case 'separate-handlers':
        $first = new PlainTextHandler();
        $first->setExitCode(23);
        $second = new PlainTextHandler();
        $second->exceptionHandler(new RuntimeException('second handler'));
        echo 'continued' . PHP_EOL;
        break;
}

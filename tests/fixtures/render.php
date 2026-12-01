<?php

use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\TextHandler;
use MaplePHP\Blunder\Handlers\XmlHandler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$handler = match ($argv[1]) {
    'cli' => new CliHandler(),
    'html' => new HtmlHandler(),
    'json' => new JsonHandler(),
    'plain' => new PlainTextHandler(),
    'text' => new TextHandler(),
    'xml' => new XmlHandler(),
};

$message = match ($argv[2] ?? '') {
    'markup' => 'example <b>&</b>',
    'invalid-utf8' => "broken \xFF text",
    default => 'example error',
};

if (($argv[2] ?? '') === 'trace-disabled') {
    $handler->enableTraceLines(false);
}
$handler->exceptionHandler(new RuntimeException($message));

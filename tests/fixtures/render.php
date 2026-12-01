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

$mode = $argv[2] ?? '';
$message = match ($mode) {
    'markup' => 'example <b>&</b>',
    'invalid-utf8' => "broken \xFF text",
    'xml-content' => "literal <tag>&\"'\x00\x01\xFF\u{FFFE}",
    'terminal-control' => "terminal \x1b[31mred\r report \x9B",
    default => 'example error',
};

if (in_array($mode, ['trace-disabled', 'causes-no-trace'], true)) {
    $handler->enableTraceLines(false);
}

if ($handler instanceof CliHandler) {
    $options = array_slice($argv, 3);
    if (in_array('stderr', $options, true)) {
        $handler->useStderr();
    }
    if (in_array('no-color', $options, true)) {
        $handler->enableColor(false);
    }
    if (in_array('excerpt', $options, true)) {
        $handler->setProjectRoot(dirname(__DIR__, 2));
        $handler->enableCodeExcerpt();
    }
}

$cause = match ($mode) {
    'causes', 'causes-no-trace', 'xml-content' => new LogicException('previous <cause>&', 7, new RuntimeException('root cause', 3)),
    default => null,
};
$makeError = static fn () => new RuntimeException($message, 42, $cause);
$error = $mode === 'markup' ? new ErrorException($message, 42, E_WARNING, 'path <name>&.php', 12) : $makeError();
$handler->exceptionHandler($error);

<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\Run;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$run = new Run(new SilentHandler());
$run->disableExitCode();
$run->event(static function (ExceptionItem $item): void {
    echo 'event: ' . $item->getMessage() . PHP_EOL;
});

$pool = $run->severity()->strict(E_USER_WARNING | E_USER_NOTICE);
if ($argv[1] === 'silence') {
    $pool->excludeSeverityLevels([E_USER_WARNING])
        ->redirectTo(static function (): bool {
            echo 'unexpected redirect' . PHP_EOL;
            return false;
        })
        ->silence('*/fixtures/severity.php', E_USER_WARNING);
    $run->load();
    trigger_error('silenced warning', E_USER_WARNING);
    trigger_error('visible notice', E_USER_NOTICE);
} else {
    $run->load();
    trigger_error('visible warning', E_USER_WARNING);
    @trigger_error('suppressed warning', E_USER_WARNING);
    $previous = error_reporting(E_USER_WARNING);
    trigger_error('disabled notice', E_USER_NOTICE);
    error_reporting($previous);
    trigger_error('native deprecation', E_USER_DEPRECATED);
}
echo 'continued' . PHP_EOL;

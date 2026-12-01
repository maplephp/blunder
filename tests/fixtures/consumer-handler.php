<?php

use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Run;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Match the handler configuration used by Unitary and Core.
function configureErrorHandler(AbstractHandlerInterface $handler): void
{
    $run = new Run($handler);
    $run->severity()
        ->excludeSeverityLevels([E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED])
        ->redirectTo(static fn () => false);
    $run->setExitCode(1);
    $run->load();
}

configureErrorHandler(match ($argv[1]) {
    'cli' => new CliHandler(),
    'html' => new HtmlHandler(),
});

trigger_error('delegated warning', E_USER_WARNING);
trigger_error('delegated notice', E_USER_NOTICE);
trigger_error('delegated deprecation', E_USER_DEPRECATED);
echo $handledWarning;

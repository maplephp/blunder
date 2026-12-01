<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Run;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$http = new HttpMessaging();
$run = new Run(new SilentHandler(), $http);
$run->event(static function (ExceptionItem $item, HttpMessaging $message) use ($http): void {
    echo json_encode(['event', $item->getMessage(), $item->getMask(), $message === $http]) . PHP_EOL;
});
$mode = $argv[1];
$alternate = new SilentHandler();
$alternate->event(static function (): void {
    echo 'replacement handled warning' . PHP_EOL;
});
$redirect = static function (int $severity, string $message, string $file, int $line) use ($mode, $alternate, &$warningLine) {
    return match ($mode) {
        'suppress', 'reverse' => $severity === E_USER_WARNING && $message === 'redirected warning' &&
            $file === __FILE__ && $line === $warningLine,
        'delegate' => false,
        'handle' => null,
        'replace' => (new PlainTextHandler())->setExitCode(99),
        'replace-and-exit' => $alternate,
    };
};
$pool = $run->severity();
if ($mode === 'reverse') {
    $pool->redirectTo($redirect)->excludeSeverityLevels([E_USER_WARNING]);
} else {
    $pool->excludeSeverityLevels([E_USER_WARNING])->redirectTo($redirect);
}
if ($mode === 'replace-and-exit') {
    $run->setExitCode(23);
}
$run->load();

$warningLine = __LINE__ + 1;
trigger_error('redirected warning', E_USER_WARNING);
echo 'continued' . PHP_EOL;

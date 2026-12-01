<?php

declare(strict_types=1);

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\HttpStatusExceptionInterface;
use MaplePHP\Blunder\Run;
use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// PHP can print native diagnostics before shutdown. Exercise Blunder with production display settings.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);

$mode = $argv[1];
$method = $argv[2] ?? 'GET';
$_SERVER['REQUEST_METHOD'] = $method;
$request = (new HttpMessaging())->request()->withMethod($method)->withHeader('Accept', ['application/json']);
$source = new Response(new Stream(Stream::TEMP), new Headers(['X-Fixture-Response' => ['prepared']]));
$http = new HttpMessaging($source, $request);

$run = Run::auto($http);
if ($mode === 'listener-fails' || $mode === 'renderer-fails') {
    $run->setExitCode(23);
}
$run->event(static function (ExceptionItem $error, $context, ?ResponseInterface $prepared = null) use ($mode, $http): void {
    $native = $mode === 'native-fatal';
    $original = $native ? 'fixturePrivateNativeSignal' : 'fixturePrivateOriginalSignal';
    $received = $native ? $error->getMask() === E_COMPILE_ERROR : $error->getException()->getCode() === 314159;
    if (!$received || !str_contains($error->getException()->getMessage(), $original) || $context !== $http ||
        $prepared?->getStatusCode() !== 500 || !str_contains((string) $prepared->getBody(), 'Internal Server Error')) {
        throw new LogicException('fixturePrivateUnexpectedEvent');
    }

    file_put_contents('php://stderr', 'original event' . PHP_EOL);
    if ($mode === 'listener-fails') {
        throw new RuntimeException('fixturePrivateListenerSignal');
    }
});
$run->event(static function (): void {
    file_put_contents('php://stderr', 'later event' . PHP_EOL);
});
$run->register();

if ($mode === 'native-fatal') {
    eval('function fixturePrivateNativeSignal() {} function fixturePrivateNativeSignal() {}');
} elseif ($mode === 'memory-exhaustion') {
    ini_set('memory_limit', '8M');
    $retained = [];
    while (true) {
        $retained[] = str_repeat('x', 1024);
    }
} elseif ($mode === 'renderer-fails') {
    throw new class ('fixturePrivateOriginalSignal', 314159) extends RuntimeException implements HttpStatusExceptionInterface {
        /** @return int This fixture fails during response preparation. */
        public function getHttpStatusCode(): int
        {
            throw new RuntimeException('fixturePrivateRendererSignal');
        }
    };
} else {
    throw new RuntimeException('fixturePrivateOriginalSignal' . str_repeat('x', 1500), 314159);
}

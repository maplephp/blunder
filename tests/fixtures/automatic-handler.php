<?php

declare(strict_types=1);

use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\HttpStatusExceptionInterface;
use MaplePHP\Blunder\Run;
use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$accept = $argv[1] ?? null;
$mode = $argv[2] ?? 'production';
$http = null;
if ($mode === 'environment') {
    $_SERVER['HTTP_ACCEPT'] = $accept;
} else {
    $request = (new HttpMessaging())->request();
    if ($accept !== null && $accept !== 'absent') {
        $request = $request->withHeader('Accept', explode('|', $accept));
    }

    $vary = $mode === 'vary-wildcard' ? ['*'] : ['Origin', 'Accept-Encoding'];
    $response = new Response(new Stream(Stream::TEMP), new Headers(['Vary' => $vary]), 418);
    $http = new HttpMessaging($response, $request);
}

$run = Run::auto($http, production: $mode !== 'development');
$run->register();

throw new class ('diagnostic sentinel with a private filename', 987654) extends RuntimeException implements HttpStatusExceptionInterface {
    private bool $resolved = false;

    /** @return int HTTP status for this fixture. */
    public function getHttpStatusCode(): int
    {
        if ($this->resolved) {
            throw new LogicException('The status contract was called more than once.');
        }

        $this->resolved = true;
        return 429;
    }
};

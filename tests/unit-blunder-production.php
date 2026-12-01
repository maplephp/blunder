<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('The production shutdown handler reports one native fatal event and preserves PHP exit status', static function (TestCase $case) {
    $events = 'original event' . PHP_EOL . 'later event' . PHP_EOL;
    [$exit, $stdout, $stderr] = ProcessFixture::run('production.php', 'native-fatal');
    $case->expect([$exit, $stdout, $stderr])->isEqualTo([255, 'Internal Server Error' . PHP_EOL, $events])->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('production.php', 'native-fatal');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $stderr])->isEqualTo([255, $events])->validate();
    $case->expect(str_contains($headers, 'Status: 500 Internal Server Error'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'content-type: application/json; charset=utf-8'))->isTrue()->validate();
    $case->expect(json_decode($body, true))->isEqualTo(['status' => 'error', 'message' => 'Internal Server Error'])->validate();
    $case->expect(str_contains($headers . $body . $stderr, 'fixturePrivate'))->isFalse()->validate();
});

group('Automatic production fallback reports one generic error when a renderer or listener fails', static function (TestCase $case) {
    foreach (['renderer-fails' => '', 'listener-fails' => 'original event' . PHP_EOL] as $mode => $events) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('production.php', $mode);
        $case->expect([$exit, $stdout, $stderr])
            ->isEqualTo([23, '', $events . 'Blunder handler failed: Internal Server Error' . PHP_EOL])->validate($mode);

        [$exit, $stdout, $stderr] = ProcessFixture::runCgi('production.php', $mode);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
        $case->expect([$exit, $body, $stderr])->isEqualTo([23, 'Internal Server Error', $events])->validate($mode);
        $case->expect(str_contains($headers, 'Status: 500 Internal Server Error'))->isTrue()->validate($mode);
        $case->expect(str_contains(strtolower($headers), 'content-type: text/plain; charset=utf-8'))->isTrue()->validate($mode);
        $case->expect(str_contains(strtolower($headers), 'cache-control: no-store'))->isTrue()->validate($mode);
        $case->expect(str_contains(strtolower($headers), 'x-fixture-response:'))->isFalse()->validate($mode);
        $case->expect(str_contains($headers . $body . $stderr, 'fixturePrivate'))->isFalse()->validate($mode);
    }

    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('production.php', 'listener-fails', 'HEAD');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $body, $stderr])->isEqualTo([23, '', 'original event' . PHP_EOL])->validate();
    $case->expect(str_contains($headers, 'Status: 500 Internal Server Error'))->isTrue()->validate();
});

group('Automatic production memory exhaustion skips listeners and sends a bounded fallback once', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('production.php', 'memory-exhaustion');
    $case->expect([$exit, $stdout, $stderr])
        ->isEqualTo([255, '', 'Blunder fatal error: Internal Server Error' . PHP_EOL])->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('production.php', 'memory-exhaustion');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $body, $stderr])->isEqualTo([255, 'Internal Server Error', ''])->validate();
    $case->expect(str_contains($headers, 'Status: 500 Internal Server Error'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'cache-control: no-store'))->isTrue()->validate();
});

<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('Automatic web responses negotiate format and keep production diagnostics private', static function (TestCase $case) {
    foreach ([
        ['absent', 'text/html; charset=utf-8'],
        ['*/*', 'text/html; charset=utf-8'],
        ['text/plain;q=0.1|application/json;q=0.9', 'application/json; charset=utf-8'],
        ['application/xml', 'application/xml; charset=utf-8'],
        ['application/vnd.api+json', 'application/vnd.api+json'],
        ['text/plain', 'text/plain; charset=utf-8'],
        ['image/png', null],
    ] as [$accept, $contentType]) {
        [, $stdout, $stderr] = ProcessFixture::runCgi('automatic-handler.php', $accept);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
        $case->expect($stderr)->isEqualTo('')->validate($accept);
        $status = $contentType === null ? 406 : 429;
        $case->expect(str_contains($headers, "Status: $status"))->isTrue()->validate($accept);
        preg_match_all('/^vary:\s*([^\r\n]+)/mi', $headers, $vary);
        $case->expect($vary[1])->isEqualTo(['Origin', 'Accept-Encoding', 'Accept'])->validate($accept);
        $case->expect(str_contains(strtolower($headers), 'cache-control: no-store'))->isTrue()->validate($accept);
        if ($contentType === null) {
            $case->expect($body)->isEqualTo('')->validate();
            continue;
        }
        $case->expect(str_contains(strtolower($headers), "content-type: $contentType"))->isTrue()->validate($accept);
        $case->expect($body !== '' && !str_contains($body, 'diagnostic sentinel') &&
            !str_contains($body, 'automatic-handler.php') && !str_contains($body, '987654'))->isTrue()->validate($accept);
        if ($contentType === 'application/vnd.api+json') {
            $document = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $case->expect($document['errors'][0]['status'] ?? null)->isEqualTo('429')->validate();
        }
    }
});

group('Automatic handling reads the web environment and preserves an existing Vary wildcard', static function (TestCase $case) {
    [, $stdout, $stderr] = ProcessFixture::runCgi('automatic-handler.php', 'application/json', 'environment');
    $case->expect($stderr)->isEqualTo('')->validate();
    $case->expect(str_contains(strtolower($stdout), 'content-type: application/json'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($stdout), 'vary: accept'))->isTrue()->validate();

    [, $stdout, $stderr] = ProcessFixture::runCgi('automatic-handler.php', 'text/plain', 'vary-wildcard');
    $case->expect($stderr)->isEqualTo('')->validate();
    preg_match_all('/^vary:\s*([^\r\n]+)/mi', $stdout, $vary);
    $case->expect($vary[1])->isEqualTo(['*'])->validate();
});

group('Automatic CLI handling keeps the terminal formatter regardless of Accept', static function (TestCase $case) {
    [, $stdout, $stderr] = ProcessFixture::run('automatic-handler.php', 'application/json', 'development');
    $output = $stdout . $stderr;
    $case->expect(str_contains($output, 'diagnostic sentinel'))->isTrue()->validate();
    $case->expect(str_contains($output, '"status"'))->isFalse()->validate();
});

<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

// Run with vendor/bin/unitary --path=tests/regression-http.php and a php-cgi binary on PATH.
group('JSON and XML preserve PSR-7 status and headers and emit through a foreign response', static function (TestCase $case) {
    foreach (['json', 'xml'] as $format) {
        [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', $format);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($format);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
        $headers = strtolower($headers);
        $case->expect(str_contains($headers, 'status: 422'))->isTrue()->validate($format);
        $case->expect(str_contains($headers, 'x-fixture: foreign-response'))->isTrue()->validate($format);
        $case->expect(str_contains($headers, "content-type: application/$format"))->isTrue()->validate($format);
        $case->expect(str_contains($body, 'foreign response message'))->isTrue()->validate($format);
    }
});

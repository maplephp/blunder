<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

// Set BLUNDER_PHP_CGI to select a CGI binary when php-cgi is not on PATH.
group('JSON and XML preserve PSR-7 status and headers and emit through a foreign response', static function (TestCase $case) {
    foreach (['json', 'xml'] as $format) {
        [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', $format);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($format);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
        $lower = strtolower($headers);
        $case->expect(str_contains($lower, 'status: 422 unprocessable content'))->isTrue()->validate($format);
        $case->expect(str_contains($lower, 'x-fixture: foreign-response'))->isTrue()->validate($format);
        $case->expect(str_contains($lower, "content-type: application/$format; charset=utf-8"))->isTrue()->validate($format);
        $case->expect(substr_count($lower, 'set-cookie: '))->isEqualTo(2)->validate($format);
        $case->expect(str_contains($lower, 'set-cookie: a=1; path=/'))->isTrue()->validate($format);
        $case->expect(str_contains($lower, 'set-cookie: b=2; expires=wed, 21 oct 2030 07:28:00 gmt'))->isTrue()->validate($format);
        foreach (['location:', 'content-length:', 'content-encoding:', 'transfer-encoding:', 'etag:', 'last-modified:',
            'content-range:', 'digest:', 'content-digest:', 'repr-digest:', 'content-md5:', 'expires:', 'age:', 'pragma:',
            'cdn-cache-control:', 'surrogate-control:'] as $name) {
            $case->expect(str_contains($lower, "\r\n$name"))->isFalse()->validate($format . ' ' . $name);
        }
        $case->expect(substr_count($lower, "\r\ncache-control:") === 1 && str_contains($lower, 'cache-control: no-store'))
            ->isTrue()->validate($format);
        $case->expect(str_contains($body, 'foreign response message'))->isTrue()->validate($format);
    }
});

group('The status comes from the prepared response and a HEAD request gets no body', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'json', 'maple', 'HEAD');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $body, $stderr])->isEqualTo([0, '', ''])->validate();
    $case->expect(str_contains($headers, 'Status: 418 Fixture status'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'content-type: application/json; charset=utf-8'))->isTrue()->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'json', 'success-status');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stdout, 'Status: 500 Internal Server Error'))->isTrue()->validate();
});

group('A failed listener cannot commit the prepared error response metadata', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'json', 'listener-fails');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $body, $stderr])->isEqualTo([0, 'Internal Server Error', ''])->validate();
    $case->expect(str_contains($headers, 'Status: 500 Internal Server Error'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'x-fixture:'))->isFalse()->validate();
    $case->expect(str_contains(strtolower($headers), 'content-type: text/plain; charset=utf-8'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'cache-control: no-store'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'etag:'))->isFalse()->validate();
});

group('The JSON:API media type and status match the HTTP response', static function (TestCase $case) {
    foreach (['foreign' => 422, 'maple' => 418, 'success-status' => 500] as $mode => $status) {
        [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'json-api', $mode);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($mode);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
        $case->expect(preg_match('/^content-type: application\/vnd\.api\+json\r?$/mi', $headers))->isEqualTo(1)->validate($mode);
        $case->expect(str_contains($headers, "Status: $status"))->isTrue()->validate($mode);
        $document = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $case->expect($document['errors'][0]['status'] ?? null)->isEqualTo((string)$status)->validate($mode);
        $case->expect($document['errors'][0]['detail'] ?? null)->isEqualTo('foreign response message')->validate($mode);
        $case->expect(isset($document['errors'][0]['meta']['trace']))->isFalse()->validate($mode);
    }
});

group('A handler streams body bytes after PHP has already sent the headers', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'json', 'headers-sent');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($headers, 'Status: 201 Created'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'x-before: preserved'))->isTrue()->validate();
    $case->expect(str_contains(strtolower($headers), 'x-fixture:'))->isFalse()->validate();
    $case->expect(str_starts_with($body, 'already written {') && str_contains($body, 'foreign response message'))->isTrue()->validate();
});

group('Repeated reports use fresh bodies and keep the original MaplePHP response intact', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('foreign-response.php', 'json', 'repeat');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$first, $second, $events, $position, $original, $headers, $restored] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    $case->expect(json_decode($first, true)['message'] ?? null)->isEqualTo('first report')->validate();
    $case->expect(json_decode($second, true)['message'] ?? null)->isEqualTo('second report')->validate();
    $case->expect([$events, $position, $original, $restored])
        ->isEqualTo([['first report', 'second report'], 4, 'original application body', true])->validate();
    $case->expect([$headers['content-type'], $headers['content-length'], $headers['location']])
        ->isEqualTo([['application/octet-stream'], ['9999'], ['https://example.test/temporary']])->validate();
});

group('Silent listeners keep their HTTP context and overriding handlers can emit their raw response', static function (TestCase $case) {
    $case->expect(ProcessFixture::run('foreign-response.php', 'silent'))->isEqualTo([0, '', ''])->validate();
    [$exit, $stdout, $stderr] = ProcessFixture::runCgi('foreign-response.php', 'legacy', 'legacy');
    [$headers, $body] = array_pad(explode("\r\n\r\n", $stdout, 2), 2, '');
    $case->expect([$exit, $body, $stderr])->isEqualTo([0, 'original application body', ''])->validate();
    $case->expect(str_contains($headers, 'Status: 410 Gone'))->isTrue()->validate();
});

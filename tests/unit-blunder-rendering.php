<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('Preformatted HTML escapes message and file data while plain text preserves it literally', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'text', 'markup');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_starts_with($stdout, '<pre>') && str_ends_with($stdout, '</pre>'))->isTrue()->validate();
    $case->expect(str_contains($stdout, 'example &lt;b&gt;&amp;&lt;/b&gt;'))->isTrue()->validate();
    $case->expect(str_contains($stdout, 'path &lt;name&gt;&amp;.php'))->isTrue()->validate();
    $case->expect(!str_contains($stdout, '<b>') && !str_contains($stdout, '<name>'))->isTrue()->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'plain', 'markup');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stdout, 'example <b>&</b>') && str_contains($stdout, 'path <name>&.php'))->isTrue()->validate();
});

group('Text, plain and CLI render earlier causes even with traces disabled', static function (TestCase $case) {
    foreach (['text', 'plain', 'cli'] as $format) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', $format, 'causes-no-trace');
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($format);
        $report = html_entity_decode($stdout, ENT_QUOTES, 'UTF-8');
        $case->expect(str_contains($report, 'Caused by LogicException: previous <cause>&'))->isTrue()->validate($format);
        $case->expect(str_contains($report, 'Caused by RuntimeException: root cause'))->isTrue()->validate($format);
        $case->expect(str_contains($report, 'Stack trace:'))->isFalse()->validate($format);
    }
});

group('Legacy JSON keeps its fields, replaces invalid UTF-8 and includes earlier causes', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'json', 'invalid-utf8');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    $case->expect(array_keys($report))->isEqualTo(['status', 'message', 'flag', 'file', 'line', 'code', 'trace'])->validate();
    $case->expect([$report['message'], $report['status'], $report['code']])->isEqualTo(["broken \u{FFFD} text", 'error', 42])->validate();
    $case->expect(count($report['trace']) >= 2)->isTrue()->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'json', 'causes-no-trace');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    $case->expect($report['trace'])->isEqualTo([])->validate();
    $case->expect(array_column($report['previous'], 'type'))->isEqualTo([LogicException::class, RuntimeException::class])->validate();
    $case->expect(array_column($report['previous'], 'message'))->isEqualTo(['previous <cause>&', 'root cause'])->validate();
});

group('XML is parseable with literal text, substituted invalid characters and grouped frames', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'xml', 'xml-content');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $xml = simplexml_load_string($stdout, options: LIBXML_NONET);
    $case->expect($xml instanceof SimpleXMLElement)->isTrue()->validate();
    if ($xml === false) {
        return;
    }
    $case->expect((string)$xml->message)->isEqualTo("literal <tag>&\"'\u{FFFD}\u{FFFD}\u{FFFD}\u{FFFD}")->validate();
    $case->expect(count($xml->trace->frame) >= 2)->isTrue()->validate();
    $case->expect((string)$xml->trace->frame[0]->class)->isEqualTo(RuntimeException::class)->validate();
    $case->expect(isset($xml->trace->file))->isFalse()->validate();
    $case->expect((string)$xml->previous->exception[0]->message)->isEqualTo('previous <cause>&')->validate();
    $case->expect((string)$xml->previous->exception[1]->message)->isEqualTo('root cause')->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'xml', 'causes-no-trace');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $xml = simplexml_load_string($stdout, options: LIBXML_NONET);
    $case->expect($xml !== false && count($xml->trace->frame) === 0 && count($xml->previous->exception) === 2)->isTrue()->validate();
});

group('CLI reports use the selected stream, shorten paths and show optional code excerpts', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'cli', 'terminal-control', 'stderr', 'excerpt');
    $case->expect([$exit, $stdout])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stderr, 'terminal [31mred report') && !str_contains($stderr, "\x1b") &&
        !str_contains($stderr, "\r") && !str_contains($stderr, "\x9B"))
        ->isTrue()->validate();
    $case->expect(str_contains($stderr, 'File: tests/fixtures/render.php:'))->isTrue()->validate();
    $case->expect(str_contains($stderr, 'Code excerpt:') && preg_match('/^> \d+ \| /m', $stderr) === 1)->isTrue()->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'cli', 'trace-disabled', 'excerpt');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stdout, 'example error') && !str_contains($stdout, 'Code excerpt:') && !str_contains($stdout, 'Stack trace:'))
        ->isTrue()->validate();
});

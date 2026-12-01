<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Exceptions\BlunderSilentException;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('The consumer handler setup delegates excluded severities and exits on a handled warning', static function (TestCase $case) {
    foreach (['cli', 'html'] as $mode) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('consumer-handler.php', $mode);
        $case->expect($exit)->isEqualTo(1)->validate($mode . ': ' . $stderr);
        $case->expect(str_contains($stdout, 'Undefined variable $handledWarning'))->isTrue()->validate($mode);
        foreach (['delegated warning', 'delegated notice', 'delegated deprecation'] as $message) {
            $case->expect(str_contains($stderr, $message))->isTrue()->validate($mode . ': ' . $message);
        }
    }
});

group('Redirection can suppress, delegate, handle, or send an error to another handler', static function (TestCase $case) {
    $case->expect(ProcessFixture::run('redirect-handler.php', 'suppress'))
        ->isEqualTo([0, 'continued' . PHP_EOL, ''])->validate('true suppresses the warning');

    [$exit, $stdout, $stderr] = ProcessFixture::run('redirect-handler.php', 'delegate');
    $case->expect([$exit, $stdout])->isEqualTo([0, 'continued' . PHP_EOL])->validate('false delegates to PHP');
    $case->expect(str_contains($stderr, 'redirected warning'))->isTrue()->validate('PHP reported the warning');

    [$exit, $stdout, $stderr] = ProcessFixture::run('redirect-handler.php', 'handle');
    $event = json_encode(['event', 'redirected warning', E_USER_WARNING, true]);
    $case->expect([$exit, $stdout, $stderr])->isEqualTo([0, $event . PHP_EOL . 'continued' . PHP_EOL, ''])
        ->validate('null keeps the original handler and delivers the error and HTTP messages to its event');

    [$exit, $stdout, $stderr] = ProcessFixture::run('redirect-handler.php', 'replace');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stdout, 'redirected warning'))->isTrue()->validate('the replacement renders the warning');
});

group('ExceptionItem preserves the exception and its severity title for consumers', static function (TestCase $case) {
    $exception = new BlunderErrorException('example warning', 42, E_WARNING, 'example.php', 17);
    $item = new ExceptionItem($exception);
    $case->expect($exception instanceof ErrorException)->isTrue()->validate();
    $case->expect($item->getException() === $exception)->isTrue()->validate();
    $case->expect([$item->getSeverityTitle(), $item->getMessage(), $item->getFile(), $item->getLine()])
        ->isEqualTo(['Warning', 'example warning', 'example.php', 17])->validate();
    $case->expect($exception->getTracedLine())->isEqualTo([])->validate();
});

group('ExceptionItem keeps the origin and argument types in bounded and unlimited traces', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('trace.php');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$default, $unlimited, $bounded] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    $case->expect($default)->isEqualTo($unlimited)->validate('zero is the unlimited default');
    $case->expect(count($unlimited))->isEqualTo(3)->validate('the origin and both calls are present');
    $case->expect($bounded)->isEqualTo(array_slice($unlimited, 0, 2))->validate('the positive limit includes the origin');
    $case->expect([$unlimited[0]['class'], basename($unlimited[0]['file'])])
        ->isEqualTo([RuntimeException::class, 'trace.php'])->validate();
    $case->expect($unlimited[1]['args'])->isEqualTo(['string', 'integer', 'array'])->validate('arguments expose types only');
});

group('Blunder exceptions retain ErrorException constructors and CLI notice output', static function (TestCase $case) {
    $soft = new BlunderSoftException('configuration is missing');
    $silent = new BlunderSilentException('ignored test', 7, E_USER_NOTICE, 'example.php');
    $case->expect($soft instanceof ErrorException && $silent instanceof ErrorException)->isTrue()->validate();
    $case->expect([$silent->getCode(), $silent->getSeverity(), $silent->getFile()])
        ->isEqualTo([7, E_USER_NOTICE, 'example.php'])->validate();

    $handler = new CliHandler();
    $message = 'Notice: configuration is missing';
    foreach ([$soft, new ExceptionItem($soft)] as $exception) {
        $case->expect(preg_replace('/\x1b\[[0-9;]*m/', '', $handler->getErrorMessage($exception)))
            ->isEqualTo($message)->validate();
        $case->expect(preg_replace('/\x1b\[[0-9;]*m/', '', $handler->getSmallErrorMessage($exception)))
            ->isEqualTo($message)->validate();
    }
});

group('Public exception handlers emit directly without registration', static function (TestCase $case) {
    foreach (['cli', 'html', 'json', 'plain', 'text', 'xml'] as $format) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', $format);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($format);
        $hasMessage = match ($format) {
            'json' => (json_decode($stdout, true)['message'] ?? null) === 'example error',
            'xml' => str_contains($stdout, '<message>example error</message>'),
            default => str_contains($stdout, 'example error'),
        };
        $case->expect($hasMessage)->isTrue()->validate($format);
    }
});

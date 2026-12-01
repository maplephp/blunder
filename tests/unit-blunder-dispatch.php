<?php

use MaplePHP\Blunder\Enums\HandlerDecision;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\CaptureHandler;
use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\Handlers\TextHandler;
use MaplePHP\Blunder\Handlers\XmlHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\HttpStatusExceptionInterface;
use MaplePHP\Blunder\Run;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/ProcessFixture.php';

group('Pure rendering skips the stack while capture applies its decisions and listeners in order', static function (TestCase $case) {
    $http = new HttpMessaging();
    $exception = new RuntimeException('capture original');
    $run = (new Run(new PlainTextHandler(), $http))->setExitCode(19);
    $log = [];
    foreach (['older', 'newer'] as $name) {
        $run->pushHandler(static function (ExceptionItem $item, HttpMessaging $original) use (&$log, $name, $http, $exception): HandlerDecision {
            $log[] = [$name, $item->getException() === $exception, $original === $http];
            return HandlerDecision::Continue;
        });
    }
    foreach (['first listener', 'second listener'] as $name) {
        $run->event(static function (ExceptionItem $item, HttpMessaging $original, ?ResponseInterface $response) use (&$log, $name, $http, $exception): void {
            $log[] = [$name, $item->getException() === $exception, $original === $http, $response?->getStatusCode()];
            if ($name === 'second listener' && $response !== null) {
                $response->getBody()->seek(0, SEEK_END);
                $response->getBody()->write(' listener tail');
            }
        });
    }

    ob_start();
    try {
        $formatted = $run->render($exception);
        $untouched = $log === [] && $run->getLastHandledItem() === null;
        $captured = $run->capture($exception);
    } finally {
        $printed = ob_get_clean();
    }
    $case->expect([$untouched, $printed])->isEqualTo([true, ''])->validate();
    $case->expect($log)->isEqualTo([
        ['newer', true, true], ['older', true, true], ['first listener', true, true, 500], ['second listener', true, true, 500],
    ])->validate();
    $case->expect([$captured->exitCode, $captured->status, $captured->body, (string)$captured->response->getBody()])
        ->isEqualTo([19, 500, $formatted . ' listener tail', $formatted . ' listener tail'])->validate();
    $case->expect($run->getLastHandledItem() === $captured->item)->isTrue()->validate();
    $case->expect($captured->item->getSeverityPool() === $run->severity())->isTrue()->validate();
});

group('A stopping observer suppresses older handlers and listeners still receive the original item', static function (TestCase $case) {
    $stack = [];
    $run = (new Run(new JsonHandler()))->setExitCode(19);
    $run->pushHandler(static function () use (&$stack): void {
        $stack[] = 'older';
    });
    $run->pushHandler(static function () use (&$stack): HandlerDecision {
        $stack[] = 'stop';
        return HandlerDecision::Stop;
    });
    $run->event(static function (ExceptionItem $item, ?HttpMessaging $http, ?ResponseInterface $response) use (&$stack): void {
        $stack[] = [$item->getMessage(), $http, $response];
    });
    $result = $run->capture(new RuntimeException('stopped'));
    $case->expect([$stack, $result->body, $result->response, $result->exitCode])
        ->isEqualTo([['stop', ['stopped', null, null]], '', null, 19])->validate();
});

group('CaptureHandler retains its report for both direct and Run stack dispatch', static function (TestCase $case) {
    $capture = new CaptureHandler();
    $capture->setExitCode(45);
    $events = [];
    foreach (['first', 'second'] as $name) {
        $capture->event(static function (ExceptionItem $item, ?HttpMessaging $http, ?ResponseInterface $response) use (&$events, $name): void {
            $events[] = [$name, $item->getMessage(), $response !== null];
        });
    }
    $error = new RuntimeException('capture body');
    ob_start();
    try {
        $capture->exceptionHandler($error);
        $direct = $capture->getLastCapturedError();
        $result = (new Run(new JsonHandler()))->pushHandler($capture)->setExitCode(37)->capture($error);
    } finally {
        $printed = ob_get_clean();
    }
    $case->expect([$printed, $direct?->exitCode, $result->exitCode])->isEqualTo(['', null, null])->validate();
    $case->expect($capture->getLastCapturedError() === $result && $result->item->getException() === $error)->isTrue()->validate();
    $case->expect(str_contains($result->body, 'capture body') && $result->body === $direct?->body)->isTrue()->validate();
    $case->expect(array_column($events, 0))->isEqualTo(['first', 'second', 'first', 'second'])->validate();
});

group('Capture fallback keeps the original item, intended status, and a single attempted listener', static function (TestCase $case) {
    foreach ([false, true] as $production) {
        $attempts = 0;
        $run = (new Run(new JsonHandler()))->setExitCode(41)->production($production);
        $run->event(static function () use (&$attempts): void {
            $attempts++;
            throw new LogicException('listener sentinel');
        });
        $error = new RuntimeException('original sentinel' . str_repeat('?', 900));
        ob_start();
        try {
            $result = $run->capture($error);
        } finally {
            $printed = ob_get_clean();
        }
        $case->expect([$attempts, $printed, $result->status, $result->exitCode])->isEqualTo([1, '', 500, 41])->validate();
        $case->expect($result->item->getException() === $error && $run->getLastHandledItem() === $result->item)->isTrue()->validate();
        $case->expect(strlen($result->body) < 550 && !str_contains($result->body, 'listener sentinel'))->isTrue()->validate();
        $case->expect(str_contains($result->body, 'original sentinel'))->isEqualTo(!$production)->validate();
        $case->expect($result->response?->getHeaderLine('Cache-Control'))->isEqualTo('no-store')->validate();
    }
});

group('Unsupported raw handlers fail pure and capture operations without executing their renderer', static function (TestCase $case) {
    $raw = new class extends TextHandler {
        public bool $called = false;

        public function exceptionHandler(Throwable $exception): void
        {
            $this->called = true;
        }
    };
    $run = new Run($raw);
    foreach (['render', 'capture'] as $operation) {
        $rejected = false;
        try {
            $run->$operation(new RuntimeException('opaque'));
        } catch (LogicException) {
            $rejected = true;
        }
        $case->expect([$rejected, $raw->called, $run->getLastHandledItem()])->isEqualTo([true, false, null])->validate($operation);
    }
});

group('An operational formatting failure preserves the original item and emits no output', static function (TestCase $case) {
    $error = new class('original status fixture') extends RuntimeException implements HttpStatusExceptionInterface {
        public int $calls = 0;

        public function getHttpStatusCode(): int
        {
            $this->calls++;
            throw new LogicException('status provider failure');
        }
    };
    $run = (new Run((new JsonHandler())->useJsonApi()))->setExitCode(44);
    $listeners = 0;
    $run->event(static function () use (&$listeners): void {
        $listeners++;
    });
    ob_start();
    try {
        $body = $run->render($error);
        $untouched = $run->getLastHandledItem() === null;
        $capture = $run->capture($error);
    } finally {
        $printed = ob_get_clean();
    }
    $case->expect([$error->calls, $listeners, $untouched, $printed])->isEqualTo([2, 0, true, ''])->validate();
    $case->expect([$body, $capture->body, $capture->status, $capture->exitCode])
        ->isEqualTo(['Blunder handler failed: original status fixture' . PHP_EOL, $body, 500, 44])->validate();
    $case->expect($capture->item->getException() === $error && $run->getLastHandledItem() === $capture->item)->isTrue()->validate();
});

group('Production render and capture omit diagnostic data and keep configured listeners', static function (TestCase $case) {
    $cause = new LogicException('cause sentinel');
    $exception = new ErrorException('message sentinel', 22, E_WARNING, 'path sentinel', 12, $cause);
    foreach ([new CliHandler(), new HtmlHandler(), new JsonHandler(), (new JsonHandler())->useJsonApi(), new XmlHandler(), new SilentHandler(true)] as $handler) {
        $response = new Response(new Stream(Stream::TEMP), status: 429, phrase: 'reason sentinel');
        $http = new HttpMessaging($response);
        $run = (new Run($handler, $http))->production();
        $notified = false;
        $run->event(static function (ExceptionItem $item, HttpMessaging $context, ?ResponseInterface $prepared) use (&$notified, $exception, $http): void {
            $notified = $item->getException() === $exception && $context === $http;
        });
        $rendered = $run->render($exception);
        $case->expect($notified)->isFalse()->validate($handler::class);
        $result = $run->capture($exception);
        $case->expect([$notified, $result->body])->isEqualTo([true, $rendered])->validate($handler::class);
        $case->expect(str_contains($result->body . ($result->response?->getReasonPhrase() ?? ''), 'sentinel'))->isFalse()->validate($handler::class);
        $case->expect($result->status)->isEqualTo($handler instanceof SilentHandler ? null : 429)->validate($handler::class);
    }

    $cli = new CliHandler();
    $run = (new Run($cli))->production();
    $case->expect([$cli->getErrorMessage($exception), $cli->getSmallErrorMessage($exception)])
        ->isEqualTo(['Internal Server Error', 'Internal Server Error'])->validate();
    $case->expect(str_contains((new Run($cli))->render($exception), 'message sentinel'))->isTrue()->validate('new debug owner');
    $run->production(false);
    $case->expect(str_contains($cli->getSmallErrorMessage($exception), 'message sentinel'))->isTrue()->validate('restored debug mode');
});

group('The runtime facade records real dispatch, restores callbacks, and does not replace the native registry', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('runtime.php', 'record');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))
        ->isEqualTo([1, [23], true, true, 'fixture exception', 'fixture exception'])->validate();
    foreach (['fake-first', 'native-first'] as $mode) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('runtime.php', $mode);
        $case->expect([$exit, $stdout])->isEqualTo([23, 'runtime shutdown callbacks: 1' . PHP_EOL . 'native: E_COMPILE_ERROR' . PHP_EOL])
            ->validate($mode . ' ' . $stderr);
    }
    [$exit, $stdout, $stderr] = ProcessFixture::run('runtime.php', 'exit-only');
    $case->expect([$exit, $stdout])->isEqualTo([23, 'inner' . PHP_EOL . 'exit requested: 23' . PHP_EOL])->validate($stderr);
});

group('A severity redirect traverses the stack and keeps the original HTTP context', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('runtime.php', 'redirect');
    $case->expect([$exit, $stderr])->isEqualTo([23, 'stack: routed warning context' . PHP_EOL . 'event: routed warning prepared' . PHP_EOL])->validate();
    $case->expect(str_contains($stdout, 'routed warning'))->isTrue()->validate();
});

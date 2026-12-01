<?php

use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\Run;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

switch ($argv[1]) {
    case 'suppressed-warning':
        $run = new Run(new PlainTextHandler());
        $run->setExitCode(23)->load();
        @file_get_contents(__FILE__ . '/missing');
        echo 'continued' . PHP_EOL;
        break;

    case 'caught-warning':
        ob_start();
        $level = ob_get_level();
        echo 'before' . PHP_EOL;
        $run = new Run(new PlainTextHandler());
        $run->load();
        echo 'during' . PHP_EOL;
        try {
            trigger_error('catchable warning', E_USER_WARNING);
        } catch (BlunderErrorException $exception) {
            echo 'caught ' . $exception->getMessage() . PHP_EOL;
        }
        echo 'buffer change: ' . (ob_get_level() - $level) . PHP_EOL;
        break;

    case 'separate-handlers':
        $first = new PlainTextHandler();
        $first->setExitCode(23);
        $second = new PlainTextHandler();
        $second->exceptionHandler(new RuntimeException('second handler'));
        echo 'continued' . PHP_EOL;
        break;

    case 'separate-traces':
        $withoutTrace = (new CliHandler())->enableTraceLines(false);
        $withTrace = new CliHandler();
        $exception = new RuntimeException('example error');
        echo json_encode([
            str_contains($withoutTrace->getErrorMessage($exception), 'Stack trace:'),
            str_contains($withTrace->getErrorMessage($exception), 'Stack trace:'),
        ]);
        break;

    case 'registration':
        $foreignError = static function (int $level, string $message): bool {
            echo 'foreign: ' . $message . PHP_EOL;
            return true;
        };
        $foreignException = static function (Throwable $exception): void {
            echo 'foreign exception: ' . $exception->getMessage() . PHP_EOL;
        };
        set_error_handler($foreignError, E_USER_WARNING);
        set_exception_handler($foreignException);

        $outer = new Run(new SilentHandler());
        $outer->event(static fn ($error) => print('outer: ' . $error->getMessage() . PHP_EOL));
        $outer->register()->register()->load();
        $inner = new Run(new SilentHandler());
        $inner->event(static fn ($error) => print('inner: ' . $error->getMessage() . PHP_EOL));
        $inner->register();
        try {
            $outer->unregister();
        } catch (LogicException) {
            echo 'reverse order required' . PHP_EOL;
        }

        $interposed = static fn () => null;
        set_exception_handler($interposed);
        try {
            $inner->unregister();
        } catch (LogicException) {
            echo 'foreign exception preserved' . PHP_EOL;
        }
        trigger_error('current error handler', E_USER_WARNING);
        $current = set_exception_handler($foreignException);
        restore_exception_handler();
        echo ($current === $interposed ? 'foreign remains' : 'foreign missing') . PHP_EOL;
        restore_exception_handler();

        $inner->unregister();
        trigger_error('restored outer', E_USER_WARNING);
        $outer->unregister();
        $outer->unregister();
        trigger_error('restored original', E_USER_WARNING);
        trigger_error('original mask excludes this notice', E_USER_NOTICE);
        throw new RuntimeException('restored original');

    case 'strong-registration':
        $run = new Run(new SilentHandler());
        $run->event(static fn ($error) => print($error->getMessage() . PHP_EOL));
        $run->load();
        $weak = WeakReference::create($run);
        unset($run);
        gc_collect_cycles();
        trigger_error('handler remains active', E_USER_WARNING);
        $weak->get()->unregister();
        gc_collect_cycles();
        echo ($weak->get() === null ? 'run released' : 'run retained') . PHP_EOL;
        break;

    case 'shared-handler':
        $handler = new SilentHandler();
        $first = new Run($handler);
        $second = new Run($handler);
        $first->event(static fn ($error) => print('first: ' . $error->getMessage() . PHP_EOL));
        $first->register();
        $second->severity()->strict(E_USER_NOTICE);
        try {
            $second->register();
        } catch (LogicException) {
            echo 'refused shared handler' . PHP_EOL;
        }
        trigger_error('original settings preserved', E_USER_WARNING);
        $first->unregister();
        $second->event(static fn ($error) => print('second: ' . $error->getMessage() . PHP_EOL));
        $second->register();
        trigger_error('reused after unregister', E_USER_NOTICE);
        $second->unregister();
        break;

    case 'native-fatal':
    case 'unregistered-fatal':
        $outer = new Run(new SilentHandler());
        $outer->event(static fn () => print('outer saw the fatal' . PHP_EOL));
        $outer->load();
        $inner = new Run(new SilentHandler());
        $inner->event(static fn ($error) => print('inner saw ' . $error->getSeverity() . PHP_EOL));
        $inner->setExitCode(23)->register()->load();
        if ($argv[1] === 'unregistered-fatal') {
            $inner->unregister();
            $outer->unregister();
        }
        eval('function fixtureFatal() {} function fixtureFatal() {}');
        break;

    case 'legacy-user-error':
        $run = new Run(new PlainTextHandler());
        $run->severity()->excludeSeverityLevels([E_DEPRECATED])->redirectTo(static function (int $severity): bool {
            echo 'intercepted deprecation: ' . $severity . PHP_EOL;
            return true;
        });
        $run->load();
        try {
            trigger_error('legacy fatal', E_USER_ERROR);
        } catch (BlunderErrorException $exception) {
            echo 'severity: ' . $exception->getSeverity() . PHP_EOL;
        }
        break;

    case 'memory-limit':
        $run = new Run(new HtmlHandler());
        $run->setExitCode(23)->load();
        ini_set('memory_limit', '8M');
        $retained = [];
        while (true) {
            $retained[] = str_repeat('x', 1024);
        }

    case 'renderer-throws':
    case 'renderer-warning':
    case 'renderer-reenters':
        $handler = (new PlainTextHandler())->setExitCode(23);
        $run = new Run($handler);
        $run->event(static function () use ($argv): void {
            fwrite(STDERR, 'render attempted' . PHP_EOL);
            if ($argv[1] === 'renderer-warning') {
                trigger_error('renderer diagnostic', E_USER_WARNING);
            } elseif ($argv[1] === 'renderer-reenters') {
                $installed = set_exception_handler(static fn () => null);
                restore_exception_handler();
                $installed(new RuntimeException('nested exception'));
            } else {
                throw new RuntimeException('renderer diagnostic');
            }
        });
        $run->load();
        throw new RuntimeException('original exception' . "\x1b\n" . str_repeat('x', 1500));

    case 'silent-reenters':
        $handler = new SilentHandler();
        $handler->event(static function ($item) use ($handler): void {
            fwrite(STDERR, 'render attempted' . PHP_EOL);
            $handler->exceptionHandler($item->getException());
        });
        (new Run($handler))->load();
        trigger_error('original exception', E_USER_WARNING);
        echo 'continued' . PHP_EOL;
        break;

    case 'direct-reenters':
        $handler = new PlainTextHandler();
        $handler->event(static function ($item) use ($handler): void {
            fwrite(STDERR, 'render attempted' . PHP_EOL);
            $handler->exceptionHandler($item->getException());
        });
        $handler->exceptionHandler(new RuntimeException('original exception'));
        echo 'continued' . PHP_EOL;
        break;

    case 'redirect-reenters':
        $alternate = (new PlainTextHandler())->setExitCode(99);
        $alternate->event(static function ($item) use ($alternate): void {
            fwrite(STDERR, 'render attempted' . PHP_EOL);
            $alternate->exceptionHandler($item->getException());
        });
        $run = new Run(new PlainTextHandler());
        $run->severity()->excludeSeverityLevels([E_USER_WARNING])->redirectTo(static fn () => $alternate);
        $run->load();
        trigger_error('original exception', E_USER_WARNING);
        echo 'continued' . PHP_EOL;
        break;
}

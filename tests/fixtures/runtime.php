<?php

use MaplePHP\Blunder\Enums\HandlerDecision;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Run;
use MaplePHP\Blunder\Support\PhpRuntime;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class RecordingRuntime extends PhpRuntime
{
    public array $errors = [];
    public array $exceptions = [];
    public array $exitCodes = [];
    public int $shutdowns = 0;

    public function setErrorHandler(Closure $handler, int $mask = E_ALL): ?callable
    {
        $previous = end($this->errors);
        $this->errors[] = [$handler, $mask];
        return $previous === false ? null : $previous[0];
    }

    public function setExceptionHandler(Closure $handler): ?callable
    {
        $previous = end($this->exceptions);
        $this->exceptions[] = $handler;
        return $previous === false ? null : $previous;
    }

    public function restoreErrorHandler(): void
    {
        array_pop($this->errors);
    }

    public function restoreExceptionHandler(): void
    {
        array_pop($this->exceptions);
    }

    public function registerShutdown(Closure $callback): void
    {
        $this->shutdowns++;
    }

    public function terminate(int $status): void
    {
        $this->exitCodes[] = $status;
    }
}

$mode = $argv[1];
if ($mode === 'exit-only') {
    $runtime = new class extends PhpRuntime {
        public function terminate(int $status): void
        {
            echo 'exit requested: ' . $status . PHP_EOL;
            parent::terminate($status);
        }
    };
    $outer = new Run(new SilentHandler());
    $outer->event(static fn () => print('outer' . PHP_EOL));
    $outer->register();
    $inner = new Run(new SilentHandler(), null, $runtime);
    $inner->event(static fn () => print('inner' . PHP_EOL));
    $inner->setExitCode(23)->register();
    eval('function phaseFiveNativeFatal() {} function phaseFiveNativeFatal() {}');
    exit;
}
if ($mode === 'redirect') {
    $http = new HttpMessaging();
    $run = new Run(new SilentHandler(), $http);
    $run->pushHandler(static function (ExceptionItem $item, HttpMessaging $original) use ($http): HandlerDecision {
        fwrite(STDERR, 'stack: ' . $item->getMessage() . ($original === $http ? ' context' : '') . PHP_EOL);
        return HandlerDecision::Continue;
    });
    $run->severity()->excludeSeverityLevels([E_USER_WARNING])->redirectTo(static fn () => new PlainTextHandler());
    $run->event(static function (ExceptionItem $item, HttpMessaging $original, ?ResponseInterface $prepared) use ($http): void {
        fwrite(STDERR, 'event: ' . $item->getMessage() . ($original === $http && $prepared !== null ? ' prepared' : '') . PHP_EOL);
    });
    $run->setExitCode(23)->register();
    trigger_error('routed warning', E_USER_WARNING);
    exit;
}

$runtime = new RecordingRuntime();
if ($mode === 'record') {
    $oldError = static fn () => false;
    $oldException = static fn () => null;
    $runtime->setErrorHandler($oldError, E_USER_WARNING);
    $runtime->setExceptionHandler($oldException);

    $run = new Run(new JsonHandler(), null, $runtime);
    $run->setExitCode(23)->register()->register();
    $current = end($runtime->exceptions);
    ob_start();
    $current(new RuntimeException('fixture exception'));
    $body = ob_get_clean();
    $run->unregister();
    echo json_encode([
        $runtime->shutdowns,
        $runtime->exitCodes,
        $runtime->errors === [[$oldError, E_USER_WARNING]],
        $runtime->exceptions === [$oldException],
        $run->getLastHandledItem()?->getMessage(),
        json_decode($body, true)['message'] ?? null,
    ], JSON_THROW_ON_ERROR);
    exit;
}

$fake = new Run(new SilentHandler(), null, $runtime);
$native = new Run(new SilentHandler());
$native->event(static fn (ExceptionItem $item) => print('native: ' . $item->getSeverity() . PHP_EOL));
$native->setExitCode(23);
if ($mode === 'fake-first') {
    $fake->register()->unregister();
    $native->register();
} else {
    $native->register();
    $fake->register();
}
echo 'runtime shutdown callbacks: ' . $runtime->shutdowns . PHP_EOL;
eval('function phaseFiveNativeFatal() {} function phaseFiveNativeFatal() {}');

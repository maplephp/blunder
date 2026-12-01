<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\AbstractHandler;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Blunder\Trace\Frame;
use MaplePHP\Blunder\Trace\FrameCollection;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('Frame inspection includes causes and source-less calls while preserving legacy metadata', static function (TestCase $case) {
    $previousSetting = ini_set('zend.exception_ignore_args', '0');
    try {
        $cause = array_map(static fn (string $value): LogicException => new LogicException('earliest cause'), ['secret'])[0];
    } finally {
        if ($previousSetting !== false) {
            ini_set('zend.exception_ignore_args', $previousSetting);
        }
    }

    $middle = new RuntimeException('near cause', 1, $cause);
    $outer = new DomainException('top exception', 2, $middle);
    $item = new ExceptionItem($outer);
    $case->expect($item->getPrevious() === $middle)->isTrue()->validate('magic forwarding still returns the nearest cause');
    $case->expect(array_map(static fn (Throwable $error): string => $error->getMessage(), $item->getPreviousExceptions()))
        ->isEqualTo(['near cause', 'earliest cause'])->validate();
    $case->expect($item->getTrace(1)[0]['file'])->isEqualTo(__FILE__)->validate('legacy uses the full path');
    $case->expect($item->getTrace())->isEqualTo($item->getTrace(0))->validate();

    $origins = $item->getFrames(1)->all();
    $case->expect(array_map(static fn (Frame $frame): ?string => $frame->class, $origins))
        ->isEqualTo([DomainException::class, RuntimeException::class, LogicException::class])->validate();
    $case->expect(array_map(static fn (Frame $frame): string => $frame->id, $origins))
        ->isEqualTo(['frame-0-0', 'frame-1-0', 'frame-2-0'])->validate();

    $internal = $item->getFrames()->filter(static fn (Frame $frame): bool =>
        $frame->exceptionIndex === 2 && $frame->position === 1 && $frame->file === null
    );
    $case->expect(count($internal))->isEqualTo(1)->validate();
    [$call] = $internal->all();
    $case->expect($call->argumentTypes)->isEqualTo(['string'])->validate('argument values never enter the frame');
    $case->expect($call->getSource())->isEqualTo([])->validate();

    [$annotated] = $internal->map(static fn (Frame $frame): Frame => $frame->withComment('Call made by PHP'))->all();
    $case->expect([$call->comment, $annotated->comment, $annotated->id])->isEqualTo([null, 'Call made by PHP', $call->id])->validate();
    $case->expect($annotated->withComment(null)->comment)->isNull()->validate();
});

group('Inspection bounds exception chains and frame counts while legacy getTrace(0) stays unlimited', static function (TestCase $case) {
    $chain = null;
    for ($index = 0; $index < 40; $index++) {
        $chain = new RuntimeException((string) $index, 0, $chain);
    }
    $item = new ExceptionItem($chain);
    $case->expect(count($item->getPreviousExceptions()))->isEqualTo(FrameCollection::MAX_EXCEPTION_DEPTH - 1)->validate();
    $case->expect(count($item->getFrames(1)))->isEqualTo(FrameCollection::MAX_EXCEPTION_DEPTH)->validate();

    $nest = static function (int $depth) use (&$nest): RuntimeException {
        return $depth === 0 ? new RuntimeException('deep stack') : $nest($depth - 1);
    };
    $deep = new ExceptionItem($nest(150));
    $case->expect(count($deep->getTrace(0)) > FrameCollection::MAX_FRAMES)->isTrue()->validate();
    $case->expect(count($deep->getFrames()))->isEqualTo(FrameCollection::MAX_FRAMES)->validate();

    $loop = new RuntimeException('cycle');
    (new ReflectionProperty(Exception::class, 'previous'))->setValue($loop, $loop);
    $cycle = new ExceptionItem($loop);
    $case->expect($cycle->getPreviousExceptions())->isEqualTo([])->validate();
    $case->expect(count($cycle->getFrames(1)))->isEqualTo(1)->validate();
});

group('The legacy trace keeps original keys and type names after filtering handler frames', static function (TestCase $case) {
    $exception = new RuntimeException('example');
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [
        ['class' => AbstractHandler::class, 'function' => 'errorHandler'],
        ['file' => __FILE__, 'line' => 5, 'function' => 'call', 'args' => ['parameter' => 'secret', 4 => 23]],
    ]);

    $item = new ExceptionItem($exception);
    $legacy = $item->getTrace(2);
    $case->expect(array_keys($legacy))->isEqualTo([0, 2])->validate();
    $case->expect($legacy[2]['args'])->isEqualTo(['parameter' => 'string', 4 => 'integer'])->validate();
    $call = $item->getFrames(2)->all()[1];
    $case->expect([$call->id, $call->argumentTypes])->isEqualTo(['frame-0-2', $legacy[2]['args']])->validate();
});

group('Trace display shortens paths at a directory boundary and classifies vendor frames', static function (TestCase $case) {
    $root = '/project';
    $trace = FrameCollection::fromTrace([
        0 => ['file' => '/project/src/App.php', 'line' => 17, 'args' => []],
        2 => ['file' => '/project/vendor/dep/src/Service.php', 'line' => 9, 'args' => []],
        4 => ['file' => '/project-backup/src/App.php', 'line' => 3, 'args' => []],
    ], $root)->all();
    [$app, $vendor, $external] = $trace;
    $case->expect([$app->file, $app->getDisplayPath(), $app->getClassification()])
        ->isEqualTo(['/project/src/App.php', 'src/App.php', 'application'])->validate();
    $case->expect([$vendor->id, $vendor->getDisplayPath(), $vendor->getClassification()])
        ->isEqualTo(['frame-0-2', 'vendor/dep/src/Service.php', 'vendor'])->validate();
    $case->expect([$external->getDisplayPath(), $external->getClassification()])
        ->isEqualTo(['/project-backup/src/App.php', 'external'])->validate();
});

group('Source excerpts are lazy, bounded and restricted to eligible local files', static function (TestCase $case) {
    $directory = tempnam(sys_get_temp_dir(), 'blunder-frame-');
    unlink($directory);
    mkdir($directory);
    $file = $directory . '/source.php';
    $frame = static fn (?string $path, ?string $root = null): Frame =>
        new Frame('frame-test', 0, 0, $path, 3, null, null, null, projectRoot: $root);

    try {
        $source = $frame($file, $directory);
        file_put_contents($file, "first\r\n\n" . str_repeat('a', 20000) . "\nlast");
        $lines = $source->getSource(1, 1);
        $case->expect(array_keys($lines))->isEqualTo([2, 3, 4])->validate();
        $case->expect([$lines[2], strlen($lines[3]), $lines[4]])->isEqualTo(['', 4096, 'last'])->validate();

        file_put_contents($file, "1\n2\nchanged\n");
        $case->expect($source->getSource(0, 0))->isEqualTo([3 => 'changed'])->validate('no content cached before request');
        $case->expect($frame($file, __DIR__)->getSource())->isEqualTo([])->validate('outside the configured root');
        $case->expect($frame($file, "invalid\0root")->getSource())->isEqualTo([])->validate();
        $case->expect($frame($directory)->getSource())->isEqualTo([])->validate('directories are not source files');
        $case->expect($frame('php://filter/resource=' . $file)->getSource())->isEqualTo([])->validate('streams are ineligible');
        $case->expect($frame('file://' . $file)->getSource())->isEqualTo([])->validate('file wrappers are ineligible too');
        $case->expect($frame($file . '-missing')->getSource())->isEqualTo([])->validate();

        if (DIRECTORY_SEPARATOR === '/') {
            $link = $file . '-link';
            symlink(__FILE__, $link);
            try {
                $case->expect($frame($link, $directory)->getSource())->isEqualTo([])->validate('symlink escapes the root');
            } finally {
                unlink($link);
            }
        }
    } finally {
        unlink($file);
        rmdir($directory);
    }
});

group('HTML links target matching source blocks and trace-disabled output skips the source', static function (TestCase $case) {
    [$exit, $html, $stderr] = ProcessFixture::run('trace-html.php', 'trace');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    preg_match_all('/id="(frame-[0-9]+-[0-9]+)"/', $html, $blocks);
    preg_match_all('/href="#(frame-[0-9]+-[0-9]+)"/', $html, $links);
    $case->expect($links[1])->isEqualTo($blocks[1])->validate('links follow source block order');
    $case->expect(in_array('frame-1-0', $blocks[1], true))->isTrue()->validate('missing cause source has a matching block');
    $case->expect(str_contains($html, 'Source unavailable.'))->isTrue()->validate();
    $case->expect(str_contains($html, '&lt;script id=&quot;trace-source&quot;&gt;'))->isTrue()->validate();
    $case->expect(str_contains($html, '<script id="trace-source">'))->isFalse()->validate();

    [$exit, $html, $stderr] = ProcessFixture::run('trace-html.php', 'trace-disabled');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($html, 'id="frame-') || str_contains($html, 'trace-source'))->isFalse()->validate();
});

<?php

use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('Suppressed warnings do not render or change the exit status at shutdown', static function (TestCase $case) {
    $result = ProcessFixture::run('lifecycle.php', 'suppressed-warning');
    $case->expect($result)->isEqualTo([0, 'continued' . PHP_EOL, ''])->validate();
});

group('Catching a PHP warning preserves application output and its buffer level', static function (TestCase $case) {
    $result = ProcessFixture::run('lifecycle.php', 'caught-warning');
    $expected = implode(PHP_EOL, ['before', 'during', 'caught catchable warning', 'buffer change: 0', '']);
    $case->expect($result)->isEqualTo([0, $expected, ''])->validate();
});

group('The exit code belongs to the handler that configured it', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', 'separate-handlers');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_ends_with($stdout, 'continued' . PHP_EOL))->isTrue()->validate();
});

group('The real E_USER_ERROR constant has a severity name', static function (TestCase $case) {
    $case->expect(SeverityLevelPool::getSeverityLevel(E_USER_ERROR))->isEqualTo('E_USER_ERROR')->validate();
    $case->expect(SeverityLevelPool::getSeverityLevel(0, 'unknown'))->isEqualTo('unknown')->validate();
});

group('Redirected handlers honor the configured exit code regardless of configuration order', static function (TestCase $case) {
    $case->expect(ProcessFixture::run('redirect-handler.php', 'replace-and-exit'))
        ->isEqualTo([23, 'replacement handled warning' . PHP_EOL . '["event","redirected warning",' . E_USER_WARNING . ',true]' . PHP_EOL, ''])->validate();
    $case->expect(ProcessFixture::run('redirect-handler.php', 'reverse'))
        ->isEqualTo([0, 'continued' . PHP_EOL, ''])->validate();
    [$exit, $stdout, $stderr] = ProcessFixture::run('redirect-handler.php', 'replace');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate('the alternate exit status is deferred');
    $case->expect(str_ends_with($stdout, 'continued' . PHP_EOL))->isTrue()->validate('the owner has no exit configured');
});

group('The CLI trace switch is independent for each handler', static function (TestCase $case) {
    $case->expect(ProcessFixture::run('lifecycle.php', 'separate-traces'))->isEqualTo([0, '[false,true]', ''])->validate();
    [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', 'cli', 'trace-disabled');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($stdout, 'Stack trace:'))->isFalse()->validate();
});

group('Registration is idempotent and restores both PHP callbacks and the previous error mask', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', 'registration');
    $expected = implode(PHP_EOL, [
        'reverse order required',
        'foreign exception preserved',
        'inner: current error handler',
        'foreign remains',
        'outer: restored outer',
        'foreign: restored original',
        'foreign exception: restored original',
        '',
    ]);
    $case->expect([$exit, $stdout])->isEqualTo([0, $expected])->validate($stderr);
    $case->expect(str_contains($stderr, 'original mask excludes this notice'))->isTrue()->validate();
});

group('An active run stays alive after its caller releases it', static function (TestCase $case) {
    $expected = 'handler remains active' . PHP_EOL . 'run released' . PHP_EOL;
    $case->expect(ProcessFixture::run('lifecycle.php', 'strong-registration'))->isEqualTo([0, $expected, ''])->validate();
});

group('A handler can be reused after unregistering and cannot belong to two active runs', static function (TestCase $case) {
    $expected = implode(PHP_EOL, [
        'refused shared handler',
        'first: original settings preserved',
        'second: reused after unregister',
        '',
    ]);
    $case->expect(ProcessFixture::run('lifecycle.php', 'shared-handler'))->isEqualTo([0, $expected, ''])->validate();
});

group('A native fatal is delivered only once to the last registered run', static function (TestCase $case) {
    $diagnostic = '/Cannot redeclare (?:function )?fixtureFatal\(\)/';
    [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', 'native-fatal');
    $case->expect([$exit, $stdout])->isEqualTo([23, 'inner saw E_COMPILE_ERROR' . PHP_EOL])->validate($stderr);
    $case->expect(preg_match($diagnostic, $stderr))->isEqualTo(1)->validate();

    [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', 'unregistered-fatal');
    $case->expect([$exit, $stdout])->isEqualTo([255, ''])->validate($stderr);
    $case->expect(preg_match($diagnostic, $stderr))->isEqualTo(1)->validate();
});

group('Redirecting the E_USER_ERROR deprecation preserves the actual fatal error', static function (TestCase $case) {
    $deprecation = PHP_VERSION_ID >= 80400 ? 'intercepted deprecation: ' . E_DEPRECATED . PHP_EOL : '';
    $expected = $deprecation . 'severity: ' . E_USER_ERROR . PHP_EOL;
    $case->expect(ProcessFixture::run('lifecycle.php', 'legacy-user-error'))->isEqualTo([0, $expected, ''])->validate();
});

group('A real memory exhaustion uses the reserved memory for a single emergency diagnostic', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', 'memory-limit');
    $case->expect([$exit, $stdout])->isEqualTo([23, ''])->validate($stderr);
    $case->expect(substr_count($stderr, 'Blunder fatal error: Allowed memory size'))->isEqualTo(1)->validate();
});

group('Rendering failures log one bounded diagnostic and honor the handler exit status', static function (TestCase $case) {
    foreach (['renderer-throws', 'renderer-warning', 'renderer-reenters'] as $fixture) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('lifecycle.php', $fixture);
        $case->expect([$exit, $stdout])->isEqualTo([23, ''])->validate($fixture);
        $case->expect(substr_count($stderr, 'render attempted'))->isEqualTo(1)->validate($fixture);
        $case->expect(substr_count($stderr, 'Blunder handler failed: original exception'))->isEqualTo(1)->validate($fixture);
        $case->expect(strlen($stderr) < 600 && !str_contains($stderr, "\x1b"))->isTrue()->validate($fixture);
    }
});

group('Silent, direct and redirected handlers stop a recursive listener at its first attempt', static function (TestCase $case) {
    foreach (['silent-reenters', 'direct-reenters', 'redirect-reenters'] as $fixture) {
        $stderr = 'render attempted' . PHP_EOL . 'Blunder handler failed: original exception' . PHP_EOL;
        $case->expect(ProcessFixture::run('lifecycle.php', $fixture))->isEqualTo([0, 'continued' . PHP_EOL, $stderr])
            ->validate($fixture);
    }
});

<?php

use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

// Run explicitly with vendor/bin/unitary --path=tests/regression-lifecycle.php until these cases pass.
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
        ->isEqualTo([23, 'replacement handled warning' . PHP_EOL, ''])->validate();
    $case->expect(ProcessFixture::run('redirect-handler.php', 'reverse'))
        ->isEqualTo([0, 'continued' . PHP_EOL, ''])->validate();
});

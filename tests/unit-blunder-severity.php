<?php

use MaplePHP\Blunder\Enums\BlunderErrorType;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('The severity pool keeps strict masks and handles E_ALL as a group selector', static function (TestCase $case) {
    $pool = new SeverityLevelPool();
    $case->expect($pool->getSeverityLevelMask())->isEqualTo(E_ALL)->validate();
    $case->expect($pool->excludeSeverityLevels([])->getSeverityLevelMask())->isEqualTo(E_ALL)->validate();
    $case->expect($pool->excludeSeverityLevels([E_WARNING])->getSeverityLevelMask())
        ->isEqualTo(E_ALL & ~E_WARNING)->validate('other PHP error bits are retained');
    $case->expect($pool->hasRemovedSeverity(E_ALL))->isFalse()->validate('the group marker is not a diagnostic');

    $pool = new SeverityLevelPool([E_ALL]);
    $case->expect($pool->excludeSeverityLevels([E_USER_NOTICE])->getSeverityLevelMask())
        ->isEqualTo(E_ALL & ~E_USER_NOTICE)->validate('an explicit E_ALL selection can be narrowed');
    $case->expect($pool->excludeSeverityLevels([E_ALL])->getSeverityLevelMask())->isEqualTo(0)->validate();
    $case->expect($pool->hasRemovedSeverity(E_USER_WARNING))->isTrue()->validate();
    $case->expect($pool->hasRemovedSeverity(E_ALL))->isFalse()->validate();

    $groupSelection = new SeverityLevelPool([PHP_INT_MAX => E_ALL]);
    $case->expect($groupSelection->has(E_ALL) === PHP_INT_MAX)->isTrue()->validate('the supplied key is retained');
    $case->expect($groupSelection->excludeSeverityLevels([E_WARNING])->getSeverityLevelMask())
        ->isEqualTo(E_ALL & ~E_WARNING)->validate();

    $case->expect($pool->strict(E_USER_WARNING | E_USER_NOTICE)->getSeverityLevelMask())
        ->isEqualTo(E_USER_WARNING | E_USER_NOTICE)->validate();
    $case->expect($pool->strict(0)->getSeverityLevelMask())->isEqualTo(0)->validate();
    $case->expect($pool->strict()->getSeverityLevelMask())->isEqualTo(E_ALL)->validate();
});

group('Severity exclusions preserve keys and survive clearing or replacing a redirect', static function (TestCase $case) {
    $redirect = static fn (): bool => true;
    foreach ([false, true] as $setRedirectFirst) {
        $pool = new SeverityLevelPool([E_WARNING, 'notice' => E_NOTICE, E_WARNING]);
        $case->expect($pool->has(E_WARNING) === 0)->isTrue()->validate();
        if ($setRedirectFirst) {
            $pool->redirectTo($redirect);
        }
        $pool->excludeSeverityLevels([E_WARNING, E_WARNING, E_USER_NOTICE]);
        $pool->excludeSeverityLevels([E_WARNING]);
        if (!$setRedirectFirst) {
            $pool->redirectTo($redirect);
        }
        $case->expect($pool->has(E_WARNING, true) === 0 && $pool->hasRemovedSeverity(E_WARNING))->isTrue()->validate();
        $case->expect($pool->getSeverityLevelMask())->isEqualTo(E_WARNING | E_NOTICE)->validate();
        $case->expect($pool->listAllSupported())->isEqualTo(['notice' => E_NOTICE, 0 => E_WARNING])->validate();
        $case->expect($pool->redirectTo(null)->getSeverityLevelMask())->isEqualTo(E_NOTICE)->validate();
        $case->expect($pool->hasRemovedSeverity(E_WARNING))->isTrue()->validate();
        $case->expect($pool->redirectTo(static fn (): bool => false)->getSeverityLevelMask())
            ->isEqualTo(E_WARNING | E_NOTICE)->validate();
        $case->expect($pool->setSeverityLevels([E_WARNING])->hasRemovedSeverity(E_WARNING))->isFalse()->validate();
    }
});

group('Severity configuration rejects invalid selectors without partially changing the pool', static function (TestCase $case) {
    $pool = new SeverityLevelPool([E_WARNING]);
    $invalidConfigurations = [
        static fn () => new SeverityLevelPool([(string) E_WARNING]),
        static fn () => $pool->setSeverityLevels([E_NOTICE, false]),
        static fn () => $pool->excludeSeverityLevels([E_WARNING, E_WARNING | E_NOTICE]),
        static fn () => $pool->strict(1 << 20),
        static fn () => $pool->strict(-1),
        static fn () => $pool->silence('', E_WARNING),
        static fn () => $pool->silence("*\0.php", E_WARNING),
        static fn () => $pool->silence(str_repeat('*', PHP_MAXPATHLEN), E_WARNING),
        static fn () => $pool->silence('*.php', 0),
        static fn () => $pool->silence('*.php', E_WARNING | (1 << 20)),
    ];
    foreach ($invalidConfigurations as $configure) {
        $rejected = false;
        try {
            $configure();
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        $case->expect($rejected)->isTrue()->validate();
    }
    $case->expect($pool->getSeverityLevelMask())->isEqualTo(E_WARNING)->validate();
    $case->expect($pool->hasRemovedSeverity(E_WARNING))->isFalse()->validate();
    $case->expect($pool->isSilenced('/app/index.php', E_WARNING))->isFalse()->validate();
});

group('Severity names and fatal classification refer to the PHP diagnostic level', static function (TestCase $case) {
    $case->expect(SeverityLevelPool::getSeverityLevel(E_USER_ERROR, 'unknown'))->isEqualTo('E_USER_ERROR')->validate();
    $case->expect(SeverityLevelPool::getSeverityLevel(0, 'unknown'))->isEqualTo('unknown')->validate();
    $case->expect(SeverityLevelPool::getSeverityLevel(1 << 20))->isNull()->validate();
    $legacyStrict = 1 << 11;
    $case->expect(SeverityLevelPool::getSeverityLevel($legacyStrict))
        ->isEqualTo(($legacyStrict & E_ALL) !== 0 ? 'E_STRICT' : null)->validate();

    $pool = new SeverityLevelPool();
    foreach ([E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR] as $level) {
        $item = new ExceptionItem(new ErrorException('fatal example', 0, $level), $pool);
        $case->expect($item->isLevelFatal() && $pool->isLevelFatal($level) && BlunderErrorType::isFatalLevel($level))
            ->isTrue()->validate((string) $level);
    }
    foreach ([0, E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_ERROR | E_NOTICE] as $level) {
        $item = new ExceptionItem(new ErrorException('nonfatal example', 0, $level), $pool);
        $case->expect($item->isLevelFatal() || $pool->isLevelFatal($level) || BlunderErrorType::isFatalLevel($level))
            ->isFalse()->validate((string) $level);
    }
});

group('Silence rules match both the full path and the diagnostic level', static function (TestCase $case) {
    $pool = (new SeverityLevelPool())
        ->silence('*/vendor/*.php', E_WARNING | E_NOTICE)
        ->silence('*\cache\build?.php');
    $case->expect($pool->isSilenced('/app/vendor/package/test.php', E_WARNING))->isTrue()->validate();
    $case->expect($pool->isSilenced('C:\app\vendor\test.php', E_NOTICE))->isTrue()->validate();
    $case->expect($pool->isSilenced('C:\app\cache\build1.php', E_DEPRECATED))->isTrue()->validate();
    $case->expect($pool->isSilenced('/app/vendor/package/test.php', E_USER_WARNING))->isFalse()->validate();
    $case->expect($pool->isSilenced('/app/src/test.php', E_WARNING))->isFalse()->validate();
    $case->expect($pool->isSilenced('/app/VENDOR/test.php', E_WARNING))->isFalse()->validate();
    $case->expect($pool->isSilenced('/app/vendor/test.php', E_WARNING | E_NOTICE))->isFalse()->validate();
    $case->expect($pool->isSilenced('/app/vendor/' . str_repeat('a', PHP_MAXPATHLEN) . '.php', E_WARNING))
        ->isFalse()->validate('an unsupported path length does not cause a warning during dispatch');
});

group('Run applies severity masks and path rules without overriding PHP error reporting', static function (TestCase $case) {
    [$exit, $stdout, $stderr] = ProcessFixture::run('severity.php', 'strict');
    $case->expect([$exit, $stdout])->isEqualTo([0, 'event: visible warning' . PHP_EOL . 'continued' . PHP_EOL])->validate();
    $case->expect(str_contains($stderr, 'native deprecation'))->isTrue()->validate();
    $case->expect(str_contains($stderr, 'suppressed warning') || str_contains($stderr, 'disabled notice'))
        ->isFalse()->validate();
    $case->expect(ProcessFixture::run('severity.php', 'silence'))
        ->isEqualTo([0, 'event: visible notice' . PHP_EOL . 'continued' . PHP_EOL, ''])->validate();
});

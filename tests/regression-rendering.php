<?php

use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

// Run explicitly with vendor/bin/unitary --path=tests/regression-rendering.php until these cases pass.
group('HTML and preformatted text escape exception messages', static function (TestCase $case) {
    foreach (['html', 'text'] as $format) {
        [$exit, $stdout, $stderr] = ProcessFixture::run('render.php', $format, 'markup');
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($format);
        $case->expect(str_contains($stdout, 'example <b>&</b>'))->isFalse()->validate($format);
        $case->expect(str_contains($stdout, 'example &lt;b&gt;&amp;&lt;/b&gt;'))->isTrue()->validate($format);
    }
});

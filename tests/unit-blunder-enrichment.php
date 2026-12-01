<?php

use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Support\EditorLink;
use MaplePHP\Blunder\Support\LocalSolutionProvider;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Blunder\Trace\Frame;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('Debug tables run once with the original context and are escaped and redacted', static function (TestCase $case) {
    [$exit, $output, $stderr] = ProcessFixture::run('html-enrichment.php', 'exception');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$html, $calls, $exceptionCalls] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $case->expect([$calls, $exceptionCalls])->isEqualTo([['table' => 1, 'badTable' => 1, 'provider' => 0, 'editor' => 0], 1])
        ->validate();
    foreach (['Fixed heading &lt;tag&gt; [redacted]', 'Lazy &amp; heading', 'title="&quot;&gt;&lt;lazy-key&gt;"',
        '&lt;lazy-value&gt;', 'original context', 'alias-[redacted]-end', 'Exception hint &lt;text&gt; [redacted]'] as $visible) {
        $case->expect(str_contains($html, $visible))->isTrue()->validate($visible);
    }
    foreach (['table-credential', 'Failed table', 'failing table', 'unexpected table output', 'Provider hint',
        'Define the variable before using'] as $hidden) {
        $case->expect(str_contains($html, $hidden))->isFalse()->validate($hidden);
    }
});

group('Solutions fall back from failing providers to the first hint and then to a local PHP hint', static function (TestCase $case) {
    foreach (['provider' => 'Provider hint &lt;text&gt; [redacted]', 'builtin' => 'Define the variable before using it,'] as $mode => $hint) {
        [$exit, $output, $stderr] = ProcessFixture::run('html-enrichment.php', $mode);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($mode);
        [$html, $calls, $exceptionCalls] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $case->expect([$calls['provider'], $exceptionCalls])->isEqualTo([1, 0])->validate($mode);
        $case->expect(str_contains($html, $hint) && !str_contains($html, 'unexpected provider output'))->isTrue()->validate($mode);
    }
});

group('The local solution provider recognizes missing methods and classes without loading symbols', static function (TestCase $case) {
    $loads = [];
    $loader = static function (string $class) use (&$loads): void {
        if (str_starts_with($class, 'FixtureMissing')) {
            $loads[] = $class;
        }
    };
    spl_autoload_register($loader);
    try {
        $provider = new LocalSolutionProvider();
        $method = $provider->getSolution(new ExceptionItem(new Error('Call to undefined method FixtureMissing::read()')));
        $class = $provider->getSolution(new ExceptionItem(new Error('Class "FixtureMissingLibrary" not found')));
        $case->expect(str_contains($method ?? '', 'Check the method spelling'))->isTrue()->validate();
        $case->expect(str_contains($class ?? '', 'Composer autoload'))->isTrue()->validate();
        $case->expect($loads)->isEqualTo([])->validate();
    } finally {
        spl_autoload_unregister($loader);
    }
});

group('Editor links encode components, prefer the longest mapping and stay within the project root', static function (TestCase $case) {
    [$exit, $output, $stderr] = ProcessFixture::run('html-enrichment.php', 'builtin');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$html] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $case->expect(str_contains($html, 'editor-fixture://open?file=%2Feditor%20path%2Flongest%2Ffile%20a%26b%23c%2B.php&amp;line=2'))
        ->isTrue()->validate('the query component and its surrounding HTML are encoded independently');
    $case->expect(substr_count($html, 'Open in editor'))->isEqualTo(1)->validate('only the in-project source has a link');
    $case->expect(str_contains($html, 'outside source'))->isFalse()->validate();

    $frame = new Frame('frame-test', 0, 0, __FILE__, 5, null, null, null);
    foreach (['vscode' => 'vscode://file/', 'vscode-insiders' => 'vscode-insiders://file/',
        'phpstorm' => 'phpstorm://open?file=', 'textmate' => 'txmt://open/?url=file:///'] as $preset => $prefix) {
        $editor = new EditorLink();
        $editor->setEditor($preset);
        $case->expect(str_starts_with($editor->forFrame($frame, __DIR__) ?? '', $prefix))->isTrue()->validate($preset);
    }

    foreach (['javascript://open?file={file}&line={line}', 'data://open/{file}/{line}', 'https://other.example/{file}/{line}',
        '//editor/open/{file}/{line}', 'local-editor://open/%0a?file={file}&line={line}'] as $unsafe) {
        $rejected = false;
        try {
            (new HtmlHandler())->setEditor($unsafe);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        $case->expect($rejected)->isTrue()->validate($unsafe);
    }

    $editor = new EditorLink();
    $editor->setEditor(static fn (string $path, int $line): string => 'local-editor://open?file=' . rawurlencode($path) . '&line=' . $line);
    $case->expect(str_contains($editor->forFrame($frame, __DIR__) ?? '', 'line=5'))->isTrue()->validate();
    $editor->setEditor(static fn (): string => 'JavaScript://open?run=blocked');
    $case->expect($editor->forFrame($frame, __DIR__))->isNull()->validate('callback output is also validated');
    $editor->setEditor(null);
    $case->expect($editor->forFrame($frame, __DIR__))->isNull()->validate();
});

group('A failed editor callback does not replace the debug page', static function (TestCase $case) {
    [$exit, $output, $stderr] = ProcessFixture::run('html-enrichment.php', 'editor-fails');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$html, $calls] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $case->expect($calls['editor'])->isEqualTo(1)->validate();
    $case->expect(str_contains($html, 'Undefined variable $fixture') && !str_contains($html, 'unexpected editor output'))
        ->isTrue()->validate();
    $case->expect(str_contains($html, 'Open in editor'))->isFalse()->validate();
});

group('Production render and capture skip all HTML enrichment before evaluation', static function (TestCase $case) {
    [$exit, $output, $stderr] = ProcessFixture::run('html-enrichment.php', 'production');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    [$html, $calls, $exceptionCalls, $captured, $sideOutput] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $case->expect([$calls, $exceptionCalls, $sideOutput])
        ->isEqualTo([['table' => 0, 'badTable' => 0, 'provider' => 0, 'editor' => 0], 0, ''])->validate();
    foreach ([$html, $captured] as $body) {
        $case->expect(str_contains($body, 'Internal Server Error'))->isTrue()->validate();
        foreach (['Undefined variable', 'editor fixture code', 'outside project root', 'table-credential',
            'Open in editor', 'Possible solution', 'example.test'] as $privateText) {
            $case->expect(str_contains($body, $privateText))->isFalse()->validate($privateText);
        }
    }
});

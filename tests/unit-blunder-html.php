<?php

use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Tests\ProcessFixture;
use MaplePHP\Unitary\TestCase;

require_once __DIR__ . '/ProcessFixture.php';

group('The HTML exception document escapes dynamic text and attributes', static function (TestCase $case) {
    [$exit, $html, $stderr] = ProcessFixture::run('render.php', 'html', 'markup');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    $case->expect(str_contains($html, 'example <b>&</b>'))->isFalse()->validate();
    $case->expect(str_contains($html, 'example &lt;b&gt;&amp;&lt;/b&gt;'))->isTrue()->validate();

    [$exit, $html, $stderr] = ProcessFixture::run('html.php');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    foreach (['outer &lt;b&gt;&amp;&lt;/b&gt;', 'prior &lt;tag&gt;', 'title="&quot;&gt;&lt;markup-key&gt;"',
        '&lt;unsafe-value&gt;', 'report&lt;safe&gt;.txt', 'malformed � text', 'application-frames',
        '<details id="vendor-frames">', 'Source unavailable.', 'tests/fixtures/html.php',
        'vendor/missing/[redacted].php', 'BlunderErrorException</strong>: prior'] as $visible) {
        $case->expect(str_contains($html, $visible))->isTrue()->validate($visible);
    }
    $case->expect(str_contains($html, '<unsafe-value>') || str_contains($html, '<tag>'))->isFalse()->validate();
    $case->expect(str_contains($html, '&quot;size&quot;:12'))->isTrue()->validate('the upload metadata is shown');
});

group('HTML context redacts credentials, short values, URI copies and values in traces', static function (TestCase $case) {
    [$exit, $html, $stderr] = ProcessFixture::run('html.php');
    $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
    foreach (['url-credential', 'uri-account', 'uri-credential', 'another-account', 'another-credential',
        'header-token-value', 'header-only-secret', 'referer-secret', 'server-secret-value', 'environment-secret-value',
        'session-secret-value', 'body-secret-value', 'cookie-secret-value', 'custom-secret-value', 'redacted-source-text',
        'alias-79-end', '%37%39', 'process-env-credential', 'process-env-not-a-display-field'] as $secret) {
        $case->expect(str_contains($html, $secret))->isFalse()->validate($secret);
    }
    foreach (['view=readable', 'https://example.test/action?', 'query-readable', 'body-readable', 'session-readable',
        'alias-[redacted]-end', '[redacted]', '@anonymous]'] as $visible) {
        $case->expect(str_contains($html, $visible))->isTrue()->validate($visible);
    }
});

group('HTML context fails closed when sampling limits prevent reliable redaction', static function (TestCase $case) {
    foreach (['overflow', 'recursive'] as $mode) {
        [$exit, $html, $stderr] = ProcessFixture::run('html.php', $mode);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($mode);
        $case->expect(str_contains($html, 'request exceeded diagnostic limits'))->isTrue()->validate($mode);
        $case->expect(str_contains($html, 'overflow-alias-credential') || str_contains($html, 'header-only-secret'))
            ->isFalse()->validate($mode);
        $case->expect(str_contains($html, '<h1 class="headline-2"><strong>Warning:</strong> [redacted]</h1>'))
            ->isTrue()->validate($mode);
    }
});

group('The CGI response uses one matching nonce policy or preserves the host policy', static function (TestCase $case) {
    $previous = null;
    foreach (['generated', 'generated', 'psr-policy', 'native-policy'] as $mode) {
        [$exit, $output, $stderr] = ProcessFixture::runCgi('html.php', $mode);
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate($mode);
        [$headers, $html] = array_pad(explode("\r\n\r\n", $output, 2), 2, '');
        preg_match_all('/^Content-Security-Policy: (.+)\r?$/mi', $headers, $policies);
        preg_match('/<script nonce="([^"]+)">/', $html, $script);
        preg_match('/<style nonce="([^"]+)">/', $html, $styles);
        $nonce = $script[1] ?? '';
        $case->expect(count($policies[1]))->isEqualTo(1)->validate($mode);
        $case->expect($nonce !== '' && $nonce === ($styles[1] ?? null))->isTrue()->validate($mode);
        $policy = trim($policies[1][0] ?? '');
        $case->expect(str_contains($policy, "script-src 'nonce-$nonce'; style-src 'nonce-$nonce'"))->isTrue()->validate($mode);
        $case->expect(str_contains($html, 'onclick=') || str_contains($html, 'style="'))->isFalse()->validate($mode);
        $case->expect(str_contains($html, 'prefers-color-scheme: dark'))->isTrue()->validate($mode);
        if ($mode === 'generated') {
            $case->expect($nonce !== $previous)->isTrue()->validate('a new response uses a new nonce');
        } else {
            $case->expect($policy)->isEqualTo("default-src 'none'; script-src 'nonce-host_nonce42'; style-src 'nonce-host_nonce42'")
                ->validate($mode);
            $case->expect($nonce)->isEqualTo('host_nonce42')->validate($mode);
        }
        $previous = $nonce;
    }

    $rejected = false;
    try {
        (new HtmlHandler())->setCspNonce("invalid'\r\nnonce");
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $case->expect($rejected)->isTrue()->validate('unsafe nonce characters are rejected');
});

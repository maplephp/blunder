<?php

use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Http\Environment;
use MaplePHP\Http\ResponseFactory;
use MaplePHP\Http\ServerRequest;
use MaplePHP\Http\Uri;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$mode = $argv[1] ?? '';
$root = dirname(__DIR__, 2);
$query = 'view=readable&data%5BToKeN%5D=url-credential&pin=79&copy=x%37%39x';
$fullUri = 'https://uri-account:uri-credential@example.test/action?' . $query;
$_SERVER = [
    'REQUEST_METHOD' => 'GET',
    'NEUTRAL_FIRST' => 'early-header-only-secret-copy and alias-79-end',
    'REQUEST_URI' => $fullUri,
    'QUERY_STRING' => $query,
    'OTHER_URL' => 'https://another-account:another-credential@example.test/path',
    'SERVER_TOKEN' => 'server-secret-value',
];
$_ENV = ['ALIAS' => 'copy-url-credential-copy', 'CONFIG_KEY' => 'environment-secret-value'];
$_SESSION = ['context' => ['SeSsIoN_Id' => 'session-secret-value', 'state' => 'session-readable']];
$_COOKIE = [];
$_FILES = [];
$_POST = [];
putenv('BLUNDER_FIXTURE_PRIVATE_KEY=process-env-credential');
putenv('BLUNDER_FIXTURE_DETECTION_ONLY=process-env-not-a-display-field');

$unknown = new class implements JsonSerializable {
    public function __toString(): string
    {
        throw new RuntimeException('Unexpected object conversion');
    }

    public function jsonSerialize(): mixed
    {
        throw new RuntimeException('Unexpected object serialization');
    }
};

$upload = new class implements UploadedFileInterface {
    public function getStream(): StreamInterface
    {
        throw new RuntimeException('Unexpected upload stream access');
    }

    public function moveTo($targetPath): void
    {
        throw new RuntimeException('Unexpected upload move');
    }

    public function getSize(): ?int
    {
        return 12;
    }

    public function getError(): int
    {
        return UPLOAD_ERR_OK;
    }

    public function getClientFilename(): ?string
    {
        return 'C:\private\report<safe>.txt';
    }

    public function getClientMediaType(): ?string
    {
        return 'text/plain';
    }
};

$request = (new ServerRequest(new Uri($fullUri), new Environment()))
    ->withHeader('aUtHoRiZaTiOn', ['Bearer header-token-value'])
    ->withHeader('Cookie', ['unparsed=header-only-secret'])
    ->withHeader('Referer', ['/previous?token=referer-secret'])
    ->withQueryParams(['Nested' => ['ToKeN' => 'url-credential', 'normal' => 'query-readable'], 'pin' => '79'])
    ->withCookieParams(['plain-name' => 'cookie-secret-value'])
    ->withParsedBody(['nested' => (object) ['PASSWORD' => 'body-secret-value', 'normal' => 'body-readable']])
    ->withUploadedFiles(['field' => $upload]);

$context = [
    '"><markup-key>' => '<unsafe-value>',
    'nested' => ['a' => ['PRIVATE-field' => 'custom-secret-value', 'text' => "malformed \xFF text"]],
    'opaque' => $unknown,
    'processAlias' => 'prefix-process-env-credential-suffix',
    'sourceSecret' => 'redacted-source-text',
];
if ($mode === 'overflow') {
    $context['copy'] = 'overflow-alias-credential';
    for ($i = 0; $i < 135; $i++) {
        $context['tokens'][$i] = 'overflow-secret-' . $i;
    }
    $context['tokens'][134] = 'overflow-alias-credential';
}
if ($mode === 'recursive') {
    $context['loop'] = &$context;
}

$policy = "default-src 'none'; script-src 'nonce-host_nonce42'; style-src 'nonce-host_nonce42'";
$response = (new ResponseFactory())->createResponse();
if ($mode === 'psr-policy') {
    $response = $response->withHeader('Content-Security-Policy', [$policy]);
}
if ($mode === 'native-policy') {
    header('Content-Security-Policy: ' . $policy);
}

$handler = new HtmlHandler();
$handler->setHttp(new HttpMessaging($response, $request));
$handler->setProjectRoot($root);
$handler->setRedactionPatterns(['private-*', 'sourceSecret']);
$handler->setContext($context);
if ($mode === 'psr-policy' || $mode === 'native-policy') {
    $handler->setCspNonce('host_nonce42');
}

// Keep fixture configuration outside the visible source window.
// The previous cause uses a vendor path without readable source.
// The line below is displayed as a source excerpt.
// redacted-source-text
$sourceLine = __LINE__ - 1;
$cause = new BlunderErrorException(
    'prior <tag> ' . 'header-only-secret',
    0,
    E_WARNING,
    $root . '/vendor/missing/header-only-secret.php',
    4
);
$message = 'outer <b>&</b> alias-79-end header-only-secret ' . ($mode === 'overflow' ? 'overflow-alias-credential' : '');
$handler->exceptionHandler(new BlunderErrorException($message, 0, E_WARNING, __FILE__, $sourceLine, $cause));

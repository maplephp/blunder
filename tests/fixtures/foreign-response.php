<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\AbstractHandler;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\Handlers\XmlHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class ForeignResponse implements ResponseInterface
{
    private array $headers = ['x-fixture' => ['foreign-response']];
    private int $status = 422;
    private string $reason = 'Unprocessable Content';
    private string $version = '1.1';

    public function __construct(private StreamInterface $body, array $headers)
    {
        $this->headers += $headers;
    }

    public function getProtocolVersion(): string
    {
        return $this->version;
    }

    public function withProtocolVersion(string $version): ResponseInterface
    {
        $copy = clone $this;
        $copy->version = $version;
        return $copy;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    public function getHeader(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, $value): ResponseInterface
    {
        $copy = clone $this;
        $copy->headers[strtolower($name)] = (array)$value;
        return $copy;
    }

    public function withAddedHeader(string $name, $value): ResponseInterface
    {
        return $this->withHeader($name, [...$this->getHeader($name), ...(array)$value]);
    }

    public function withoutHeader(string $name): ResponseInterface
    {
        $copy = clone $this;
        unset($copy->headers[strtolower($name)]);
        return $copy;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): ResponseInterface
    {
        $copy = clone $this;
        $copy->body = $body;
        return $copy;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface
    {
        $copy = clone $this;
        $copy->status = $code;
        $copy->reason = $reasonPhrase;
        return $copy;
    }

    public function getReasonPhrase(): string
    {
        return $this->reason;
    }
}

$format = $argv[1];
$mode = $argv[2] ?? 'foreign';
$method = $argv[3] ?? 'GET';
$body = new Stream(Stream::TEMP);
$body->write('original application body');
$body->seek(4);
$headers = [
    'set-cookie' => ['a=1; Path=/', 'b=2; Expires=Wed, 21 Oct 2030 07:28:00 GMT'],
    'location' => ['https://example.test/temporary'],
    'content-type' => ['application/octet-stream'],
    'content-length' => ['9999'],
    'content-encoding' => ['gzip'],
    'transfer-encoding' => ['chunked'],
    'etag' => ['"application"'],
    'last-modified' => ['Wed, 21 Oct 2030 07:28:00 GMT'],
    'content-range' => ['bytes 0-5/6'],
    'digest' => ['sha-256=stale'],
    'content-digest' => ['sha-256=:stale:'],
    'repr-digest' => ['sha-256=:stale:'],
    'cache-control' => ['public, max-age=900'],
    'expires' => ['Wed, 21 Oct 2030 07:28:00 GMT'],
    'surrogate-control' => ['max-age=900'],
];
$response = match ($mode) {
    'maple', 'repeat' => new Response($body, new Headers($headers + ['x-fixture' => ['maple-response']]), 418, 'Fixture status'),
    'success-status' => new Response($body, new Headers($headers), 200),
    'legacy' => new Response($body, new Headers(['x-fixture' => ['legacy-response']]), 410),
    default => new ForeignResponse($body, $headers),
};
$request = (new HttpMessaging())->request()->withMethod($method);
$http = new HttpMessaging($response, $request);

$handler = match ($format) {
    'xml' => new XmlHandler(),
    'json-api' => (new JsonHandler())->useJsonApi()->enableTraceLines(false),
    'silent' => new SilentHandler(),
    'legacy' => new class extends AbstractHandler {
        public function exceptionHandler(Throwable $exception): void
        {
            $this->emitter(new ExceptionItem($exception));
        }
    },
    default => new JsonHandler(),
};
$handler->setHttp($http);
$events = [];
$handler->event(static function (ExceptionItem $error, HttpMessaging $context, ?ResponseInterface $prepared = null) use (&$events, $handler, $http, $format): void {
    $current = $handler->getHttp();
    if ($context !== $http || $current->request() !== $http->request() || $current->stream() !== $current->response()->getBody()) {
        throw new RuntimeException('The listener did not keep its original context and request.');
    }
    if (($format === 'silent' || $format === 'legacy') !== ($prepared === null)) {
        throw new RuntimeException('An error response was prepared unexpectedly.');
    }
    if ($prepared !== null && ($current->response() !== $prepared || !str_contains($prepared->getBody()->getContents(), $error->getMessage()))) {
        throw new RuntimeException('The listener did not receive the prepared error body.');
    }
    $events[] = $error->getMessage();
});

if ($mode === 'foreign' || $mode === 'listener-fails') {
    header('ETag: "queued"');
    header('Last-Modified: Wed, 21 Oct 2030 07:28:00 GMT');
    header('Content-Range: bytes 0-10/11');
    header('Content-MD5: queued');
    header('CDN-Cache-Control: max-age=900');
    header('Cache-Control: public, max-age=900');
    header('Pragma: cache');
    header('Age: 100');
}

if ($mode === 'headers-sent') {
    http_response_code(201);
    header('X-Before: preserved');
    echo 'already written ';
    flush();
}
if ($mode === 'listener-fails') {
    $handler->event(static function (): void {
        throw new RuntimeException('The listener could not process the error.');
    });
}

if ($mode === 'repeat') {
    ob_start();
    $handler->exceptionHandler(new RuntimeException('first report'));
    $first = ob_get_clean();
    ob_start();
    $handler->exceptionHandler(new RuntimeException('second report'));
    $second = ob_get_clean();
    echo json_encode([$first, $second, $events, $body->tell(), (string)$body, $response->getHeaders(), $handler->getHttp() === $http]);
} else {
    $handler->exceptionHandler(new RuntimeException('foreign response message'));
    if ($format !== 'legacy' && ($body->tell() !== 4 || (string)$body !== 'original application body' ||
        $response->getHeaders()['content-type'] !== ['application/octet-stream'] ||
        $response->getHeaders()['cache-control'] !== ['public, max-age=900'] || $handler->getHttp() !== $http)) {
        throw new RuntimeException('The application response was changed.');
    }
    if ($mode !== 'listener-fails' && $events !== ['foreign response message']) {
        throw new RuntimeException('Expected exactly one error event.');
    }
}

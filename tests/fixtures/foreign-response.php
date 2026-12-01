<?php

use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\XmlHandler;
use MaplePHP\Blunder\HttpMessaging;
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

    public function __construct(private StreamInterface $body)
    {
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

$handler = ($argv[1] === 'xml') ? new XmlHandler() : new JsonHandler();
$handler->setHttp(new HttpMessaging(new ForeignResponse(new Stream(Stream::TEMP))));
$handler->exceptionHandler(new RuntimeException('foreign response message'));

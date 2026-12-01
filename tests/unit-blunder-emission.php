<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\SilentHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Support\ErrorResponse;
use MaplePHP\Blunder\Support\ResponseEmitter;
use MaplePHP\Blunder\Support\ResponseOutput;
use MaplePHP\Http\Headers;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\TestCase;

$recordOutput = static function (bool $sent = false): ResponseOutput {
    return new class($sent) implements ResponseOutput {
        public array $statuses = [];
        public array $removed = [];
        public array $headers = [];
        public array $chunks = [];

        public function __construct(private bool $sent)
        {
        }

        public function headersSent(): bool
        {
            return $this->sent;
        }

        public function status(string $version, int $status, string $reason): void
        {
            $this->statuses[] = [$version, $status, $reason];
        }

        public function removeHeader(string $name): void
        {
            $this->removed[] = $name;
        }

        public function header(string $name, string $value, bool $replace): void
        {
            $this->headers[] = [strtolower($name), $value, $replace];
        }

        public function write(string $chunk): void
        {
            $this->chunks[] = $chunk;
        }
    };
};

group('The emitter sends repeated fields and streams without relying on the size or seeking', static function (TestCase $case) use ($recordOutput) {
    $payload = str_repeat('example', 3000);
    $resource = fopen('php://temp', 'r+');
    fwrite($resource, $payload);
    rewind($resource);
    $body = new class($resource) extends Stream {
        public function getSize(): ?int
        {
            throw new LogicException('A streaming emitter does not ask for the body size.');
        }

        public function isSeekable(): bool
        {
            return false;
        }

        public function rewind(): void
        {
            throw new LogicException('A streaming emitter does not rewind a non-seekable body.');
        }
    };
    $response = new Response($body, new Headers([
        'set-cookie' => ['a=1', 'b=2'],
        'x-fixture' => ['first', 'second'],
        'location' => ['https://example.test/temporary'],
    ]), 429, 'Fixture status', '1.0');
    $output = $recordOutput();
    (new ResponseEmitter($output))->emit($response, 'GET');

    $case->expect($output->statuses)->isEqualTo([['1.0', 429, 'Fixture status']])->validate();
    $case->expect($output->headers)->isEqualTo([
        ['set-cookie', 'a=1', false],
        ['set-cookie', 'b=2', false],
        ['x-fixture', 'first', true],
        ['x-fixture', 'second', false],
    ])->validate();
    $case->expect(implode('', $output->chunks))->isEqualTo($payload)->validate();
    $case->expect(count($output->chunks) > 1 && max(array_map('strlen', $output->chunks)) <= 8192)->isTrue()->validate();
});

group('The emitter leaves sent headers untouched and suppresses bodyless responses', static function (TestCase $case) use ($recordOutput) {
    $body = new Stream(Stream::TEMP);
    $body->write('example body');
    $headers = new Headers(['content-length' => ['12'], 'x-fixture' => ['keep']]);
    $output = $recordOutput(true);
    (new ResponseEmitter($output))->emit(new Response($body, $headers, 400), 'GET');
    $case->expect([$output->statuses, $output->removed, $output->headers, $output->chunks])
        ->isEqualTo([[], [], [], ['example body']])->validate();

    foreach ([[101, 'GET'], [204, 'GET'], [205, 'GET'], [304, 'GET'], [422, 'HEAD'], [200, 'CONNECT']] as [$status, $method]) {
        $output = $recordOutput();
        (new ResponseEmitter($output))->emit(new Response($body, $headers, $status), $method);
        $case->expect($output->chunks)->isEqualTo([])->validate("$method $status");
        $case->expect($output->statuses[0][1] ?? null)->isEqualTo($status)->validate("$method $status");
        $case->expect(in_array('content-length', array_column($output->headers, 0), true))
            ->isEqualTo($status === 304 || $method === 'HEAD')->validate("$method $status framing");
    }
});

group('Pure formatting produces no event, output, or response mutation', static function (TestCase $case) {
    $http = new HttpMessaging();
    $http->response()->getBody()->write('application content');
    $item = new ExceptionItem(new RuntimeException('formatted text'));
    $events = 0;
    foreach ([new JsonHandler(), new HtmlHandler(), new SilentHandler()] as $handler) {
        $formatter = new ReflectionMethod($handler, 'formatException');
        $handler->setHttp($http);
        $handler->setExitCode(88);
        $handler->event(static function () use (&$events): void {
            $events++;
        });
        ob_start();
        try {
            $result = $formatter->invoke($handler, $item);
        } finally {
            $output = ob_get_clean();
        }
        $case->expect($output)->isEqualTo('')->validate();
        $case->expect($handler instanceof SilentHandler ? $result === null : str_contains($result, 'formatted text'))
            ->isTrue()->validate();
    }
    $case->expect([$events, (string)$http->response()->getBody(), $http->response()->getStatusCode()])
        ->isEqualTo([0, 'application content', 200])->validate();
});

group('An explicitly selected status wins over the source response status', static function (TestCase $case) {
    $sourceResponse = new Response(new Stream(Stream::TEMP), status: 418);
    $response = ErrorResponse::prepare($sourceResponse, 'example body', 'text/plain; charset=utf-8', 503);
    $case->expect([$response->getStatusCode(), $sourceResponse->getStatusCode()])->isEqualTo([503, 418])->validate();
    $case->expect([$response->getHeader('content-type'), $sourceResponse->getHeader('content-type')])
        ->isEqualTo([['text/plain; charset=utf-8'], []])->validate();
});

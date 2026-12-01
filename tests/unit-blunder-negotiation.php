<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\HttpStatusExceptionInterface;
use MaplePHP\Blunder\SeverityLevelPool;
use MaplePHP\Blunder\Support\AcceptNegotiator;
use MaplePHP\Blunder\Support\HandlerFactory;
use MaplePHP\Blunder\Support\HttpStatusResolver;
use MaplePHP\Unitary\TestCase;

group('The most specific matching media range controls its quality', static function (TestCase $case) {
    foreach ([
        [null, 'text/html'],
        ['*/*', 'text/html'],
        ['text/*', 'text/html'],
        ['text/plain, text/html', 'text/plain'],
        ['application/xml;q=0.8, application/json;q=0.8', 'application/xml'],
        ['application/*;q=0.8, text/plain;q=0.8', 'text/plain'],
        ['text/html;q=0.2, application/xml;q=0.9', 'application/xml'],
        ['text/html;q=0, */*;q=0.8', 'application/json'],
        ['text/*;q=0, */*;q=0.8, text/plain;q=0.9', 'text/plain'],
        ['application/*;q=0.9, application/json;q=0.1, text/html;q=0.5', 'application/vnd.api+json'],
        ['text/html;q=0, application/*;q=0, text/plain;q=0, */*;q=1', null],
        ['*/*;q=0', null],
        ['image/png, application/*+json', null],
        ['', null],
    ] as [$accept, $expected]) {
        $case->expect(AcceptNegotiator::select($accept))->isEqualTo($expected)->validate($accept ?? 'absent');
    }
});

group('Negotiation matches supported parameters and keeps quoted field members together', static function (TestCase $case) {
    foreach ([
        ['APPLICATION/JSON; CHARSET="UTF-8"', 'application/json'],
        ['application/json;charset=iso-8859-1', null],
        ['text/html;level=1', null],
        ['text/plain;charset=utf-8;q=0, text/plain;q=1, text/*;q=0.3', 'text/html'],
        ['text/plain;q=0, text/plain;charset=utf-8;q=0.5', 'text/plain'],
        ['text/plain;q=0.1;invalid="one,two;three", application/json;q=0.2', 'application/json'],
        ['text/plain;invalid="one,\\"two;three", application/json', 'application/json'],
        ['application/vnd.api+json;ext="urn:unsupported", application/json;q=0.2', 'application/json'],
        ['application/vnd.api+json;profile="urn:unknown"', 'application/vnd.api+json'],
        ['application/vnd.api+json;charset=utf-8', null],
        ['application/json;q=1.1, text/html;q=0.1', 'text/html'],
        ['application/json;q="1"', null],
        ['application/json;q=0.8;q=0.9, text/html;q=0.2', 'text/html'],
        ['application/json;q=0.0001, text/html;q=0.001', 'text/html'],
    ] as [$accept, $expected]) {
        $case->expect(AcceptNegotiator::select($accept))->isEqualTo($expected)->validate($accept);
    }
});

group('The response varies by Accept alongside existing variance fields', static function (TestCase $case) {
    $response = (new HttpMessaging())->response();
    $prepared = HandlerFactory::varyByAccept($response->withHeader('Vary', ['Origin, User-Agent', 'Accept-Encoding']));
    $case->expect($prepared->getHeader('Vary'))->isEqualTo(['Origin, User-Agent', 'Accept-Encoding', 'Accept'])->validate();
    foreach (['Origin, aCCEPT', '*'] as $vary) {
        $existing = $response->withHeader('Vary', $vary);
        $case->expect(HandlerFactory::varyByAccept($existing)->getHeader('Vary'))->isEqualTo([$vary])->validate();
    }
});

group('HTTP status uses the valid top-level exception status before the original response', static function (TestCase $case) {
    $exception = static fn (int $status): RuntimeException&HttpStatusExceptionInterface => new class ($status) extends RuntimeException implements HttpStatusExceptionInterface {
        public function __construct(private int $status)
        {
            parent::__construct('debug exception', 413);
        }

        public function getHttpStatusCode(): int
        {
            return $this->status;
        }
    };

    foreach ([
        [$exception(400), 418, 400],
        [$exception(599), 418, 599],
        [$exception(399), 418, 418],
        [$exception(600), 202, 500],
        [new RuntimeException('ordinary exception code', 404), 200, 500],
        [new RuntimeException('wrapper', 0, $exception(422)), 409, 409],
        [new RuntimeException('ordinary exception'), 404, 404],
    ] as [$reported, $response, $expected]) {
        $case->expect(HttpStatusResolver::resolve($reported, $response))->isEqualTo($expected)->validate();
    }
});

group('Deprecation counts are opt-in, grouped by origin, and keep bounded records', static function (TestCase $case) {
    $pool = new SeverityLevelPool();
    $item = static fn (string $message, int $severity = E_USER_DEPRECATED, int $line = 4) =>
        new ExceptionItem(new ErrorException($message, 0, $severity, '/app/example.php', $line));
    $case->expect($pool->recordDeprecation($item('duplicate')))->isFalse()->validate();
    $pool->collectDeprecations();
    $case->expect($pool->recordDeprecation($item('warning', E_WARNING)))->isFalse()->validate();

    $pool->recordDeprecation($item('duplicate'));
    $pool->recordDeprecation($item('duplicate'));
    $pool->recordDeprecation($item('duplicate', E_DEPRECATED));
    $pool->recordDeprecation($item('duplicate', line: 5));
    $long = str_repeat('x', 1024);
    $pool->recordDeprecation($item($long . 'a'));
    $pool->recordDeprecation($item($long . 'b'));
    for ($index = 0; $index < 100; $index++) {
        $pool->recordDeprecation($item('unique ' . $index));
    }
    $case->expect($pool->recordDeprecation($item('unique 99')))->isTrue()->validate();
    $pool->recordDeprecation($item('duplicate'));
    $summary = $pool->getDeprecations();
    $case->expect([$summary['total'], count($summary['entries']), $summary['overflow']])->isEqualTo([108, 100, 6])->validate();
    $case->expect($summary['entries'][0])->isEqualTo([
        'severity' => E_USER_DEPRECATED,
        'message' => 'duplicate',
        'file' => '/app/example.php',
        'line' => 4,
        'count' => 3,
    ])->validate();
    $case->expect([$summary['entries'][1]['severity'], $summary['entries'][2]['line']])->isEqualTo([E_DEPRECATED, 5])->validate();
    $case->expect([$summary['entries'][3]['message'], $summary['entries'][4]['message']])->isEqualTo([$long, $long])->validate();

    $pool->collectDeprecations(false);
    $case->expect($pool->recordDeprecation($item('after disabling')))->isFalse()->validate();
    $case->expect($pool->getDeprecations())->isEqualTo($summary)->validate();
});

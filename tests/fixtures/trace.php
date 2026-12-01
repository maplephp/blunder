<?php

use MaplePHP\Blunder\ExceptionItem;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

ini_set('zend.exception_ignore_args', '0');
$inner = static fn (string $secret, int $number, array $list) => new RuntimeException('example error');
$outer = static fn () => $inner('secret value', 9, ['secret item']);
$item = new ExceptionItem($outer());

echo json_encode([$item->getTrace(), $item->getTrace(0), $item->getTrace(2)], JSON_THROW_ON_ERROR);

<?php

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\Interfaces\SolutionInterface;
use MaplePHP\Blunder\Interfaces\SolutionProviderInterface;
use MaplePHP\Blunder\Run;
use MaplePHP\Http\Environment;
use MaplePHP\Http\ResponseFactory;
use MaplePHP\Http\ServerRequest;
use MaplePHP\Http\Uri;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class EnrichedFixtureException extends ErrorException implements SolutionInterface
{
    public static int $calls = 0;

    public function getSolution(): ?string
    {
        self::$calls++;
        return 'Exception hint <text> table-credential';
    }
}

$mode = $argv[1];
$calls = ['table' => 0, 'badTable' => 0, 'provider' => 0, 'editor' => 0];
$_SERVER = ['REQUEST_METHOD' => 'GET'];
$_SESSION = [];
$_COOKIE = [];
$_FILES = [];
$_ENV = [];
$request = new ServerRequest(new Uri('https://example.test/fixture'), new Environment());
$response = (new ResponseFactory())->createResponse();
$http = new HttpMessaging($response, $request);

$directory = tempnam(sys_get_temp_dir(), 'blunder-editor-');
unlink($directory);
mkdir($directory);
mkdir($directory . '/app');
mkdir($directory . '/app/nested');
mkdir($directory . '/app-shadow');
$file = $directory . '/app/nested/file a&b#c+.php';
$outside = $directory . '/app-shadow/blocked.php';
file_put_contents($file, "<?php\n// editor fixture code\n");
file_put_contents($outside, "<?php\n// outside source\n");

try {
    $handler = new HtmlHandler();
    $handler->setHttp($http);
    $handler->setProjectRoot($directory . '/app');
    $handler->addDataTable('Fixed heading <tag> table-credential', ['api_token' => 'table-credential']);
    $handler->addDataTable('Failed table', static function () use (&$calls): never {
        $calls['badTable']++;
        echo '<unexpected table output>';
        throw new RuntimeException('failing table');
    });
    $handler->addDataTable('Lazy & heading', static function (ExceptionItem $error, HttpMessagingInterface $original) use ($http, $response, &$calls): array {
        $calls['table']++;
        return [
            '"><lazy-key>' => '<lazy-value>',
            'context' => $original === $http && $original->response() === $response ? 'original context' : 'different context',
            'error' => $error->getMessage(),
            'alias' => 'alias-table-credential-end',
        ];
    });
    $handler->addSolutionProvider(new class($calls) implements SolutionProviderInterface {
        public function __construct(private array &$calls)
        {
        }

        public function getSolution(ExceptionItem $exception): ?string
        {
            $this->calls['provider']++;
            echo '<unexpected provider output>';
            throw new RuntimeException('failing provider');
        }
    });
    $handler->addSolutionProvider(new class($mode) implements SolutionProviderInterface {
        public function __construct(private string $mode)
        {
        }

        public function getSolution(ExceptionItem $exception): ?string
        {
            return $this->mode === 'provider' ? 'Provider hint <text> table-credential' : null;
        }
    });
    $handler->setPathMappings([
        $directory . '/app' => '/editor/base',
        $directory . '/app/./nested/' => '/editor path/longest',
    ]);

    if ($mode === 'production' || $mode === 'editor-fails') {
        $handler->setEditor(static function (string $path, int $line) use (&$calls): ?string {
            $calls['editor']++;
            echo '<unexpected editor output>';
            throw new RuntimeException('failing editor');
        });
    } else {
        $handler->setEditor('editor-fixture://open?file={file}&line={line}');
    }

    $previous = new ErrorException('outside project root', 0, E_WARNING, $outside, 2);
    $exception = $mode === 'exception' || $mode === 'production'
        ? new EnrichedFixtureException('Undefined variable $fixture', 0, E_WARNING, $file, 2, $previous)
        : new BlunderErrorException('Undefined variable $fixture', 0, E_WARNING, $file, 2, $previous);

    ob_start();
    if ($mode === 'production') {
        $run = (new Run($handler, $http))->production();
        $run->disableExitCode();
        $formatted = $run->render($exception);
        $captured = $run->capture($exception);
        $output = ob_get_clean();
        echo json_encode(
            [$formatted, $calls, EnrichedFixtureException::$calls, $captured->body, $output],
            JSON_THROW_ON_ERROR
        );
    } else {
        $handler->exceptionHandler($exception);
        $html = ob_get_clean();
        echo json_encode([$html, $calls, EnrichedFixtureException::$calls], JSON_THROW_ON_ERROR);
    }
} finally {
    unlink($outside);
    unlink($file);
    rmdir($directory . '/app-shadow');
    rmdir($directory . '/app/nested');
    rmdir($directory . '/app');
    rmdir($directory);
}

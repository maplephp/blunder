<?php

declare(strict_types=1);

namespace MaplePHP\Blunder\Tests;

use RuntimeException;

final class ProcessFixture
{
    /**
     * Run a fixture with the same PHP binary as Unitary.
     *
     * @param string $fixture PHP filename under tests/fixtures.
     * @param string ...$arguments Arguments passed to the fixture.
     * @return array{int, string, string} Exit status, stdout, and stderr.
     */
    public static function run(string $fixture, string ...$arguments): array
    {
        return self::runCommand([
            PHP_BINARY,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-d', 'error_reporting=' . E_ALL,
            __DIR__ . '/fixtures/' . $fixture,
            ...$arguments,
        ]);
    }

    /**
     * Run a fixture in the CGI SAPI so headers are observable on stdout.
     *
     * @param string $fixture PHP filename under tests/fixtures.
     * @param string ...$arguments Arguments passed to the fixture.
     * @return array{int, string, string} Exit status, stdout, and stderr.
     */
    public static function runCgi(string $fixture, string ...$arguments): array
    {
        return self::runCommand([
            getenv('BLUNDER_PHP_CGI') ?: 'php-cgi',
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-d', 'output_buffering=0',
            '-d', 'register_argc_argv=1',
            __DIR__ . '/fixtures/' . $fixture,
            ...$arguments,
        ]);
    }

    /**
     * @param list<string> $command Executable and its arguments.
     * @return array{int, string, string} Exit status, stdout, and stderr.
     */
    private static function runCommand(array $command): array
    {
        // Files let the child write either stream without waiting for the parent to drain a pipe.
        $stdout = tmpfile();
        $stderr = tmpfile();
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Could not open fixture output files.');
        }

        try {
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes, dirname(__DIR__));
            if ($process === false) {
                throw new RuntimeException('Could not start PHP fixture ' . $command[0]);
            }

            fclose($pipes[0]);
            $exit = proc_close($process);
            rewind($stdout);
            rewind($stderr);

            return [$exit, stream_get_contents($stdout), stream_get_contents($stderr)];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }
}

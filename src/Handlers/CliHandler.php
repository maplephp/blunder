<?php

/**
 * Class CliHandler
 *
 * Handles exceptions for CLI environments by outputting a colorized and formatted
 * ANSI-compatible error message. Includes file info, severity, stack trace (optional),
 * and message formatting for improved readability in terminal applications.
 *
 * Uses terminal styling when the selected output stream supports it.
 * Ideal for command-line tools, artisan scripts, or cron jobs.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Support\PhpResponseOutput;
use MaplePHP\Blunder\Support\ProductionRenderer;
use MaplePHP\Blunder\Support\ResponseOutput;
use MaplePHP\Blunder\Trace\FrameCollection;
use MaplePHP\Prompts\Themes\Ansi;
use Throwable;

final class CliHandler extends TextHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'text/plain; charset=utf-8';

    private bool $colorEnabled = true;
    private bool $writeToStderr = false;
    private bool $showCodeExcerpt = false;

    /**
     * Allow color on output terminals supported by Prompts.
     * @param bool $enable False forces plain output. True restores automatic detection and honors NO_COLOR.
     * @return $this
     */
    public function enableColor(bool $enable = true): self
    {
        $this->colorEnabled = $enable;
        return $this;
    }

    /**
     * Choose the CLI destination for formatted reports.
     * @param bool $enable True sends the report to STDERR. False uses normal PHP output.
     * @return $this
     */
    public function useStderr(bool $enable = true): self
    {
        $this->writeToStderr = $enable;
        return $this;
    }

    /**
     * Include source lines around the origin of the error while traces are enabled.
     * @param bool $enable True to read a short excerpt from the project directory.
     * @return $this
     */
    public function enableCodeExcerpt(bool $enable = true): self
    {
        $this->showCodeExcerpt = $enable;
        return $this;
    }

    /**
     * Format the CLI report without writing it to a stream.
     * @param ExceptionItem $exception Error data to format.
     * @return string The rendered report.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        return $this->formatReport($exception);
    }

    /**
     * Generate a report with source information, optional trace, and previous causes.
     * @param ExceptionItem|Throwable $exception Error to describe.
     * @return string The full report. Soft exceptions begin with Notice.
     */
    #[\Override]
    public function getErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($this->production) {
            return ProductionRenderer::message();
        }
        $item = $exception instanceof Throwable ? new ExceptionItem($exception) : $exception;
        return $this->formatReport($item);
    }

    /**
     * Format the detailed console report after the caller has selected development mode.
     * @param ExceptionItem $item Reported error.
     * @return string The diagnostic report for the selected terminal.
     */
    private function formatReport(ExceptionItem $item): string
    {
        $ansi = $this->getAnsi();
        $report = $this->formatHeadline($item, $ansi);
        $causes = $this->terminalText($this->formatCauses($item));
        if ($item->getException() instanceof BlunderSoftException) {
            return $report . $causes;
        }

        $file = $this->terminalText($this->getExceptionPath($item->getException()));
        $report .= " \n\n" . $this->style('File: ', 'bold', $ansi) . $file . ':' . $this->style((string)$item->getLine(), 'bold', $ansi) . "\n\n";
        if ($this->enabledTraceLines) {
            if ($this->showCodeExcerpt) {
                $report .= $this->formatExcerpt($item);
            }
            $report .= $this->style('Stack trace:', 'bold', $ansi) . "\n" . $this->formatTrace($item, $ansi) . "\n";
        }

        return $report . $causes . "\n";
    }

    /**
     * Generate the compact error heading used by CLI consumers.
     * @param ExceptionItem|Throwable $exception Error to summarize.
     * @return string The heading without stack or cause details.
     */
    public function getSmallErrorMessage(ExceptionItem|Throwable $exception): string
    {
        if ($this->production) {
            return ProductionRenderer::message();
        }
        $item = $exception instanceof Throwable ? new ExceptionItem($exception) : $exception;
        return $this->formatHeadline($item, $this->getAnsi());
    }

    /**
     * Choose the writer that matches the terminal capability check.
     * @return ResponseOutput Output sink for the selected destination.
     */
    #[\Override]
    protected function getResponseOutput(): ResponseOutput
    {
        return $this->writeToStderr ? new PhpResponseOutput($this->terminalStream()) : parent::getResponseOutput();
    }

    /**
     * Format the first line shared by the full and compact reports.
     * @param ExceptionItem $item Error data to format.
     * @param Ansi|null $ansi Terminal formatter, or null for plain output.
     * @return string The exception heading or soft notice.
     */
    private function formatHeadline(ExceptionItem $item, ?Ansi $ansi): string
    {
        $message = $this->terminalText($item->getMessage());
        $message = preg_replace('/[^\S\n]+/', ' ', $message) ?? $message;
        if ($item->getException() instanceof BlunderSoftException) {
            return $this->style('Notice: ', ['bold', 'red'], $ansi) . $message;
        }

        return "\n" . $this->style($item->getType() . ' ', 'red', $ansi) .
            $this->style('(' . ($item->getSeverityConstant() ?? '') . ')', 'italic', $ansi) . ': ' .
            $this->style($message . ' ', 'bold', $ansi);
    }

    /**
     * Format the current exception's stack with argument types and shortened paths.
     * @param ExceptionItem $item Error whose stack is displayed.
     * @param Ansi|null $ansi Terminal formatter, or null for plain output.
     * @return string One frame per line, ending with the main frame.
     */
    private function formatTrace(ExceptionItem $item, ?Ansi $ansi): string
    {
        $frames = FrameCollection::fromTrace($item->getTrace($this->getMaxTraceLevel()), $this->projectRoot);
        $position = 0;
        $lines = [];
        foreach ($frames as $frame) {
            $position = $frame->position;
            $file = $this->projectRoot === null ? $frame->file : $frame->getDisplayPath();
            $name = ($frame->class ?? '') . ($frame->type ?? ':') . ($frame->function ?? 'void');
            $lines[] = $this->style("#$position ", 'bold', $ansi) . $this->terminalText($file ?? '0') . ':' .
                $this->style((string)($frame->line ?? 0), 'bold', $ansi) . ': ' .
                $this->terminalText($name) . '(' . implode(', ', $frame->argumentTypes) . ')';
        }
        $lines[] = $this->style('#' . ($position + 1), 'bold', $ansi) . ' {main}';
        return implode("\n", $lines);
    }

    /**
     * Read a bounded excerpt from the project directory around the error's origin.
     * @param ExceptionItem $item Error with the source location.
     * @return string The excerpt, or an empty string when the source cannot be read.
     */
    private function formatExcerpt(ExceptionItem $item): string
    {
        $root = $this->projectRoot ?? getcwd();
        if ($root === false) {
            return '';
        }

        $origin = FrameCollection::fromTrace($item->getTrace(1), $root)->all()[0];
        $lines = $origin->getSource(2, 2);
        if ($lines === []) {
            return '';
        }

        $result = "Code excerpt:\n";
        foreach ($lines as $number => $line) {
            $marker = $number === $origin->line ? '>' : ' ';
            $result .= sprintf("%s %d | %s\n", $marker, $number, $this->terminalText($line));
        }
        return $result . "\n";
    }

    /**
     * Check the destination before allowing Prompts to detect terminal styling support.
     * @return Ansi|null Formatter that applies Prompts terminal support, or null for plain output.
     */
    private function getAnsi(): ?Ansi
    {
        $stream = $this->terminalStream();
        $term = getenv('TERM');
        $noColor = getenv('NO_COLOR');
        if (!$this->colorEnabled || !is_resource($stream) || !stream_isatty($stream) ||
            $term === false || $term === '' || strcasecmp($term, 'dumb') === 0 ||
            ($noColor !== false && $noColor !== '')) {
            return null;
        }
        return new Ansi();
    }

    /**
     * Locate the actual CLI output descriptor, when available.
     * @return resource|null The selected stream, or null outside a CLI invocation.
     */
    private function terminalStream(): mixed
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            return null;
        }
        if ($this->writeToStderr && defined('STDERR')) {
            return STDERR;
        }
        return defined('STDOUT') ? STDOUT : null;
    }

    /**
     * Remove terminal control bytes from exception messages and source text.
     * @param string $text Untrusted diagnostic text.
     * @return string Text with tabs and newlines intact and other terminal controls removed.
     */
    private function terminalText(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
        }
        return preg_replace('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $text) ?? $text;
    }

    /**
     * Apply terminal style codes when the output supports them.
     * @param string $text Display text.
     * @param string|list<string> $styles Prompts terminal style names.
     * @param Ansi|null $ansi Formatter when terminal styles are permitted.
     * @return string Styled or plain text.
     */
    private function style(string $text, string|array $styles, ?Ansi $ansi): string
    {
        return $ansi?->style($styles, $text) ?? $text;
    }
}

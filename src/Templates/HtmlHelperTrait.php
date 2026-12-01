<?php

/**
 * Trait HtmlHelperTrait
 *
 * Provides reusable HTML rendering helpers for exception display in development mode.
 * Includes methods to format code blocks, navigation items, breadcrumbs,
 * context rows (GET, POST, etc.), and asset loading for styles and scripts.
 *
 * Used internally by HTML-based error handlers to generate trace visuals,
 * highlight source code, and build a styled user interface.
 *
 * @package    MaplePHP\Blunder\Templates
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Templates;

use Closure;
use ErrorException;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Trace\Frame;
use MaplePHP\Blunder\Trace\FrameCollection;
use MaplePHP\Blunder\Trace\SourceExcerpt;
use Psr\Http\Message\StreamInterface;

/**
 * @psalm-import-type TraceRow from FrameCollection
 */
trait HtmlHelperTrait
{
    private string $logo = '<svg class="block" width="52" height="43" viewBox="0 0 160 130" xmlns="http://www.w3.org/2000/svg"><g fill="none" fill-rule="evenodd"><path d="M32.663 100.32c1.876-10.346 5.272-17.294 10.19-20.842 7.376-5.324 14.523-8.323 20.344-11.26 5.822-2.936 16.91-9.044 19.252-12.971 2.342-3.927 6.627-10.46-1.845-19.22-8.472-8.761-12.203-11.984-12.203-18.7 0-6.714 3.434-7.997 5.06-7.997 1.625 0 7.788 2.208 12.038 5.103 4.25 2.895 11.27 7.654 13.33 15.507 2.059 7.853.873 14.062-.732 17.103-1.604 3.041-4.196 7.123-7.817 10.087-2.414 1.976-6.321 4.562-11.722 7.756 6.402-2.495 11.041-5.08 13.916-7.756 4.312-4.012 8.837-10.09 9.579-15.274.742-5.184 1.914-15.07-5.605-23.124-7.52-8.054-17.7-12.38-19.098-12.939a44.56 44.56 0 0 0-2.914-1.046C77.63 2.012 81.317.497 85.499.204c6.272-.44 16.87-.513 27.579 3.488 10.709 4 24.005 10.962 32.883 22.146 8.879 11.183 15.21 27.088 13.857 42.38-1.353 15.293-3.998 24.359-15.462 38.075-11.464 13.716-30.531 21.023-42.303 23.1-11.773 2.075-31.206-1.513-40.953-5.515-9.747-4.002-15.24-9.49-18.247-12.136a80.448 80.448 0 0 1-5.63-5.45c5.773-2.417 11.545-3.625 17.317-3.625 8.657 0 18.395 1 22.81 1.838 4.415.838 12.217 3.163 16.847 3.163 4.631 0 17.757.181 28.304-5.001 10.547-5.183 20.672-13.617 24.117-24.342 2.296-7.15 3.232-13.252 2.805-18.307-.926 11.148-3.96 19.638-9.1 25.469-7.711 8.746-17.122 14.575-25.04 15.877-7.917 1.303-14.611 2.817-27.73 0-13.117-2.817-29.793-6.797-40.062-4.807-6.845 1.327-11.788 2.581-14.828 3.764Z" fill="#48B585"/><g fill="#297252"><path d="M40.756 51.509c3.065 5.201 5.74 8.46 8.027 9.776 3.429 1.973 8.393 2.898 11.567 1.945 2.116-.636 3.761-1.95 4.936-3.942-6.022-.562-10.277-1.3-12.764-2.216-2.488-.916-4.414-1.738-5.779-2.467 4.704 1.32 8.147 2.142 10.331 2.467 2.184.324 4.921.324 8.212 0 .214-1.82-.647-3.486-2.584-5.001-2.906-2.273-5.95-2.01-7.935-2.01-1.984 0-7.825 1.448-9.26 1.448h-4.75ZM2.58 57.666c3.247 7.082 6.355 11.709 9.324 13.88 4.453 3.257 11.313 5.627 16.028 5.267 3.143-.24 5.762-1.42 7.857-3.543-8.44-2.195-14.33-4.16-17.671-5.897-3.34-1.736-5.903-3.218-7.688-4.445 6.404 2.783 11.124 4.646 14.16 5.59 3.034.942 6.925 1.63 11.672 2.063.693-2.153-.176-4.392-2.606-6.718-3.646-3.488-8.03-3.934-10.85-4.433-2.82-.498-11.433-.21-13.472-.57L2.58 57.666ZM7.873 24.18c.068 6.806.848 11.497 2.34 14.072 2.236 3.862 6.56 7.569 10.192 8.431 2.422.575 4.765.222 7.03-1.058-5.56-3.95-9.295-7.074-11.208-9.372-1.913-2.298-3.33-4.188-4.252-5.67 3.847 3.944 6.745 6.691 8.694 8.241 1.948 1.55 4.619 3.097 8.012 4.639 1.23-1.654 1.326-3.766.287-6.339-1.558-3.858-4.676-5.321-6.612-6.442-1.936-1.12-8.448-3.008-9.848-3.818l-4.635-2.683ZM26.102 19.874c8.15-3.043 14.103-4.261 17.86-3.655 5.634.91 12.04 4.394 14.737 8.355 1.798 2.64 2.453 5.612 1.966 8.918-7.264-4.855-12.706-7.902-16.326-9.14-3.62-1.24-6.525-2.072-8.716-2.497 6.471 2.803 11.079 5.018 13.823 6.643 2.743 1.625 5.814 4.118 9.211 7.48-1.407 2.235-3.883 3.32-7.429 3.255-5.318-.097-8.495-3.165-10.72-4.972-2.226-1.808-7.467-8.752-9.077-10.06l-5.329-4.327Z"/></g></g></svg>';

    /**
     * Set a custom logo for HTML Handler
     *
     * @param string $logoHtml Trusted markup for the handler logo.
     * @return self The handler with the updated logo.
     */
    protected function setLogo(string $logoHtml): self
    {
        $this->logo = $logoHtml;
        return $this;
    }

    /**
     * This will return the MaplePHP logotype
     *
     * @return string Trusted logo markup.
     */
    protected function getLogo(): string
    {
        return $this->logo;
    }

    /**
     * Render one code block and its source location.
     *
     * @param array<string, mixed> $data Frame fields including file, class, function, comment, editorUri, and id.
     * @param string $code Escaped source markup or the unavailable-source message.
     * @param int $index Position in display order. The first block is visible initially.
     * @return string HTML for the block.
     */
    protected function getCodeBlock(array $data, string $code, int $index = 0): string
    {
        $id = $this->escapeHtml((string)($data['id'] ?? 'frame-' . $index));
        $class = $this->escapeHtml((string)($data['class'] ?? ''));
        $function = $this->escapeHtml((string)($data['function'] ?? ''));
        $functionName = $function !== '' ? ' (' . $function . ')' : '';
        $path = $this->escapeHtml((string)($data['file'] ?? ''));
        $comment = $this->escapeHtml((string)($data['comment'] ?? ''));
        $commentBlock = $comment !== '' ? '<div class="text-sm">' . $comment . '</div>' : '';
        $editorUri = $data['editorUri'] ?? null;
        $editorLink = is_string($editorUri)
            ? '<div class="text-sm"><a rel="noreferrer" href="' . $this->escapeHtml($editorUri) . '">Open in editor</a></div>'
            : '';
        $active = $index === 0 ? ' show' : '';

        return '<div id="' . $id . '" class="code-block vcard-1 border-bottom' . $active . '">
            <div class="text-sm color-darkgreen mb-5">' . $class . $functionName . '</div>
            <div class="text-sm color-grey">' . $path . '</div>
            ' . $editorLink . '
            ' . $commentBlock . '
            <pre>' . $code . '</pre>
        </div>';
    }

    /**
     * Render a trace link to its matching source block.
     *
     * @param int $index Position in display order. The first link is active initially.
     * @param int $length Total number of displayed frames.
     * @param array<string, mixed> $stack Frame fields including file, line, class, function, and id.
     * @return string HTML for the navigation link.
     */
    protected function getNavBlock(int $index, int $length, array $stack): string
    {
        $id = $this->escapeHtml((string)($stack['id'] ?? 'frame-' . $index));
        $active = $index === 0 ? ' active' : '';
        $class = $this->escapeHtml((string)($stack['class'] ?? ''));
        $function = $this->escapeHtml((string)($stack['function'] ?? ''));
        $functionName = $function !== '' ? ' (' . $function . ')' : '';
        $path = $this->escapeHtml((string)($stack['file'] ?? ''));
        $line = isset($stack['line']) ? ': <strong>' . (int)$stack['line'] . '</strong>' : '';

        return '<a class="block text-sm vcard-3 border-bottom' . $active . '" href="#' . $id . '"
            data-trace-link data-index="' . $index . '"' . ($index === 0 ? ' aria-current="true"' : '') . '>
            <span class="exception mb-5 flex"><strong class="block pr-5">' . ($length - $index) .
            '.</strong> <span class="block excerpt-right">' . $class . $functionName . '</span></span>
            <span class="block file excerpt-right">' . $path . $line . '</span>
        </a>';
    }

    /**
     * Render a section of named request context values.
     *
     * @param string $title Heading for the rows.
     * @param array<array-key, mixed>|null $rows Values keyed by label. Null creates an empty section.
     * @return string HTML for the complete section.
     */
    protected function getRows(string $title, ?array $rows): string
    {
        $out = '<section class="mb-30"><h3 class="headline-3 mb-10">' . $this->escapeHtml($title) . '</h3>';
        if ($rows === null || $rows === []) {
            return $out . '<div class="text-sm color-darkgrey">None</div></section>';
        }

        foreach ($rows as $key => $value) {
            $name = $this->escapeHtml($this->excerpt((string) $key, 256));
            $text = match (true) {
                is_array($value) => json_encode(
                    $value,
                    JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
                is_bool($value) => $value ? 'true' : 'false',
                $value === null || is_scalar($value) => (string) $value,
                default => '[' . get_debug_type($value) . ']',
            };
            $text = $this->escapeHtml($this->excerpt((string) $text, 400));

            $out .= '<aside class="list flex mb-10 text-sm" title="' . $name . '">';
            $out .= '<div class="key color-darkgrey">' . $name . '</div>';
            $out .= '<div class="value color-darkgreen">' . $text . '</div></aside>';
        }

        return $out . '</section>';
    }

    /**
     * Render trace links grouped by application and vendor source.
     *
     * @param FrameCollection|array<int, TraceRow> $trace Frames to show, including entries without source.
     * @param (Closure(string): string)|null $scrub Optional removal of sensitive physical paths and frame labels.
     * @return string HTML for the navigation, with the vendor group collapsed.
     */
    protected function getTraceNavBlock(FrameCollection|array $trace, ?Closure $scrub = null): string
    {
        $frames = is_array($trace) ? FrameCollection::fromTrace($trace) : $trace;
        $application = '';
        $vendor = '';
        $vendorCount = 0;
        $length = $frames->count();
        foreach ($frames as $index => $frame) {
            $link = $this->getNavBlock($index, $length, $this->getFrameData($frame, $scrub));
            if ($frame->getClassification() === 'vendor') {
                $vendor .= $link;
                $vendorCount++;
            } else {
                $application .= $link;
            }
        }

        if ($application !== '') {
            $application = '<section id="application-frames"><h2 class="trace-group-label">Application and other frames</h2>'
                . $application . '</section>';
        }
        if ($vendor !== '') {
            $vendor = '<details id="vendor-frames"><summary class="trace-group-label">Vendor frames (' . $vendorCount
                . ')</summary>' . $vendor . '</details>';
        }

        return $application . $vendor;
    }

    /**
     * Utilizing a "byte" excerpt
     * Going for performance with byte calculation instead of precision with multibyte.
     *
     * @param string $value String to shorten.
     * @param int $length Maximum number of bytes before the trailing ellipsis.
     * @return string Original value or the shortened value with an ellipsis.
     */
    protected function excerpt(string $value, int $length): string
    {
        if (strlen($value) > $length) {
            $value = trim(substr($value, 0, $length)) . "...";
        }

        return $value;
    }

    /**
     * Render a bounded source window from a caller-owned stream.
     *
     * @param StreamInterface $stream Readable source stream positioned at the first line.
     * @param int $errorLine One-based line to highlight.
     * @param int $startSpan Number of candidate lines before the target. Defaults to ten.
     * @param int $endSpan Number of candidate lines after the target. Defaults to twelve.
     * @return string Escaped source rows with their line numbers.
     */
    protected function getContentsBetween(StreamInterface $stream, int $errorLine, int $startSpan = 10, int $endSpan = 12): string
    {
        $lines = SourceExcerpt::read($stream->read(...), $errorLine, $startSpan, $endSpan);

        return $this->renderSource($lines, $errorLine);
    }

    /**
     * Read a CSS or JavaScript asset through the handler's HTTP stream context.
     *
     * @param string $file Absolute path or a path relative to the package source directory.
     * @return string Contents of the CSS or JavaScript asset.
     * @throws ErrorException If the filename lacks a CSS or JavaScript extension.
     * @throws \BadMethodCallException If the handler has no initialized HTTP context.
     * @throws \RuntimeException If the asset stream cannot be opened or read.
     */
    public function getAssetContent(string $file): string
    {
        $ending = explode(".", $file);
        $ending = end($ending);

        if (!($ending === "css" || $ending === "js")) {
            throw new ErrorException("Only JS and CSS files are allowed as assets files");
        }
        $filePath = (str_starts_with($file, "/") ? realpath($file) : (string)realpath(__DIR__ . "/../") . "/" . $file);
        $stream = $this->getStream($filePath);

        return $stream->getContents();
    }

    /**
     * Render the exception type and PHP severity.
     *
     * @param ExceptionItem $meta Exception whose type and severity to show.
     * @param (Closure(string): string)|null $scrub Optional removal of sensitive text from dynamic labels.
     * @return string HTML for the severity breadcrumb.
     */
    public function getSeverityBreadcrumb(ExceptionItem $meta, ?Closure $scrub = null): string
    {
        $type = $meta->getType();
        $breadcrumb = $this->escapeHtml($scrub === null ? $type : $scrub($type));
        $severity = $meta->getSeverityConstant();
        if ($severity !== null) {
            $breadcrumb .= " <span class='color-green'>(" . $this->escapeHtml($severity) . ')</span>';
        }

        return "<div class='text-base mb-10 color-darkgreen'>$breadcrumb</div>";
    }

    /**
     * Render earlier exception types and messages independently of source availability.
     *
     * @param ExceptionItem $exception Error data and earlier causes.
     * @param Closure(string): string $scrub Removes request credentials from the display text.
     * @return string HTML for the chain, or an empty string when there is no previous exception.
     */
    protected function getCauseBlock(ExceptionItem $exception, Closure $scrub): string
    {
        $causes = $exception->getPreviousExceptions();
        if ($causes === []) {
            return '';
        }

        $items = '';
        foreach ($causes as $cause) {
            $type = $this->escapeHtml($scrub($cause::class));
            $message = $this->escapeHtml($scrub($cause->getMessage()));
            $items .= '<li><strong>' . $type . '</strong>: ' . $message . '</li>';
        }

        return '<section class="vcard-1 border-bottom"><h2 class="headline-3">Caused by</h2>'
            . '<ol class="exception-causes">' . $items . '</ol></section>';
    }

    /**
     * Render a plain-text suggestion below the current exception.
     *
     * @param string|null $solution Suggested action, or null when no provider has an answer.
     * @param Closure(string): string $scrub Removes credentials from the display text.
     * @return string Escaped HTML section or an empty string.
     */
    protected function getSolutionBlock(?string $solution, Closure $scrub): string
    {
        return $solution === null ? ''
            : '<section class="vcard-1 border-bottom"><h2 class="headline-3">Possible solution</h2><p>'
                . $this->escapeHtml($scrub($solution)) . '</p></section>';
    }

    /**
     * Render source previews for the same frames shown in navigation.
     *
     * @param FrameCollection|array<int, TraceRow> $trace Frames to inspect in display order.
     * @param (Closure(string): string)|null $scrub Optional removal of credentials from source and frame labels.
     * @param (Closure(Frame): (string|null))|null $editorLink Optional callback to resolve a safe editor URI for a frame.
     * @return list<string> HTML blocks, with an unavailable-source message when a frame cannot be read.
     */
    final protected function getTraceCodeBlock(
        FrameCollection|array $trace,
        ?Closure $scrub = null,
        ?Closure $editorLink = null
    ): array {
        $frames = is_array($trace) ? FrameCollection::fromTrace($trace) : $trace;
        $blocks = [];
        foreach ($frames as $index => $frame) {
            $lines = $frame->getSource();
            $code = $lines === [] ? 'Source unavailable.' : $this->renderSource($lines, $frame->line ?? 0, $scrub);
            $data = $this->getFrameData($frame, $scrub);
            $data['editorUri'] = $editorLink?->__invoke($frame);
            $blocks[] = $this->getCodeBlock($data, $code, $index);
        }
        return $blocks;
    }

    /**
     * Prepare the same display metadata for an excerpt and its navigation link.
     *
     * @param Frame $frame Trace frame providing the original metadata.
     * @param (Closure(string): string)|null $scrub Optional removal of sensitive text from dynamic labels.
     * @return array{id: string, file: string|null, line: int|null, class: string|null, function: string|null, comment: string|null}
     *     Display metadata including the stable ID.
     */
    private function getFrameData(Frame $frame, ?Closure $scrub): array
    {
        $path = $frame->getDisplayPath();
        $class = $frame->class;
        $function = $frame->function;
        $comment = $frame->comment;
        return [
            'id' => $frame->id,
            'file' => $path === null || $scrub === null ? $path : $scrub($path),
            'line' => $frame->line,
            'class' => $class === null || $scrub === null ? $class : $scrub($class),
            'function' => $function === null || $scrub === null ? $function : $scrub($function),
            'comment' => $comment === null || $scrub === null ? $comment : $scrub($comment),
        ];
    }

    /**
     * Render source rows and highlight the target line.
     *
     * @param array<int, string> $lines Source excerpts keyed by original line number.
     * @param int $errorLine One-based line to highlight.
     * @param (Closure(string): string)|null $scrub Optional removal of sensitive text from the source.
     * @return string Escaped HTML source rows.
     */
    private function renderSource(array $lines, int $errorLine, ?Closure $scrub = null): string
    {
        $output = '';
        foreach ($lines as $number => $line) {
            $output .= '<span class="line-holder flex"><span class="line-number">' . $number . '</span>';
            $escaped = $this->escapeHtml($scrub === null ? $line : $scrub($line));
            $output .= $number === $errorLine
                ? "<span class='line line-active'><span class='d-none'>&#10148;</span>" . $escaped . "</span>\n"
                : "<span class='line'>" . $escaped . "</span>\n";
            $output .= '</span>';
        }

        return $output;
    }

    /**
     * Escape dynamic HTML content and attributes.
     *
     * @param string $value Untrusted text.
     * @return string Escaped text with malformed UTF-8 replaced.
     */
    protected function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

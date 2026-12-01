<?php

namespace MaplePHP\Blunder\Support;

use Closure;
use InvalidArgumentException;
use MaplePHP\Blunder\Trace\Frame;

/**
 * Build safe debug links to files in the local project.
 *
 * @internal
 */
final class EditorLink
{
    private const PRESETS = [
        'vscode' => 'vscode://file/{file}:{line}',
        'vscode-insiders' => 'vscode-insiders://file/{file}:{line}',
        'phpstorm' => 'phpstorm://open?file={file}&line={line}',
        'textmate' => 'txmt://open/?url=file://{file}&line={line}',
    ];

    private const BLOCKED_SCHEMES = [
        'about', 'blob', 'chrome', 'chrome-extension', 'cmd', 'data', 'file', 'filesystem', 'ftp', 'ftps',
        'http', 'https', 'intent', 'jar', 'javascript', 'mailto', 'market', 'ms-settings', 'phar', 'php', 'powershell',
        'resource', 'sftp', 'shell', 'sms', 'ssh', 'tel', 'vbscript', 'view-source', 'ws', 'wss',
    ];

    private string|Closure|null $editor = null;

    /** @var array<string, string> */
    private array $mappings = [];

    /**
     * Configure an editor preset, an absolute URI template or a callback.
     *
     * @param string|(Closure(string, int): (string|null))|null $editor Preset or template with {file} and {line}.
     *     A callback receives the mapped absolute path and line, and returns a complete URI or null to skip the link.
     *     Passing null disables link generation.
     * @return void
     * @throws InvalidArgumentException If a string is neither a supported preset nor a safe editor template.
     */
    public function setEditor(string|Closure|null $editor): void
    {
        if (is_string($editor)) {
            $editor = self::PRESETS[strtolower($editor)] ?? $editor;
            if (!$this->isSupportedUri($editor) || !str_contains($editor, '{file}') || !str_contains($editor, '{line}')) {
                throw new InvalidArgumentException('Use an editor preset or an absolute editor URI template with {file} and {line}.');
            }
        }

        $this->editor = $editor;
    }

    /**
     * Configure mappings from project-side prefixes to the corresponding editor-side prefixes.
     *
     * @param array<array-key, mixed> $mappings Absolute source prefixes keyed to absolute destination prefixes.
     * @return void
     * @throws InvalidArgumentException If any prefix is invalid or relative.
     */
    public function setPathMappings(array $mappings): void
    {
        $normalized = [];
        foreach ($mappings as $from => $to) {
            $source = is_string($from) ? $this->normalizePath($from) : null;
            $target = is_string($to) ? $this->normalizePath($to) : null;
            if ($source === null || $target === null) {
                throw new InvalidArgumentException('Editor path mappings require absolute source and destination prefixes.');
            }

            // Match canonical files even when the configured prefix is a directory symlink.
            $canonical = @realpath($source);
            $source = $canonical === false ? $source : ($this->normalizePath($canonical) ?? $source);
            $normalized[$source] = $target;
        }

        uksort($normalized, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $this->mappings = $normalized;
    }

    /**
     * Generate an editor URI for an existing project file with a positive line number.
     *
     * @param Frame $frame Trace frame whose file and line to open.
     * @param string|null $projectRoot Project directory to confine link generation. Defaults to the working directory.
     * @return string|null Absolute editor URI or null for unavailable locations, unsafe URLs or disabled links.
     * @throws \Throwable If the configured editor callback fails.
     */
    public function forFrame(Frame $frame, ?string $projectRoot = null): ?string
    {
        if ($this->editor === null || $frame->file === null || $frame->line === null || $frame->line < 1 ||
            str_contains($frame->file, '://') || str_contains($frame->file, "\0")) {
            return null;
        }
        $root = $projectRoot ?? getcwd();
        if ($root === false || $root === '' || str_contains($root, '://') || str_contains($root, "\0")) {
            return null;
        }

        $file = @realpath($frame->file);
        $root = @realpath($root);
        if ($file === false || $root === false || !@is_file($file) || !@is_dir($root)) {
            return null;
        }

        $path = $this->normalizePath($file);
        $root = $this->normalizePath($root);
        if ($path === null || $root === null || $this->relativePath($path, $root) === null) {
            return null;
        }

        foreach ($this->mappings as $from => $to) {
            $relative = $this->relativePath($path, $from);
            if ($relative !== null) {
                $path = $relative === '' ? $to : rtrim($to, '/') . '/' . $relative;
                break;
            }
        }

        $uri = $this->editor instanceof Closure
            ? ($this->editor)($path, $frame->line)
            : $this->fillTemplate($this->editor, $path, $frame->line);

        return is_string($uri) && $this->isSupportedUri($uri) ? $uri : null;
    }

    /**
     * Resolve lexical dots and use slash-separated absolute path components.
     *
     * @param string $path Local or mapped absolute file-system path.
     * @return string|null Normalized path or null for a relative or invalid path.
     */
    private function normalizePath(string $path): ?string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
            return null;
        }

        $path = str_replace('\\', '/', $path);
        if (preg_match('/\A([A-Za-z]):\//', $path, $drive) === 1) {
            $prefix = strtoupper($drive[1]) . ':/';
        } elseif (str_starts_with($path, '/')) {
            $prefix = str_starts_with($path, '//') ? '//' : '/';
        } else {
            return null;
        }

        $parts = [];
        foreach (explode('/', substr($path, strlen($prefix))) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return $prefix . implode('/', $parts);
    }

    /**
     * Match a directory prefix only at a component boundary.
     *
     * @param string $path Normalized absolute file path.
     * @param string $root Normalized absolute prefix.
     * @return string|null Relative suffix, empty for an exact match, or null when the path is outside the prefix.
     */
    private function relativePath(string $path, string $root): ?string
    {
        $caseInsensitive = PHP_OS_FAMILY === 'Windows' || preg_match('/\A[A-Za-z]:\//', $root) === 1;
        $candidate = $caseInsensitive ? strtolower($path) : $path;
        $prefix = rtrim($caseInsensitive ? strtolower($root) : $root, '/');
        if ($candidate === $prefix) {
            return '';
        }

        $prefix .= '/';
        return str_starts_with($candidate, $prefix) ? substr($path, strlen($prefix)) : null;
    }

    /**
     * Substitute a path into the editor URI using the encoding appropriate to its position.
     *
     * @param string $template Validated editor URI template.
     * @param string $path Mapped file path.
     * @param int $line Positive line number to open.
     * @return string Complete editor URI.
     */
    private function fillTemplate(string $template, string $path, int $line): string
    {
        $split = strcspn($template, '?#');
        $location = substr($template, 0, $split);
        $parameters = substr($template, $split);
        $encoded = implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
        if (preg_match('/\A[A-Z]:\//', $path) === 1) {
            $encoded = substr($encoded, 0, 1) . ':' . substr($encoded, 4);
        } elseif (str_starts_with($path, '//')) {
            $encoded = '/' . $encoded;
        }

        return strtr($location, ['{file}' => $encoded, '{line}' => (string) $line])
            . strtr($parameters, [
                '{file}' => str_starts_with($parameters, '?url=file://')
                    ? '/' . $encoded
                    : rawurlencode($path),
                '{line}' => (string) $line,
            ]);
    }

    /**
     * Accept only absolute, syntactically safe URLs that can point to an editor.
     *
     * @param string $uri Complete URI or template.
     * @return bool Whether the URI uses a permitted custom scheme and authority.
     */
    private function isSupportedUri(string $uri): bool
    {
        if (strlen($uri) > 4096 || preg_match('/[\x00-\x20\x7f<>"\'\x60\\\\]/', $uri) === 1 ||
            preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $uri) === 1 ||
            preg_match('~\A([a-z][a-z0-9+.-]*)://[a-z0-9._-]+(?:[/?#]|$)~i', $uri, $matches) !== 1) {
            return false;
        }

        return !in_array(strtolower($matches[1]), self::BLOCKED_SCHEMES, true);
    }
}

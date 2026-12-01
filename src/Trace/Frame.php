<?php

namespace MaplePHP\Blunder\Trace;

/**
 * Immutable location and argument metadata for one frame in an exception chain.
 */
final readonly class Frame
{
    /**
     * Create a frame from trace metadata without reading source.
     *
     * @param string $id Stable identifier within the trace.
     * @param int $exceptionIndex Zero for the top-level exception, increasing for earlier causes.
     * @param int $position Frame position within its exception. Zero is the origin.
     * @param string|null $file Source path from PHP, if present.
     * @param int|null $line One-based source line, if present.
     * @param string|null $class Exception class for origins or called class for other frames.
     * @param string|null $function Name of the called function or method.
     * @param string|null $type PHP call type, typically "->" or "::" for methods.
     * @param array<array-key, string> $argumentTypes PHP type names keyed like the original arguments.
     * @param string|null $projectRoot Project directory to shorten paths and confine source reads, if supplied.
     * @param string|null $comment Optional annotation supplied by the caller.
     * @return void
     */
    public function __construct(
        public string $id,
        public int $exceptionIndex,
        public int $position,
        public ?string $file,
        public ?int $line,
        public ?string $class,
        public ?string $function,
        public ?string $type,
        public array $argumentTypes = [],
        private ?string $projectRoot = null,
        public ?string $comment = null
    ) {
    }

    /**
     * Return a copy with a different annotation and the same frame identity.
     *
     * @param string|null $comment Annotation to attach. Null clears it.
     * @return self A new frame with the supplied comment.
     */
    public function withComment(?string $comment): self
    {
        return new self(
            $this->id,
            $this->exceptionIndex,
            $this->position,
            $this->file,
            $this->line,
            $this->class,
            $this->function,
            $this->type,
            $this->argumentTypes,
            $this->projectRoot,
            $comment
        );
    }

    /**
     * Shorten an in-project path for display.
     *
     * @return string|null Path relative to the project root, or the full path for an external file.
     */
    public function getDisplayPath(): ?string
    {
        if ($this->file === null) {
            return null;
        }

        return $this->relativeToProject($this->file) ?? $this->file;
    }

    /**
     * Identify whether the frame belongs to the project or a vendor directory.
     *
     * @return string One of application, vendor or external.
     */
    public function getClassification(): string
    {
        if ($this->file === null) {
            return 'external';
        }

        $relative = $this->relativeToProject($this->file);
        $path = str_replace('\\', '/', $relative ?? $this->file);
        if (str_starts_with($path, 'vendor/') || ($relative === null && str_contains($path, '/vendor/'))) {
            return 'vendor';
        }

        return $relative === null ? 'external' : 'application';
    }

    /**
     * Read a bounded excerpt from a local regular file only when requested.
     *
     * @param int $before Preceding lines to include. Defaults to ten, up to 100.
     * @param int $after Following lines to include. Defaults to twelve, up to 100.
     * @return array<int, string> Lines keyed by source line number, or an empty array when source is unavailable.
     */
    public function getSource(int $before = 10, int $after = 12): array
    {
        if ($this->file === null || $this->line === null || $this->line < 1 ||
            str_contains($this->file, '://') || str_contains($this->file, "\0")) {
            return [];
        }

        $path = @realpath($this->file);
        if ($path === false || !@is_file($path) || !@is_readable($path)) {
            return [];
        }

        if ($this->projectRoot !== null) {
            if ($this->projectRoot === '' || str_contains($this->projectRoot, '://') ||
                str_contains($this->projectRoot, "\0")) {
                return [];
            }
            $root = @realpath($this->projectRoot);
            if ($root === false || !@is_dir($root) || self::relativePath($path, $root) === null) {
                return [];
            }
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return [];
        }

        try {
            return SourceExcerpt::read(static function (int $bytes) use ($stream): string {
                $chunk = @fread($stream, $bytes);
                return $chunk === false ? '' : $chunk;
            }, $this->line, $before, $after);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Find a presentation path relative to the configured project or current working directory.
     *
     * @param string $path PHP's original frame path.
     * @return string|null Relative display path when the file is in that directory.
     */
    private function relativeToProject(string $path): ?string
    {
        $root = $this->projectRoot ?? getcwd();
        return $root === false || $root === '' ? null : self::relativePath($path, $root);
    }

    /**
     * Strip a directory prefix at a path component boundary.
     *
     * @param string $path File path.
     * @param string $root Directory to remove from the start of the path.
     * @return string|null Shortened path using slash separators, or null when the directory is not a prefix.
     */
    private static function relativePath(string $path, string $root): ?string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $matches = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($path, $prefix, strlen($prefix)) === 0
            : str_starts_with($path, $prefix);

        return $matches ? substr($path, strlen($prefix)) : null;
    }
}

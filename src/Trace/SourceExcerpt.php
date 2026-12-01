<?php

namespace MaplePHP\Blunder\Trace;

use Closure;

/**
 * Read a source window without loading the complete file into memory.
 *
 * @internal
 */
final class SourceExcerpt
{
    private const CHUNK_BYTES = 8192;
    private const MAX_SCAN_BYTES = 8 * 1024 * 1024;
    private const MAX_LINE_BYTES = 4096;
    private const MAX_SPAN = 100;

    /**
     * Read numbered source lines around a target.
     *
     * @param Closure(int): string $read Reads up to the requested byte count. An empty string ends the scan.
     * @param int $line One-based target line.
     * @param int $before Number of preceding lines to include, up to 100.
     * @param int $after Number of following lines to include, up to 100.
     * @return array<int, string> Available lines keyed by original line number, without their final newline.
     *     Lines are limited to 4 KiB and scanning ends after 8 MiB.
     * @throws \Throwable If the supplied reader fails.
     */
    public static function read(Closure $read, int $line, int $before, int $after): array
    {
        if ($line < 1) {
            return [];
        }

        $firstLine = max(1, $line - max(0, min(self::MAX_SPAN, $before)));
        $after = max(0, min(self::MAX_SPAN, $after));
        $lastLine = min(PHP_INT_MAX - $after, $line) + $after;
        $lineNumber = 1;
        $remaining = self::MAX_SCAN_BYTES;
        $partial = '';
        $lines = [];

        while ($remaining > 0) {
            $chunk = $read(min(self::CHUNK_BYTES, $remaining));
            if ($chunk === '') {
                if ($lineNumber >= $firstLine && $partial !== '') {
                    $lines[$lineNumber] = $partial;
                }
                break;
            }
            $remaining -= strlen($chunk);
            $offset = 0;
            while (($newline = strpos($chunk, "\n", $offset)) !== false) {
                if ($lineNumber >= $firstLine) {
                    $space = self::MAX_LINE_BYTES - strlen($partial);
                    $lines[$lineNumber] = $partial . substr($chunk, $offset, min($space, $newline - $offset));
                    $partial = '';
                }
                if ($lineNumber === $lastLine) {
                    return $lines;
                }
                $lineNumber++;
                $offset = $newline + 1;
            }

            // Retain only the part of a line that can be included in the eventual excerpt.
            if ($lineNumber >= $firstLine && strlen($partial) < self::MAX_LINE_BYTES) {
                $partial .= substr($chunk, $offset, self::MAX_LINE_BYTES - strlen($partial));
            }
        }

        return $lines;
    }
}

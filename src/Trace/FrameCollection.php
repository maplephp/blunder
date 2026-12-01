<?php

namespace MaplePHP\Blunder\Trace;

use ArrayIterator;
use Closure;
use Countable;
use Generator;
use IteratorAggregate;
use MaplePHP\Blunder\Handlers\AbstractHandler;
use Throwable;
use Traversable;

/**
 * Inspect sanitized trace frames from an exception and its previous causes.
 *
 * @implements IteratorAggregate<int, Frame>
 * @psalm-type TraceRow = array{
 *     file?: string, line?: int, class?: string, function?: string|null,
 *     type?: string|null, args: array<array-key, string>, object?: object
 * }
 */
final class FrameCollection implements IteratorAggregate, Countable
{
    public const MAX_EXCEPTION_DEPTH = 32;
    public const MAX_FRAMES = 128;

    /**
     * Create a collection in display order.
     *
     * @param list<Frame> $frames Frames in traversal order.
     * @return void
     */
    public function __construct(private readonly array $frames = [])
    {
    }

    /**
     * Collect frames from the exception and each previous cause, newest first.
     *
     * @param Throwable $exception Most recent exception.
     * @param int $maxTraceLevel Original trace position limit per exception. Zero uses only the collection limits.
     * @param string|null $projectRoot Optional project directory for display paths and source reads.
     * @return self Up to 128 frames from up to 32 exceptions, with each exception beginning at its origin.
     */
    public static function fromThrowable(Throwable $exception, int $maxTraceLevel = 0, ?string $projectRoot = null): self
    {
        $frames = [];
        foreach (self::exceptionChain($exception) as $exceptionIndex => $cause) {
            foreach (self::traceRows($cause, $maxTraceLevel) as $position => $data) {
                $frames[] = self::createFrame($data, $exceptionIndex, $position, $projectRoot);
                if (count($frames) === self::MAX_FRAMES) {
                    return new self($frames);
                }
            }
        }

        return new self($frames);
    }

    /**
     * Convert sanitized trace rows to frames for callers that already have a legacy trace.
     *
     * @internal
     * @param array<int, TraceRow> $trace Trace rows keyed by original position with type-only arguments.
     * @param string|null $projectRoot Optional project directory for display paths and source reads.
     * @return self Frames retaining their original positions.
     */
    public static function fromTrace(array $trace, ?string $projectRoot = null): self
    {
        $frames = [];
        foreach ($trace as $position => $data) {
            $frames[] = self::createFrame($data, 0, $position, $projectRoot);
        }
        return new self($frames);
    }

    /**
     * Iterate the Throwable chain from the newest exception to its first cause.
     *
     * @internal
     * @param Throwable $exception First exception to yield.
     * @return Generator<int, Throwable> Up to 32 original exceptions in chain order with zero-based positions.
     */
    public static function exceptionChain(Throwable $exception): Generator
    {
        $seen = [];
        for ($cause = $exception; $cause !== null && count($seen) < self::MAX_EXCEPTION_DEPTH; $cause = $cause->getPrevious()) {
            $id = spl_object_id($cause);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            yield $cause;
        }
    }

    /**
     * Build the compatible, sanitized trace for a single exception.
     *
     * @internal
     * @param Throwable $exception Exception whose origin and call stack to return.
     * @param int $maxTraceLevel Original trace position limit. Zero leaves the trace unlimited.
     * @return array<int, TraceRow> Frames keyed by their original positions, with argument values replaced by type names.
     */
    public static function legacyTrace(Throwable $exception, int $maxTraceLevel = 0): array
    {
        return iterator_to_array(self::traceRows($exception, $maxTraceLevel));
    }

    /**
     * Yield the exception origin and its sanitized trace rows in original position order.
     *
     * @param Throwable $exception Exception whose stack is being inspected.
     * @param int $maxTraceLevel Original trace position limit. Zero leaves the trace unlimited.
     * @return Generator<int, TraceRow> Original indices and trace metadata without argument values.
     */
    private static function traceRows(Throwable $exception, int $maxTraceLevel): Generator
    {
        yield 0 => [
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'class' => $exception::class,
            'function' => null,
            'type' => null,
            'args' => [],
        ];

        if ($maxTraceLevel === 1) {
            return;
        }

        foreach ($exception->getTrace() as $index => $data) {
            if (($data['class'] ?? null) === AbstractHandler::class) {
                continue;
            }

            $position = $index + 1;
            $data['args'] = array_map('gettype', $data['args'] ?? []);
            yield $position => $data;
            if ($maxTraceLevel > 0 && $position >= $maxTraceLevel - 1) {
                break;
            }
        }
    }

    /**
     * Keep frames accepted by a predicate.
     *
     * @param Closure(Frame): bool $predicate Receives a frame. True keeps it and false removes it.
     * @return self New collection in the original order with the same frame IDs.
     * @throws Throwable If the predicate fails.
     */
    public function filter(Closure $predicate): self
    {
        return new self(array_values(array_filter($this->frames, $predicate)));
    }

    /**
     * Transform frames in display order.
     *
     * @param Closure(Frame): Frame $transform Receives a frame and returns its replacement.
     * @return self New collection with the transformed frames in order.
     * @throws Throwable If the transform fails.
     */
    public function map(Closure $transform): self
    {
        return new self(array_map($transform, $this->frames));
    }

    /**
     * Return all frames in display order.
     *
     * @return list<Frame> Ordered frames.
     */
    public function all(): array
    {
        return $this->frames;
    }

    /**
     * Iterate frames in display order.
     *
     * @return Traversable<int, Frame> Ordered frames keyed by collection position.
     */
    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->frames);
    }

    /**
     * Count the frames in this collection.
     *
     * @return int Number of frames.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->frames);
    }

    /**
     * Make a frame from a sanitized PHP trace row.
     *
     * @param TraceRow $data Available source and call metadata.
     * @param int $exceptionIndex Position of the exception in the chain.
     * @param int $position Original trace position including any gaps.
     * @param string|null $projectRoot Optional project directory for display and source reads.
     * @return Frame A frame with a stable ID derived from its original positions.
     */
    private static function createFrame(array $data, int $exceptionIndex, int $position, ?string $projectRoot): Frame
    {
        return new Frame(
            'frame-' . $exceptionIndex . '-' . $position,
            $exceptionIndex,
            $position,
            $data['file'] ?? null,
            $data['line'] ?? null,
            $data['class'] ?? null,
            $data['function'] ?? null,
            $data['type'] ?? null,
            $data['args'],
            $projectRoot
        );
    }
}

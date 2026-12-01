<?php

namespace MaplePHP\Blunder;

use Psr\Http\Message\ResponseInterface;

/**
 * The result of handling an error without sending it to the process output.
 * @api
 */
final readonly class CapturedError
{
    public ?int $status;

    /**
     * Store the report, prepared response, and exit intent for the handled item.
     * @param ExceptionItem $item Reported exception and diagnostic metadata.
     * @param string $body Formatted content or an empty string when no body was prepared.
     * @param ResponseInterface|null $response The error response, if the handler prepared one.
     * @param int|null $exitCode Process status the dispatch would request, or null when it would continue.
     * @return void
     */
    public function __construct(
        public ExceptionItem $item,
        public string $body,
        public ?ResponseInterface $response,
        public ?int $exitCode
    ) {
        $this->status = $response?->getStatusCode();
    }

    /**
     * Snapshot the prepared body after listeners have had a chance to write to it.
     * @return self Result with the current response bytes and a rewound stream.
     * @throws \RuntimeException If the prepared body cannot be rewound or read.
     * @internal
     */
    public function refreshBody(): self
    {
        if ($this->response === null) {
            return $this;
        }
        $stream = $this->response->getBody();
        $stream->rewind();
        $body = $stream->getContents();
        $stream->rewind();
        return new self($this->item, $body, $this->response, $this->exitCode);
    }
}

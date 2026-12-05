<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Rapira\Http\Exchange;

/**
 * Writes a PSR-7 response into a Rapira {@see Exchange}. One emitter serves one exchange.
 *
 * A body that fits the buffer goes out in one write together with the head; a larger one, or one of
 * unknown size, is streamed chunk by chunk.
 *
 * @internal
 */
final readonly class ExchangeEmitter
{
    public const DEFAULT_BUFFER_SIZE = 8_388_608;

    /**
     * @param positive-int $bufferSize Bytes per body write. A body no longer than this goes out in a single write.
     */
    public function __construct(
        private Exchange $exchange,
        private int $bufferSize = self::DEFAULT_BUFFER_SIZE,
    ) {}

    public function emit(ResponseInterface $response): void
    {
        /** @var int<100, 599> $status */
        $status = $response->getStatusCode();
        $headers = $this->collectHeaders($response);
        $body = $response->getBody();

        if (!$body->isReadable()) {
            $this->exchange->writeHead($status, $headers);
            $this->exchange->writeBody('');
            return;
        }

        $body->isSeekable() and $body->rewind();

        $size = $body->getSize();
        if ($size !== null && $size <= $this->bufferSize) {
            // Read before the head is committed: a body that fails to render leaves the exchange
            // untouched, and an error response can still take its place.
            $contents = $body->getContents();
            $this->exchange->writeHead($status, $headers);
            $this->exchange->writeBody($contents);
            return;
        }

        // Without a declared length a multi-write response falls back to chunked encoding on HTTP/1.1.
        $size === null or $headers['content-length'] = [(string) $size];

        /** @var positive-int|null $size Larger than the buffer when known. */
        $this->stream($status, $headers, $body, $size);
    }

    /**
     * Every chunk goes out as soon as it is read, so a slowly produced body reaches the client as it is
     * produced. A known length ends the response on the last chunk; an unknown one ends it with an empty write,
     * since a PHP stream reports EOF only after a read past the end.
     *
     * @param int<100, 599> $status
     * @param array<non-empty-string, list<string>> $headers
     * @param positive-int|null $size The declared length; nothing past it is written.
     */
    private function stream(int $status, array $headers, StreamInterface $body, ?int $size): void
    {
        // The first chunk is read before the head is committed, so a failure at the start can still be answered.
        $chunk = $body->eof() ? '' : $this->read($body, $size);
        $this->exchange->writeHead($status, $headers);
        $size === null or $size -= \strlen($chunk);

        while (($size === null || $size > 0) && !$body->eof()) {
            $chunk === '' or $this->exchange->writeBody($chunk, eos: false);
            $chunk = $this->read($body, $size);
            $size === null or $size -= \strlen($chunk);
        }

        $this->exchange->writeBody($chunk);
    }

    /**
     * @param positive-int|null $remaining Bytes left to the declared length.
     */
    private function read(StreamInterface $body, ?int $remaining): string
    {
        return $body->read($remaining === null ? $this->bufferSize : \min($this->bufferSize, $remaining));
    }

    /**
     * @return array<non-empty-string, list<string>>
     */
    private function collectHeaders(ResponseInterface $response): array
    {
        $headers = [];
        /**
         * @var non-empty-string $name
         * @var list<string> $values
         */
        foreach ($response->getHeaders() as $name => $values) {
            // The host enforces a declared `content-length` against the bytes written, so a stale one would
            // fail the whole response. The emitter declares its own when it knows the length.
            if (\strtolower($name) === 'content-length') {
                continue;
            }

            $headers[$name] = $values;
        }

        return $headers;
    }
}

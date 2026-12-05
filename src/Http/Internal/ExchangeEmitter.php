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
 * The host enforces a declared `content-length` against the bytes written, so the emitter declares a length
 * only when it knows the bytes match: the size of the body it writes, or the application's own declaration
 * when nothing else is known.
 *
 * @internal
 */
final class ExchangeEmitter
{
    public const DEFAULT_BUFFER_SIZE = 8_388_608;

    private bool $committed = false;

    /**
     * @param positive-int $bufferSize Bytes per body write. A body no longer than this goes out in a single write.
     */
    public function __construct(
        private readonly Exchange $exchange,
        private readonly int $bufferSize = self::DEFAULT_BUFFER_SIZE,
    ) {
        /** @psalm-suppress DocblockTypeContradiction The type only promises it. */
        $bufferSize > 0 or throw new \InvalidArgumentException('The buffer size must be greater than zero.');
    }

    public function emit(ResponseInterface $response): void
    {
        /** @var int<100, 599> $status */
        $status = $response->getStatusCode();
        // An interim head would go out at once, and the next write would commit a bare `200` in place of the response.
        ($status >= 200 || $status === 101) or throw new \UnexpectedValueException(
            \sprintf('An interim status %d cannot answer a request.', $status),
        );

        [$headers, $declared] = $this->collectHeaders($response);
        $body = $response->getBody();
        $readable = $body->isReadable();
        $size = $readable ? $this->remainingSize($body) : 0;

        if ($this->isBodiless($status)) {
            // The host drops the body. A HEAD response keeps the declared length, which must be the one a GET
            // would get; the host strips it from a 204 or 304 itself.
            $length = $size === null || $size === 0 ? $declared : $size;
            $length === null or $headers['content-length'] = [(string) $length];
            $this->writeHead($status, $headers);
            $this->exchange->writeBody('');
            return;
        }

        if (!$readable) {
            $this->writeHead($status, $headers);
            $this->exchange->writeBody('');
            return;
        }

        if ($size !== null && $size <= $this->bufferSize) {
            // Read before the head is committed: a body that fails to render leaves the exchange
            // untouched, and an error response can still take its place. The host computes the length itself.
            $contents = $body->getContents();
            $this->writeHead($status, $headers);
            $this->exchange->writeBody($contents);
            return;
        }

        // Without a declared length a multi-write response falls back to chunked encoding on HTTP/1.1.
        $length = $size ?? $declared;
        $length === null or $headers['content-length'] = [(string) $length];

        $this->stream($status, $headers, $body, $length);
    }

    /**
     * Whether a head has been committed, so that nothing can take the place of this response any more.
     */
    public function isCommitted(): bool
    {
        return $this->committed;
    }

    /**
     * Every chunk goes out as soon as it is read, so a slowly produced body reaches the client as it is
     * produced.
     *
     * @param int<100, 599> $status
     * @param array<non-empty-string, list<string>> $headers
     * @param int<0, max>|null $length The declared length; nothing past it is written.
     */
    private function stream(int $status, array $headers, StreamInterface $body, ?int $length): void
    {
        // The first chunk is read before the head is committed, so a failure at the start can still be answered.
        $chunk = $length === 0 || $body->eof() ? '' : $this->read($body, $length);
        $this->writeHead($status, $headers);
        $length === null or $length -= \strlen($chunk);

        while (($length === null || $length > 0) && !$body->eof()) {
            $chunk === '' or $this->exchange->writeBody($chunk, eos: false);
            $chunk = $this->read($body, $length);
            $length === null or $length -= \strlen($chunk);
        }

        $this->exchange->writeBody($chunk);
    }

    /**
     * @param positive-int|null $remaining Bytes left to the declared length.
     */
    private function read(StreamInterface $body, ?int $remaining): string
    {
        if ($remaining === null) {
            return $body->read($this->bufferSize);
        }

        // PSR-7 reads return "up to" the length, but a stream may hand out more.
        return \substr($body->read(\min($this->bufferSize, $remaining)), 0, $remaining);
    }

    /**
     * The bytes left to read; null when the stream does not know.
     *
     * @return int<0, max>|null
     */
    private function remainingSize(StreamInterface $body): ?int
    {
        $seekable = $body->isSeekable();
        $seekable and $body->rewind();

        $size = $body->getSize();
        if ($size === null) {
            return null;
        }

        try {
            // A non-seekable body may have been partly read already, by a middleware for one.
            return \max(0, $seekable ? $size : $size - $body->tell());
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * @param int<100, 599> $status
     * @param array<non-empty-string, list<string>> $headers
     */
    private function writeHead(int $status, array $headers): void
    {
        $this->exchange->writeHead($status, $headers);
        $this->committed = true;
    }

    /**
     * A response the host sends without a body: a `204`, a `304`, or one to a `HEAD` request.
     */
    private function isBodiless(int $status): bool
    {
        // The method is case-sensitive, and so is the host: `head` is an extension method with a body.
        return $status === 204 || $status === 304 || $this->exchange->getRequest()->method === 'HEAD';
    }

    /**
     * @return array{array<non-empty-string, list<string>>, int<0, max>|null} The headers without
     *         `content-length`, and the length the application declared, when it is a valid one.
     */
    private function collectHeaders(ResponseInterface $response): array
    {
        $headers = [];
        $declared = null;
        /**
         * @var non-empty-string $name
         * @var list<string> $values
         */
        foreach ($response->getHeaders() as $name => $values) {
            if (\strtolower($name) !== 'content-length') {
                $headers[$name] = $values;
                continue;
            }

            if (\count($values) === 1 && \preg_match('/^\d{1,18}$/D', $values[0]) === 1) {
                $declared = (int) $values[0];
            }
        }

        /** @var int<0, max>|null $declared */
        return [$headers, $declared];
    }
}

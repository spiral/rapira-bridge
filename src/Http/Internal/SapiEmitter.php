<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Writes a PSR-7 response through the SAPI: `header()`, then the output buffers closed, then the body.
 *
 * A body of known size that fits the buffer is read whole before the head is set, so a body that fails to render
 * leaves nothing behind and an error response can take its place. A larger one, or one of unknown size, is
 * streamed chunk by chunk, each sent at once: past the first chunk nothing can replace it.
 *
 * @internal
 */
final readonly class SapiEmitter
{
    public const DEFAULT_BUFFER_SIZE = 2_097_152;

    /**
     * @param positive-int $bufferSize Bytes per body read. A body no longer than this is read whole before the head.
     */
    public function __construct(
        private int $bufferSize = self::DEFAULT_BUFFER_SIZE,
        private Sapi $sapi = new NativeSapi(),
    ) {
        /** @psalm-suppress DocblockTypeContradiction The type only promises it. */
        $bufferSize > 0 or throw new \InvalidArgumentException('The buffer size must be greater than zero.');
    }

    /**
     * Whether the head went out, so that nothing can take the place of the response any more.
     */
    public function isCommitted(): bool
    {
        return $this->sapi->headersSent();
    }

    /**
     * Sets a bare `500` for a request a failure left without a response, while the head is not out yet.
     */
    public function fail(): void
    {
        $this->isCommitted() or $this->sapi->status(500);
    }

    /**
     * Sends the response to the client and closes the connection, while the process goes on.
     */
    public function finish(): void
    {
        $this->sapi->finishRequest();
    }

    /**
     * Readies the SAPI for the next request of a worker: an untyped response must not leave it without the
     * default content type.
     */
    public function reset(): void
    {
        $this->sapi->restoreDefaultType();
    }

    /**
     * @param string $method The method of the request the response answers.
     */
    public function emit(ResponseInterface $response, string $method): void
    {
        $status = $response->getStatusCode();
        // The SAPI would send an interim status as the final one.
        $status >= 200 or throw new \UnexpectedValueException(
            \sprintf('An interim status %d cannot answer a request.', $status),
        );

        $this->isCommitted() and throw new \RuntimeException(
            'Unable to emit the response: output printed ahead of it has already sent the head.',
        );

        try {
            $this->write($response, $status, $method);
        } catch (\Throwable $e) {
            // The headers of the failed response must not stick to the one that replaces it.
            // Once the head is out, `header_remove()` only warns.
            $this->isCommitted() or $this->sapi->clearHeaders();
            throw $e;
        }
    }

    private function write(ResponseInterface $response, int $status, string $method): void
    {
        [$headers, $declared] = ResponseMeta::splitContentLength($response);
        $typed = $response->hasHeader('Content-Type');
        $body = $response->getBody();
        $readable = $body->isReadable();

        // Neither carries a body, nor the length of one.
        if ($status === 204 || $status === 304 || (!$readable && $method !== 'HEAD')) {
            $this->writeHead($status, $headers, $typed);
            return;
        }

        $size = $readable ? ResponseMeta::remainingSize($body) : null;

        // The method is case-sensitive: `head` is an extension method with a body.
        if ($method === 'HEAD') {
            // The body is dropped, the length declared is the one a GET would get.
            $length = $size === null || $size === 0 ? $declared : $size;
            $length === null or $headers['Content-Length'] = [(string) $length];
            $this->writeHead($status, $headers, $typed);
            return;
        }

        if ($size !== null && $size <= $this->bufferSize) {
            // Read before the head is set: a body that fails to render can still be replaced.
            $contents = $body->getContents();
            $headers['Content-Length'] = [(string) \strlen($contents)];
            $this->writeHead($status, $headers, $typed);
            $contents === '' or $this->sapi->write($contents);
            return;
        }

        // Without a declared length a multi-write response falls back to chunked encoding on HTTP/1.1.
        $length = $size ?? $declared;
        $length === null or $headers['Content-Length'] = [(string) $length];

        // The first chunk is read before the head is set, so a failure at the start can still be answered.
        $chunk = $length === 0 || $body->eof() ? '' : $this->read($body, $length);
        $this->writeHead($status, $headers, $typed);
        $length === null or $length -= \strlen($chunk);
        $chunk === '' or $this->sapi->write($chunk);

        while (($length === null || $length > 0) && !$body->eof()) {
            $chunk = $this->read($body, $length);
            $length === null or $length -= \strlen($chunk);
            $chunk === '' or $this->sapi->write($chunk);
        }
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
     * @param array<non-empty-string, list<string>> $headers
     * @param bool $typed Whether the headers carry `Content-Type`.
     */
    private function writeHead(int $status, array $headers, bool $typed): void
    {
        foreach ($headers as $name => $values) {
            // The first value replaces a header PHP set by itself, the rest add up; cookies only ever add up.
            $replace = \strtolower($name) !== 'set-cookie';
            foreach ($values as $value) {
                $this->sapi->header("{$name}: {$value}", $replace);
                $replace = false;
            }
        }
        $typed or $this->sapi->dropDefaultType();

        // After the headers: PHP turns a `Location` header into a redirect unless the status is 201 or 3xx.
        $this->sapi->status($status);

        // Only once the head is set: closing a buffer sends on what it holds, a notice caught by `output_buffering`
        // for one, and sent before the head that output would commit a bare `200` in its place. Closed, the buffers
        // no longer hold back the chunks of a streamed body.
        $this->sapi->closeBuffers();
    }
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Writes a PSR-7 response through the SAPI — `header()` and `echo` — the way Rapira classic and worker
 * modes take it.
 *
 * The host holds the whole response until the request handler returns and computes the length itself. So
 * the body is rendered into an output buffer before the status and headers are set: a body that fails at any
 * point leaves nothing behind, and an error response can take its place.
 *
 * @internal
 */
final readonly class SapiEmitter
{
    public const DEFAULT_BUFFER_SIZE = 2_097_152;

    /** @var \Closure(int): mixed */
    private \Closure $status;

    /** @var \Closure(string, bool): mixed */
    private \Closure $header;

    /** @var \Closure(): mixed */
    private \Closure $clearHeaders;

    /** @var \Closure(): bool */
    private \Closure $headersSent;

    /**
     * The closures stand in for the SAPI functions, which the CLI SAPI ignores: a test sees the head only
     * through closures of its own.
     *
     * @param positive-int $bufferSize Bytes per body read.
     * @param null|\Closure(int): mixed $status Sets the status; {@see \http_response_code()} by default.
     * @param null|\Closure(string, bool): mixed $header Sets a header; {@see \header()} by default.
     * @param null|\Closure(): mixed $clearHeaders Removes the headers set so far; {@see \header_remove()} by default.
     * @param null|\Closure(): bool $headersSent Whether the head went out; {@see \headers_sent()} by default.
     */
    public function __construct(
        private int $bufferSize = self::DEFAULT_BUFFER_SIZE,
        ?\Closure $status = null,
        ?\Closure $header = null,
        ?\Closure $clearHeaders = null,
        ?\Closure $headersSent = null,
    ) {
        /** @psalm-suppress DocblockTypeContradiction The type only promises it. */
        $bufferSize > 0 or throw new \InvalidArgumentException('The buffer size must be greater than zero.');
        $this->status = $status ?? \http_response_code(...);
        $this->header = $header ?? \header(...);
        $this->clearHeaders = $clearHeaders ?? \header_remove(...);
        $this->headersSent = $headersSent ?? \headers_sent(...);
    }

    /**
     * Sets a bare `500` for a request a failure left without a response, while the head is not out yet.
     */
    public function fail(): void
    {
        ($this->headersSent)() or ($this->status)(500);
    }

    /**
     * @param string $method The method of the request the response answers.
     */
    public function emit(ResponseInterface $response, string $method): void
    {
        $status = $response->getStatusCode();
        // The host would send an interim status as the final one.
        $status >= 200 or throw new \UnexpectedValueException(
            \sprintf('An interim status %d cannot answer a request.', $status),
        );

        [$headers, $declared] = ResponseMeta::splitContentLength($response);
        $body = $response->getBody();

        // Neither carries a body, nor the length of one.
        $bodiless = $status === 204 || $status === 304;

        $level = \ob_get_level();
        \ob_start();
        try {
            // The method is case-sensitive, and so is the host: `head` is an extension method with a body.
            if ($method === 'HEAD' && !$bodiless) {
                // The host drops the body and keeps a declared length, which must be the one a GET would get.
                $size = $body->isReadable() ? ResponseMeta::remainingSize($body) : null;
                $length = $size === null || $size === 0 ? $declared : $size;
                $length === null or $headers['Content-Length'] = [(string) $length];
            } elseif ($method !== 'HEAD' && !$bodiless && $body->isReadable()) {
                $this->writeBody($body);
            }

            foreach ($headers as $name => $values) {
                // The first value replaces a header PHP set by itself, the rest add up; cookies only ever add up.
                $replace = \strtolower($name) !== 'set-cookie';
                foreach ($values as $value) {
                    ($this->header)("{$name}: {$value}", $replace);
                    $replace = false;
                }
            }
            // Otherwise PHP sends its default `text/html`; neither `header_remove()` nor an empty header drops it.
            $response->hasHeader('Content-Type') or \ini_set('default_mimetype', '');

            // After the headers: PHP turns a `Location` header into a redirect unless the status is 201 or 3xx.
            ($this->status)($status);
        } catch (\Throwable $e) {
            // Output that went out before the response makes `header()` fail too.
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
            // The headers of the failed response must not stick to the one that replaces it.
            // Once the head is out, `header_remove()` only warns.
            ($this->headersSent)() or ($this->clearHeaders)();
            throw $e;
        }

        // A body may leave buffers open or close the emitter's own: their output is part of it, but flushing them
        // would run their handlers.
        $output = '';
        while (\ob_get_level() > $level) {
            $output = (string) \ob_get_contents() . $output;
            \ob_end_clean();
        }
        /** @psalm-suppress ForbiddenCode The SAPI takes the body as output. */
        echo $output;
    }

    private function writeBody(StreamInterface $body): void
    {
        $body->isSeekable() and $body->rewind();
        while (!$body->eof()) {
            /** @psalm-suppress ForbiddenCode The SAPI takes the body as output. */
            echo $body->read($this->bufferSize);
        }
    }
}

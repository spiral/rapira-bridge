<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * What the emitters read off a PSR-7 response before writing it.
 *
 * @internal
 */
final class ResponseMeta
{
    /**
     * The bytes left to read; null when the stream does not know.
     *
     * @return int<0, max>|null
     */
    public static function remainingSize(StreamInterface $body): ?int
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
     * @return array{array<non-empty-string, list<string>>, int<0, max>|null} The headers without
     *         `content-length`, and the length the application declared, when it is a valid one.
     */
    public static function splitContentLength(ResponseInterface $response): array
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

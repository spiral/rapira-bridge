<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Support;

use Psr\Http\Message\StreamInterface;

/**
 * A non-seekable stream that hands out the given chunks one per read, split when longer than the requested
 * length unless {@see $ignoreLength} is set, then fails the next read when {@see $failure} is set.
 */
final class ScriptedStream implements StreamInterface
{
    /** @var list<string> */
    private array $chunks;

    private int $position = 0;

    /**
     * @param list<string> $chunks
     * @param int|null $size What {@see getSize()} reports; null for a stream of unknown length.
     * @param bool $ignoreLength Hand out whole chunks whatever length is asked for.
     * @param bool $tellFails Make {@see tell()} throw, as some non-seekable streams do.
     */
    public function __construct(
        array $chunks,
        private readonly ?\Throwable $failure = null,
        private readonly ?int $size = null,
        private readonly bool $ignoreLength = false,
        private readonly bool $tellFails = false,
    ) {
        $this->chunks = $chunks;
    }

    public function close(): void {}

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function tell(): int
    {
        $this->tellFails and throw new \RuntimeException('Position unknown.');

        return $this->position;
    }

    public function eof(): bool
    {
        return $this->chunks === [] && $this->failure === null;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        throw new \RuntimeException('Not seekable.');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('Not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($this->chunks === []) {
            throw $this->failure ?? new \RuntimeException('Read past the end.');
        }

        $chunk = \array_shift($this->chunks);
        if (!$this->ignoreLength && \strlen($chunk) > $length) {
            \array_unshift($this->chunks, \substr($chunk, $length));
            $chunk = \substr($chunk, 0, $length);
        }

        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(\PHP_INT_MAX);
        }

        return $contents;
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    public function __toString(): string
    {
        return $this->getContents();
    }
}

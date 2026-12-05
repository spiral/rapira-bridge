<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Support\Grpc;

use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder\ResponseMetadata;

/**
 * Records the response metadata without the host's name rules.
 */
final class FakeResponseMetadata implements ResponseMetadata
{
    /** @var array<lowercase-string&non-empty-string, list<string>> */
    private array $headers = [];

    /** @var array<lowercase-string&non-empty-string, list<string>> */
    private array $trailers = [];

    public function addHeader(string $name, string $value): void
    {
        $this->headers[\strtolower($name)][] = $value;
    }

    public function addBinaryHeader(string $name, string $bytes): void
    {
        $this->headers[\strtolower($name)][] = $bytes;
    }

    public function addTrailer(string $name, string $value): void
    {
        $this->trailers[\strtolower($name)][] = $value;
    }

    public function addBinaryTrailer(string $name, string $bytes): void
    {
        $this->trailers[\strtolower($name)][] = $bytes;
    }

    public function headers(): Metadata
    {
        return new Metadata($this->headers);
    }

    public function trailers(): Metadata
    {
        return new Metadata($this->trailers);
    }
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support;

final readonly class Response
{
    /**
     * @param array<lowercase-string, list<string>> $headers
     */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers,
    ) {}

    /**
     * The values of a header joined with `, `; null when absent.
     */
    public function header(string $name): ?string
    {
        $values = $this->headers[\strtolower($name)] ?? null;

        return $values === null ? null : \implode(', ', $values);
    }
}

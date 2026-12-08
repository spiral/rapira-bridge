<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Support;

use Spiral\RapiraBridge\Http\Internal\Sapi;

/**
 * Records what the emitter sends through the SAPI, which the CLI SAPI of a test run would ignore. The head goes
 * out with the first chunk of the body, as it does under a real SAPI.
 */
final class RecordingSapi implements Sapi
{
    /** @var list<int> */
    public array $statuses = [];

    /** How many headers were set when the status last was. */
    public ?int $headersBeforeStatus = null;

    /** @var list<array{string, bool}> */
    public array $headers = [];

    /** Number of {@see clearHeaders()} calls. */
    public int $clears = 0;

    /** @var list<string> */
    public array $chunks = [];

    /** Number of {@see closeBuffers()} calls. */
    public int $bufferCloses = 0;

    /**
     * @param bool $sent Whether the head is out already, as output printed ahead of the response sends it.
     * @param bool $echo Print the chunks too, for a runtime double that captures the output of a request.
     * @param bool $perResponse Start every response with the head not sent, the way a real SAPI starts every
     *        request of a worker: the emitter closes the buffers once per response.
     */
    public function __construct(
        public bool $sent = false,
        private readonly bool $echo = false,
        private readonly bool $perResponse = false,
    ) {}

    #[\Override]
    public function status(int $code): void
    {
        $this->statuses[] = $code;
        $this->headersBeforeStatus = \count($this->headers);
    }

    #[\Override]
    public function header(string $line, bool $replace): void
    {
        $this->headers[] = [$line, $replace];
    }

    #[\Override]
    public function clearHeaders(): void
    {
        ++$this->clears;
    }

    #[\Override]
    public function headersSent(): bool
    {
        return $this->sent;
    }

    #[\Override]
    public function closeBuffers(): void
    {
        ++$this->bufferCloses;
        $this->perResponse and $this->sent = false;
    }

    #[\Override]
    public function write(string $chunk): void
    {
        $this->sent = true;
        $this->chunks[] = $chunk;
        if ($this->echo) {
            echo $chunk;
        }
    }
}

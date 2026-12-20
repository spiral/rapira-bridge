<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Support;

use Rapira\Sdk\Testing\Double\FakeRuntime;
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

    /** Whether PHP is kept from adding its default content type, as {@see dropDefaultType()} asks. */
    public bool $untyped = false;

    /** Number of {@see closeBuffers()} calls. */
    public int $bufferCloses = 0;

    /** How many statuses were set when the buffers last were closed. */
    public ?int $statusesBeforeClose = null;

    /** Number of {@see finishRequest()} calls. */
    public int $finishes = 0;

    /** The request of {@see $runtime} the head belongs to. */
    private int $request = 0;

    /**
     * @param bool $sent Whether the head is out already, as output printed ahead of the response sends it.
     * @param bool $echo Print the chunks too, for a runtime double that captures the output of a request.
     * @param FakeRuntime|null $runtime Start the head of every request it serves unsent, the way a real SAPI
     *        starts every request of a worker.
     */
    public function __construct(
        public bool $sent = false,
        private readonly bool $echo = false,
        private readonly ?FakeRuntime $runtime = null,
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
    public function dropDefaultType(): void
    {
        $this->untyped = true;
    }

    #[\Override]
    public function restoreDefaultType(): void
    {
        $this->untyped = false;
    }

    #[\Override]
    public function headersSent(): bool
    {
        if ($this->runtime !== null && $this->runtime->servedRequests !== $this->request) {
            $this->request = $this->runtime->servedRequests;
            $this->sent = false;
        }

        return $this->sent;
    }

    #[\Override]
    public function closeBuffers(): void
    {
        ++$this->bufferCloses;
        $this->statusesBeforeClose = \count($this->statuses);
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

    #[\Override]
    public function finishRequest(): void
    {
        ++$this->finishes;
        $this->runtime === null or \rapira_finish_request();
    }
}

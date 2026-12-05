<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Support\Grpc;

use Rapira\Exception\AlreadyFinalizedError;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\Call\Context;
use Rapira\Grpc\Call\Protocol;
use Rapira\Grpc\ErrorDetail;
use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder\ResponseMetadata;
use Rapira\Grpc\Status;
use Rapira\Grpc\UnaryCall;
use Rapira\InetAddress;

/**
 * In-memory {@see UnaryCall} that records how the worker answers it and enforces what the host does: one
 * answer, nothing after finalization, nothing once the host closed the call, only `ErrorDetail` details.
 */
final class FakeUnaryCall implements UnaryCall
{
    public ?string $response = null;
    public ?Status $status = null;
    public readonly FakeResponseMetadata $metadata;
    private bool $discarded = false;
    private bool $discardOnWrite = false;
    private readonly Context $context;

    /**
     * @param non-empty-string $method
     * @param array<lowercase-string&non-empty-string, list<string>> $metadata
     */
    public function __construct(
        private readonly string $message = '',
        string $method = 'rapira.test.Echo/Ping',
        array $metadata = [],
    ) {
        $this->metadata = new FakeResponseMetadata();
        $this->context = new Context(
            method: $method,
            metadata: new Metadata($metadata),
            deadline: null,
            remote: new InetAddress('10.0.0.7', 40000),
            tls: null,
            protocol: Protocol::Grpc,
            receivedAt: 1_700_000_000.25,
        );
    }

    /**
     * The host closed the call before the worker took it.
     */
    public function discard(): void
    {
        $this->discarded = true;
    }

    /**
     * The host closes the call while it is being handled: the first answer finds it gone.
     */
    public function discardOnWrite(): void
    {
        $this->discardOnWrite = true;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function getResponseMetadata(): ResponseMetadata
    {
        return $this->metadata;
    }

    public function respond(string $message): void
    {
        $this->assertOpen();
        $this->response = $message;
    }

    public function fail(Status $status): void
    {
        foreach ($status->details as $detail) {
            $detail instanceof ErrorDetail or throw new \TypeError('A status detail must be an ErrorDetail.');
        }

        $this->assertOpen();
        $this->status = $status;
    }

    public function isFinalized(): bool
    {
        return $this->discarded || $this->response !== null || $this->status !== null;
    }

    public function isCancelled(): bool
    {
        return $this->discarded;
    }

    private function assertOpen(): void
    {
        $this->discarded = $this->discarded || $this->discardOnWrite;
        $this->discarded and throw new WorkDiscardedException();
        $this->isFinalized() and throw new AlreadyFinalizedError();
    }
}

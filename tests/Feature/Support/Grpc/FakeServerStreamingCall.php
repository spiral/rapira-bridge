<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Support\Grpc;

use Rapira\Grpc\Call\Context;
use Rapira\Grpc\Call\Protocol;
use Rapira\Grpc\Metadata;
use Rapira\Grpc\Responder\ResponseMetadata;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\Status;
use Rapira\InetAddress;

/**
 * A server-streaming call that records only how it is failed.
 */
final class FakeServerStreamingCall implements ServerStreamingCall
{
    public ?Status $status = null;
    public bool $responded = false;

    /**
     * @param \Throwable|null $failure What {@see fail()} throws, as a broken host binding would.
     */
    public function __construct(
        private readonly ?\Throwable $failure = null,
    ) {}

    public function getMessage(): string
    {
        return '';
    }

    public function getContext(): Context
    {
        return new Context(
            method: 'rapira.test.Echo/Watch',
            metadata: new Metadata(),
            deadline: null,
            remote: new InetAddress('10.0.0.7', 40000),
            tls: null,
            protocol: Protocol::Grpc,
            receivedAt: 1_700_000_000.25,
        );
    }

    public function getResponseMetadata(): ResponseMetadata
    {
        return new FakeResponseMetadata();
    }

    public function respond(\Generator $messages): void
    {
        $this->responded = true;
    }

    public function fail(Status $status): void
    {
        $this->failure === null or throw $this->failure;
        $this->status = $status;
    }

    public function isFinalized(): bool
    {
        return $this->responded || $this->status !== null;
    }

    public function isCancelled(): bool
    {
        return false;
    }
}

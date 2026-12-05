<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Support\Grpc;

use Rapira\Exception\ClosedException;
use Rapira\Grpc\BidiStreamingCall;
use Rapira\Grpc\ClientStreamingCall;
use Rapira\Grpc\GrpcDispatcher;
use Rapira\Grpc\GrpcDispatcherInfo;
use Rapira\Grpc\ServerStreamingCall;
use Rapira\Grpc\UnaryCall;

/**
 * In-memory {@see GrpcDispatcher}: hands out the queued calls in order, then reports itself drained with
 * {@see ClosedException}, the way the host does at shutdown.
 */
final class FakeGrpcDispatcher implements GrpcDispatcher
{
    /** @var \Closure(): void|null Runs at the start of every {@see receive()}. */
    public ?\Closure $beforeReceive = null;

    /** Number of {@see receive()} calls, the one that found the queue drained included. */
    public int $receives = 0;

    /** @var list<UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall> */
    private array $queue;

    /** @var \WeakReference<UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall>|null */
    private ?\WeakReference $last = null;

    public function __construct(UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall ...$calls)
    {
        $this->queue = \array_values($calls);
    }

    public function name(): string
    {
        return 'grpc';
    }

    public function tryReceive(): UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall|null
    {
        return \array_shift($this->queue);
    }

    public function receive(int $timeout = -1): UnaryCall|ServerStreamingCall|ClientStreamingCall|BidiStreamingCall
    {
        ++$this->receives;
        ($this->beforeReceive)?->__invoke();

        // As the host: the worker serves one call at a time, so the previous one must be settled first.
        $previous = $this->last?->get();
        $previous === null || $previous->isFinalized() || $previous->isCancelled()
            or throw new \Error('The previous call is still open.');

        $call = \array_shift($this->queue) ?? throw new ClosedException('Drained.');
        $this->last = \WeakReference::create($call);

        return $call;
    }

    public function getInfo(): GrpcDispatcherInfo
    {
        throw new \LogicException('Not supported by the fake.');
    }

    public function getServices(): array
    {
        return [];
    }
}

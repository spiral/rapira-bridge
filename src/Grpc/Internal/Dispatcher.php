<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Grpc\Internal;

use Psr\Container\ContainerInterface;
use Rapira\Dispatcher as RapiraDispatcher;
use Rapira\Exception\AlreadyFinalizedError;
use Rapira\Exception\ClosedException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Grpc\Exception\GrpcException;
use Rapira\Grpc\GrpcDispatcher;
use Rapira\Grpc\Responder;
use Rapira\Grpc\Status;
use Rapira\Grpc\StatusCode;
use Rapira\Grpc\UnaryCall;
use Rapira\Mode;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\Environment\AppEnvironment;
use Spiral\Boot\FinalizerInterface;
use Spiral\Exceptions\ExceptionHandlerInterface;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;

/**
 * Serves gRPC in Rapira {@see Mode::Dispatcher}: takes calls from the gRPC dispatcher and hands each unary
 * one to the {@see UnaryCallHandlerInterface}. Other kinds of calls are answered `UNIMPLEMENTED`.
 *
 * One call at a time, on a blocking `receive()`: the application's services live for the whole process
 * and are finalized between calls.
 *
 * @internal
 */
#[DispatcherScope(scope: 'grpc')]
final readonly class Dispatcher implements DispatcherInterface
{
    public function __construct(
        private GrpcDispatcher $dispatcher,
        private ContainerInterface $container,
        private ExceptionHandlerInterface $errorHandler,
        private FinalizerInterface $finalizer,
        private AppEnvironment $environment,
    ) {}

    public static function canServe(Mode $mode, ContainerInterface $container): bool
    {
        return $mode === Mode::Dispatcher && $container->get(RapiraDispatcher::class) instanceof GrpcDispatcher;
    }

    /**
     * Keeps receiving calls until the host drains the dispatcher.
     *
     * @throws DispatcherNotFoundException No handler is bound: the worker fails at its start, not on the first call.
     */
    #[\Override]
    public function serve(): void
    {
        $this->container->has(UnaryCallHandlerInterface::class) or throw new DispatcherNotFoundException(
            \sprintf('To serve the Rapira `grpc` dispatcher, bind `%s` in the container.', UnaryCallHandlerInterface::class),
        );
        /** @var UnaryCallHandlerInterface $handler */
        $handler = $this->container->get(UnaryCallHandlerInterface::class);

        while ($this->serveNext($handler));
    }

    /**
     * Serves one call; false once the host drained the dispatcher.
     *
     * Every path settles the call before the next `receive()`, which the host refuses while one is open.
     */
    private function serveNext(UnaryCallHandlerInterface $handler): bool
    {
        try {
            $call = $this->dispatcher->receive();
        } catch (ClosedException) {
            return false;
        }

        // The client left or the deadline passed while the call waited in the queue.
        if ($call->isCancelled()) {
            return true;
        }

        try {
            $call instanceof UnaryCall
                ? $this->handle($handler, $call)
                : $this->fail($call, new Status(StatusCode::Unimplemented, 'Only unary gRPC calls are supported.'));
        } finally {
            $this->finalizer->finalize(false);
        }

        return true;
    }

    private function handle(UnaryCallHandlerInterface $handler, UnaryCall $call): void
    {
        try {
            $handler->handle($call);
            // A call the host closed counts as finalized too.
            $call->isFinalized() or throw new \LogicException(
                \sprintf('The gRPC handler returned without answering `%s`.', $call->getContext()->method),
            );
        } catch (WorkDiscardedException) {
            // The host closed the call meanwhile and has already failed it.
        } catch (GrpcException $e) {
            // Once the call is answered, the status has nowhere to go.
            $call->isFinalized() ? $this->errorHandler->report($e) : $this->fail($call, $e->status);
        } catch (\Throwable $e) {
            $this->errorHandler->report($e);
            $this->fail($call, $this->internal($e));
        }
    }

    /**
     * Fails a call unless it is already answered or closed.
     */
    private function fail(Responder $call, Status $status): void
    {
        try {
            $call->fail($status);
        } catch (WorkDiscardedException|AlreadyFinalizedError) {
            // The handler answered before it failed, or the host closed the call: the answer stands.
        } catch (\Throwable $e) {
            // The host refused the status itself, such as a detail that is not an `ErrorDetail`.
            $this->errorHandler->report($e);
            $call->fail($this->internal($e));
        }
    }

    private function internal(\Throwable $e): Status
    {
        return new Status(
            StatusCode::Internal,
            // The status message reaches the client, and an exception message may hold internals.
            $this->environment->isProduction() ? 'Internal server error.' : $e->getMessage(),
        );
    }
}

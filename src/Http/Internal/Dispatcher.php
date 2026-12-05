<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Rapira\Dispatcher as RapiraDispatcher;
use Rapira\Exception\ClosedException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\Http\HttpDispatcher;
use Rapira\Mode;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\Environment\AppEnvironment;
use Spiral\Boot\FinalizerInterface;
use Spiral\Exceptions\ExceptionHandlerInterface;
use Spiral\Exceptions\Verbosity;
use Spiral\Http\Http;

/**
 * Serves HTTP in Rapira {@see Mode::Dispatcher}: takes {@see Exchange} units from the HTTP dispatcher and
 * writes each response back through its exchange.
 *
 * One unit at a time, on a blocking `receive()`: the application's services live for the whole process
 * and are finalized between requests, so two requests in flight at once would share them.
 *
 * @internal
 */
#[DispatcherScope(scope: 'http')]
final readonly class Dispatcher implements DispatcherInterface
{
    public function __construct(
        private HttpDispatcher $dispatcher,
        private DispatcherRequestFactory $requestFactory,
        private Http $http,
        private ExceptionHandlerInterface $errorHandler,
        private ResponseFactoryInterface $responseFactory,
        private FinalizerInterface $finalizer,
        private AppEnvironment $environment,
    ) {}

    public static function canServe(Mode $mode, ContainerInterface $container): bool
    {
        return $mode === Mode::Dispatcher && $container->get(RapiraDispatcher::class) instanceof HttpDispatcher;
    }

    /**
     * Keeps receiving exchanges until the host drains the dispatcher.
     */
    #[\Override]
    public function serve(): void
    {
        while ($this->serveNext());
    }

    /**
     * Serves one exchange; false once the host drained the dispatcher.
     *
     * Handling and emitting fail separately: until the head is committed an error response can still take
     * the place of the one that failed; after that the exchange is left unfinalized and the host fails it
     * once it is released.
     *
     * The exchange lives in a local of its own frame, never in an argument: an exception trace keeps the
     * arguments of every frame, and a reporter that keeps the exception would keep an unfinalized exchange
     * alive, which the host refuses to receive past.
     */
    private function serveNext(): bool
    {
        try {
            $exchange = $this->dispatcher->receive();
        } catch (ClosedException) {
            return false;
        }

        // The client left or the deadline passed while the unit waited in the queue.
        if ($exchange->isCancelled()) {
            return true;
        }

        try {
            try {
                $response = $this->http->handle($this->requestFactory->create($exchange));
            } catch (\Throwable $e) {
                $response = $this->errorToResponse($e);
            }

            $emitter = new ExchangeEmitter($exchange);
            try {
                $emitter->emit($response);
            } catch (WorkDiscardedException) {
                // The host closed the exchange meanwhile and has already failed it.
            } catch (\Throwable $e) {
                if ($emitter->isCommitted()) {
                    // Nothing can replace a response whose head is out.
                    $this->errorHandler->report($e);
                } else {
                    $this->emitError($emitter, $e);
                }
            }
        } finally {
            $this->finalizer->finalize(false);
        }

        return true;
    }

    private function emitError(ExchangeEmitter $emitter, \Throwable $e): void
    {
        try {
            $emitter->emit($this->errorToResponse($e));
        } catch (\Throwable) {
            // The host closed the exchange, or the error response failed too: nobody left to answer.
        }
    }

    private function errorToResponse(\Throwable $e): ResponseInterface
    {
        $this->errorHandler->report($e);

        $response = $this->responseFactory->createResponse(500);
        if ($this->environment->isProduction()) {
            return $response;
        }

        try {
            $details = $this->errorHandler->render($e, Verbosity::VERBOSE);
        } catch (\Throwable) {
            // A failing renderer must not take the worker down with the error it was rendering.
            return $response;
        }

        $response->getBody()->write($details);

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
}

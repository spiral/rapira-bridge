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
        try {
            while (true) {
                $this->serveExchange($this->dispatcher->receive());
            }
        } catch (ClosedException) {
            // Drained: no more work will ever arrive.
        }
    }

    /**
     * Handling and emitting fail separately: until the head is committed an error response can still take
     * the place of the one that failed; after that the exchange is left unfinalized and the host fails it.
     *
     * A method of its own so that the exchange is released, and an unfinalized one failed by the host,
     * before the worker blocks waiting for the next one.
     */
    private function serveExchange(Exchange $exchange): void
    {
        // The client left or the deadline passed while the unit waited in the queue.
        if ($exchange->isCancelled()) {
            return;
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
                try {
                    $emitter->emit($this->errorToResponse($e));
                } catch (\Throwable) {
                    // The head is already out: nothing left to answer with.
                }
            }
        } finally {
            $this->finalizer->finalize(false);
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

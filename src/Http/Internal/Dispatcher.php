<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Psr\Container\ContainerInterface;
use Rapira\Dispatcher as RapiraDispatcher;
use Rapira\Exception\ClosedException;
use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\Http\HttpDispatcher;
use Rapira\Mode;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Http\Config\HttpConfig;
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
    /** @var positive-int */
    private int $bufferSize;

    public function __construct(
        private HttpDispatcher $dispatcher,
        private DispatcherRequestFactory $requestFactory,
        private Http $http,
        private ErrorResponder $errors,
        private FinalizerInterface $finalizer,
        HttpConfig $config,
    ) {
        $this->bufferSize = BufferSize::from($config, ExchangeEmitter::DEFAULT_BUFFER_SIZE);
    }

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
                $response = $this->errors->respond($e);
            }

            $emitter = new ExchangeEmitter($exchange, $this->bufferSize);
            try {
                $emitter->emit($response);
            } catch (WorkDiscardedException) {
                // The host closed the exchange meanwhile and has already failed it.
            } catch (\Throwable $e) {
                if ($emitter->isCommitted()) {
                    // Nothing can replace a response whose head is out.
                    $this->errors->report($e);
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
            $emitter->emit($this->errors->respond($e));
        } catch (\Throwable) {
            // The host closed the exchange, or the error response failed too: nobody left to answer.
        }
    }
}

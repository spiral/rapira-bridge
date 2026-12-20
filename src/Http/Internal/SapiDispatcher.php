<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Rapira\Mode;
use Rapira\Sdk\Http\SapiRequestFactory;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Http\Http;

use function Rapira\handle_request;

/**
 * Serves HTTP in Rapira {@see Mode::Classic} and {@see Mode::Worker}, where the request arrives through the
 * SAPI superglobals and the response leaves through `header()` and `echo`: one request per process in the
 * classic mode, one request per `Rapira\handle_request()` call in the worker mode. Any other web SAPI is served
 * as the classic mode.
 *
 * @internal
 */
#[DispatcherScope(scope: 'http')]
final readonly class SapiDispatcher implements DispatcherInterface
{
    public function __construct(
        private Mode $mode,
        private SapiRequestFactory $requestFactory,
        private Http $http,
        private ErrorResponder $errors,
        private FinalizerInterface $finalizer,
        private SapiEmitter $emitter,
    ) {}

    /**
     * Outside Rapira the runtime reports {@see Mode::Classic} too, so the classic mode is taken for any web
     * request: PHP-FPM or `php -S` hands it over the same way. A console command, a RoadRunner worker or a
     * test run is left to other dispatchers, and so is a CLI-like SAPI such as `micro`, which carries no
     * request. In the console `$_SERVER` holds the environment, so the request alone does not tell.
     *
     * @param string $sapi The SAPI the process runs under.
     */
    public static function canServe(Mode $mode, string $sapi = \PHP_SAPI): bool
    {
        return $mode === Mode::Worker
            || ($mode === Mode::Classic
                && !\in_array($sapi, ['cli', 'phpdbg'], true)
                && isset($_SERVER['REQUEST_METHOD']));
    }

    /**
     * Serves the request of the process, or in the worker mode every request until the host hands out no more.
     *
     * @throws \Throwable What failed while answering or finalizing a request.
     */
    #[\Override]
    public function serve(): void
    {
        if ($this->mode === Mode::Classic) {
            $this->handle();
            return;
        }

        // The host hands a failure out of the handler to the exception handler of the application and goes on
        // serving, on state that can no longer be trusted. So the loop stops on it, and the process ends with it.
        $failure = null;
        $handler = function () use (&$failure): bool {
            try {
                return $this->handle();
            } catch (\Throwable $e) {
                $failure = $e;
                return false;
            } finally {
                $this->emitter->reset();
            }
        };
        while (handle_request($handler) && $failure === null);

        $failure === null or throw $failure;
    }

    /**
     * A failure of the application or of its response is answered with an error response. What fails while
     * answering or finalizing is thrown, the status set to a bare `500` while it still can be.
     */
    private function handle(): bool
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        try {
            try {
                $response = $this->http->handle($this->requestFactory->create());
            } catch (\Throwable $e) {
                $response = $this->errors->respond($e);
            }

            try {
                $this->emitter->emit($response, $method);
            } catch (\Throwable $e) {
                // Nothing can replace a response whose head is out: the client gets it cut short.
                $this->emitter->isCommitted()
                    ? $this->errors->report($e)
                    : $this->emitError($e, $method);
            }

            // The client gets the response now, not after the application is finalized.
            $this->emitter->finish();
        } catch (\Throwable $e) {
            // Otherwise the client gets a `200` with nothing in it.
            $this->emitter->fail();
            throw $e;
        } finally {
            $this->finalizer->finalize(false);
        }

        return true;
    }

    private function emitError(\Throwable $e, string $method): void
    {
        try {
            $this->emitter->emit($this->errors->respond($e), $method);
        } catch (\Throwable $failure) {
            // The error response failed too, or reporting the first failure did: a bare `500` is all that is left.
            $this->emitter->fail();
            $this->errors->report($failure);
        }
    }
}

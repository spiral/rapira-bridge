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
 * classic mode, one request per `Rapira\handle_request()` call in the worker mode.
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
     * Outside Rapira the runtime reports {@see Mode::Classic} too, so the classic mode is told apart by the
     * extension: the SAPI name is no sign, the host has reported both `rapira` and `fastcgi`.
     *
     * @param bool|null $extension Whether the Rapira extension is loaded; detected when null.
     */
    public static function canServe(Mode $mode, ?bool $extension = null): bool
    {
        return $mode === Mode::Worker
            || ($mode === Mode::Classic && ($extension ?? \extension_loaded('rapira')));
    }

    /**
     * Serves the request of the process, or in the worker mode every request until the host hands out no more.
     */
    #[\Override]
    public function serve(): void
    {
        if ($this->mode === Mode::Classic) {
            $this->handle();
            return;
        }

        while (handle_request($this->handle(...)));
    }

    /**
     * A failure of the application or of its response is answered with an error response. What fails while
     * reporting, answering or finalizing is thrown: in the worker mode that is a fatal error, and the host
     * replaces the worker, whose state can no longer be trusted.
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
                // The failed response left nothing behind, so the error response takes its place whole.
                $this->emitError($e, $method);
            }

            // The client gets the response now, not after the application is finalized.
            \rapira_finish_request();
        } finally {
            $this->finalizer->finalize(false);
        }

        return true;
    }

    private function emitError(\Throwable $e, string $method): void
    {
        try {
            $this->emitter->emit($this->errors->respond($e), $method);
        } catch (\Throwable $e) {
            // The error response failed too, output sent ahead of it for one: the host answers whatever is left.
            $this->errors->report($e);
        }
    }
}

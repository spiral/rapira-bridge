<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Rapira\LogLevel;
use Rapira\Mode;
use Rapira\Sdk\Http\SapiRequestFactory;
use Spiral\Attribute\DispatcherScope;
use Spiral\Boot\DispatcherInterface;
use Spiral\Boot\FinalizerInterface;
use Spiral\Http\Http;

use function Rapira\handle_request;
use function Rapira\log;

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
            }
        };
        while (handle_request($handler) && $failure === null);

        $failure === null or throw $failure;
    }

    /**
     * Drops what was printed since the buffer at $level was opened, and tells the host log how much.
     */
    private static function discardOutput(int $level): void
    {
        // Each buffer is dropped, never flushed: flushing runs its handler, which may set headers, as `ob_gzhandler`
        // sets `Content-Encoding`. The application may have closed buffers itself, the one of the request too.
        $output = '';
        while (\ob_get_level() > $level) {
            $output = (string) \ob_get_contents() . $output;
            \ob_end_clean();
        }

        $output === '' or log(
            \sprintf('Dropped %d bytes printed outside the HTTP response.', \strlen($output)),
            LogLevel::Warning,
            ['output' => \substr($output, 0, 1024)],
        );
    }

    /**
     * A failure of the application or of its response is answered with an error response. What fails while
     * answering or finalizing is thrown, the status set to a bare `500` while it still can be.
     */
    private function handle(): bool
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        try {
            // Output printed outside the response would send the head ahead of it and leave `header()` no effect.
            $level = \ob_get_level();
            \ob_start();
            try {
                $response = $this->http->handle($this->requestFactory->create());
            } catch (\Throwable $e) {
                $response = $this->errors->respond($e);
            } finally {
                self::discardOutput($level);
            }

            try {
                $this->emitter->emit($response, $method);
            } catch (\Throwable $e) {
                // The failed response left nothing behind, so the error response takes its place whole.
                $this->emitError($e, $method);
            }

            // The client gets the response now, not after the application is finalized.
            \rapira_finish_request();
        } catch (\Throwable $e) {
            // Otherwise the client gets a `200` with nothing in it.
            $this->emitter->fail();
            throw $e;
        } finally {
            // The emitter clears it for a response without a type; the next request starts from the default.
            \ini_restore('default_mimetype');
            $this->finalizer->finalize(false);
        }

        return true;
    }

    private function emitError(\Throwable $e, string $method): void
    {
        try {
            $this->emitter->emit($this->errors->respond($e), $method);
        } catch (\Throwable $e) {
            // The error response failed too, or reporting the first failure did: a bare `500` is all that is left.
            $this->emitter->fail();
            $this->errors->report($e);
        }
    }
}

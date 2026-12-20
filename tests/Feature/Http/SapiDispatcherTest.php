<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Spiral\Core\Scope;
use Spiral\Exceptions\ExceptionHandler;
use Spiral\Http\Config\HttpConfig;
use Spiral\RapiraBridge\Http\Internal\SapiDispatcher;
use Spiral\RapiraBridge\Tests\App\Support\Finalizations;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
use Testo\Assert;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

/**
 * The application in the worker and classic modes, where the request comes from the superglobals and the
 * response leaves through the SAPI, recorded by {@see Application::$sapi}.
 */
#[Test]
final class SapiDispatcherTest
{
    #[AfterTest]
    public function resetRuntime(): void
    {
        FakeRuntime::reset();
    }

    public function servesEveryWorkerRequestUntilTheHostStops(): void
    {
        $runtime = self::worker()
            ->queue('GET', '/hello?name=first')
            ->queue('GET', '/hello?name=second');

        $app = Application::bootIn($runtime);
        $app->kernel->serve();

        Assert::same($runtime->outputs, ['Hello, first', 'Hello, second']);
        Assert::same($runtime->finishedRequests, 2);
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function writesTheBodyInChunksOfTheConfiguredSize(): void
    {
        $runtime = self::worker()->queue('GET', '/hello');
        $app = Application::bootIn($runtime);
        $app->container->bindSingleton(HttpConfig::class, new HttpConfig(['chunkSize' => 4]));

        $app->kernel->serve();

        Assert::same($app->sapi->chunks, ['Hell', 'o, w', 'orld']);
    }

    public function passesTheRequestToTheApplication(): void
    {
        $runtime = self::worker()->queue(
            'POST',
            '/echo?page=2',
            server: ['HTTP_X_PROBE' => 'probe'],
            cookies: ['sid' => 'abc'],
            post: ['name' => 'Rapira'],
        );

        Application::bootIn($runtime)->kernel->serve();

        $data = \json_decode($runtime->outputs[0], true, flags: \JSON_THROW_ON_ERROR);
        Assert::same($data['method'], 'POST');
        Assert::same($data['uri'], 'http://localhost/echo?page=2');
        Assert::same($data['query'], ['page' => '2']);
        Assert::same($data['parsed'], ['name' => 'Rapira']);
        Assert::same($data['cookies'], ['sid' => 'abc']);
        Assert::same($data['header'], 'probe');
        Assert::same($data['remote'], '127.0.0.1');
    }

    public function answersHandlerFailureAndKeepsServing(): void
    {
        $runtime = self::worker()
            ->queue('GET', '/fail')
            ->queue('GET', '/hello');

        $app = Application::bootIn($runtime);
        $app->kernel->serve();

        Assert::string($runtime->outputs[0])->contains('Failure while handling the request');
        Assert::same($runtime->outputs[1], 'Hello, world');
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function replacesBodyThatFailsBeforeTheHeadWithTheErrorResponse(): void
    {
        $runtime = self::worker()->queue('GET', '/broken-body');

        $app = Application::bootIn($runtime);
        $app->kernel->serve();

        Assert::string($runtime->outputs[0])->contains('Failure while rendering the body');
        Assert::same($app->sapi->statuses, [500]);
    }

    public function failureAfterTheBodyStartedCutsTheResponseAndKeepsServing(): void
    {
        $runtime = self::worker()
            ->queue('GET', '/partial')
            ->queue('GET', '/hello');
        $app = Application::bootIn($runtime);
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($runtime->outputs, ['partial', 'Hello, world']);
        Assert::same($app->sapi->statuses, [200, 200]);
        Assert::same($reported, ['Failure after the head went out']);
    }

    public function failureThatEscapesFinalizesTheRequestAndEndsTheWorker(): void
    {
        $runtime = self::worker()
            ->queue('GET', '/fail')
            ->queue('GET', '/hello');
        $app = Application::bootIn($runtime);
        $app->container->bindSingleton(ResponseFactoryInterface::class, new class implements ResponseFactoryInterface {
            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                throw new \LogicException('No responses today.');
            }
        });

        // Not `Assert::fail()` inside the `try`: Testo's own failure is a `LogicException` too.
        $failure = null;
        try {
            $app->kernel->serve();
        } catch (\LogicException $failure) {
        }

        Assert::same($failure?->getMessage(), 'No responses today.');

        Assert::same($app->container->get(Finalizations::class)->count, 1);
        Assert::same($app->sapi->statuses, [500]);
        // The host would hand the failure to the exception handler and go on serving with this state.
        Assert::same($runtime->servedRequests, 1);
    }

    public function failingErrorResponseOfFailedBodyIsAnsweredWithBareServerError(): void
    {
        $runtime = self::worker()->queue('GET', '/broken-body');
        $app = Application::bootIn($runtime);
        $responses = $app->container->get(ResponseFactoryInterface::class);
        // The application gets its response; the error response for its failing body cannot be built.
        $app->container->bindSingleton(ResponseFactoryInterface::class, new readonly class($responses) implements ResponseFactoryInterface {
            public function __construct(
                private ResponseFactoryInterface $responses,
            ) {}

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                $code === 500 and throw new \LogicException('No error responses today.');

                return $this->responses->createResponse($code, $reasonPhrase);
            }
        });
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($app->sapi->statuses, [500]);
        Assert::same($runtime->outputs, ['']);
        Assert::same($reported, ['Failure while rendering the body', 'No error responses today.']);
    }

    public function hidesErrorDetailsInProduction(): void
    {
        $runtime = self::worker()->queue('GET', '/fail');

        Application::bootIn($runtime, ['APP_ENV' => 'production'])->kernel->serve();

        Assert::same($runtime->outputs, ['']);
    }

    public function answersHeadWithoutBody(): void
    {
        $runtime = self::worker()->queue('HEAD', '/hello');

        Application::bootIn($runtime)->kernel->serve();

        Assert::same($runtime->outputs, ['']);
    }

    public function leavesOutTheBodyOfBodilessStatus(): void
    {
        $runtime = self::worker()->queue('GET', '/status?code=204');

        Application::bootIn($runtime)->kernel->serve();

        Assert::same($runtime->outputs, ['']);
    }

    public function restoresTheDefaultContentTypeAfterTheRequest(): void
    {
        $runtime = self::worker()->queue('GET', '/untyped');
        $app = Application::bootIn($runtime);

        $app->kernel->serve();

        Assert::same($runtime->outputs, ['untyped']);
        Assert::false($app->sapi->untyped);
    }

    public function leavesTheDefaultContentTypeOfClassicProcessToItsEnd(): void
    {
        $app = Application::boot(Mode::Classic);
        $saved = [$_SERVER, $_GET];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/untyped', 'HTTP_HOST' => 'localhost'];
        $_GET = [];

        \ob_start();
        try {
            $app->container->runScope(
                new Scope('http'),
                static fn(SapiDispatcher $dispatcher) => $dispatcher->serve(),
            );
        } finally {
            \ob_end_clean();
            [$_SERVER, $_GET] = $saved;
        }

        // Restored before the head went out at the end of the process, it would type the response after all.
        Assert::true($app->sapi->untyped);
    }

    public function servesTheSingleRequestOfClassicProcess(): void
    {
        $app = Application::boot(Mode::Classic);
        $saved = [$_SERVER, $_GET];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/hello?name=classic', 'HTTP_HOST' => 'localhost'];
        $_GET = ['name' => 'classic'];

        \ob_start();
        try {
            // The kernel would not pick the dispatcher: a test runs under the console SAPI.
            $app->container->runScope(
                new Scope('http'),
                static fn(SapiDispatcher $dispatcher) => $dispatcher->serve(),
            );
        } finally {
            $output = (string) \ob_get_clean();
            [$_SERVER, $_GET] = $saved;
        }

        Assert::same($output, 'Hello, classic');
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    private static function worker(): FakeRuntime
    {
        return new FakeRuntime(Mode::Worker, captureOutput: true);
    }
}

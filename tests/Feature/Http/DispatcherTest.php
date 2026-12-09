<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Rapira\Http\FormField;
use Rapira\Http\Multipart;
use Rapira\Http\UploadedFile;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Spiral\Exceptions\ExceptionHandler;
use Spiral\Exceptions\ExceptionHandlerInterface;
use Spiral\Exceptions\Verbosity;
use Spiral\Http\Config\HttpConfig;
use Spiral\RapiraBridge\Tests\App\Support\Finalizations;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

#[Test]
final class DispatcherTest
{
    #[AfterTest]
    public function resetRuntime(): void
    {
        FakeRuntime::reset();
    }

    public function writesTheBodyInChunksOfTheConfiguredSize(): void
    {
        $exchange = FakeExchange::for('/hello');
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher($exchange));
        $app->container->bindSingleton(HttpConfig::class, new HttpConfig(['chunkSize' => 4]));

        $app->kernel->serve();

        Assert::same($exchange->chunks, ['Hell', 'o, w', 'orld']);
    }

    public function servesEveryExchangeUntilDrained(): void
    {
        $first = FakeExchange::for('/hello?name=first');
        $second = FakeExchange::for('/hello?name=second');
        $dispatcher = new FakeHttpDispatcher($first, $second);

        $app = $this->serve($dispatcher);

        Assert::same($first->status, 200);
        Assert::same($first->getBody(), 'Hello, first');
        Assert::true($first->isFinalized());
        Assert::same($second->getBody(), 'Hello, second');
        Assert::true($second->isFinalized());
        Assert::same($dispatcher->receives, 3);
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function passesTheRequestToTheApplication(): void
    {
        $exchange = FakeExchange::for(
            '/echo?a=1&b[]=2',
            method: 'POST',
            headers: [
                'x-probe' => ['probe'],
                'cookie' => ['sid=abc', 'theme=dark'],
                'content-type' => ['application/x-www-form-urlencoded'],
            ],
            body: 'field=value',
        );

        $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->status, 200);
        Assert::same($exchange->header('content-type'), 'application/json');
        Assert::same(\json_decode($exchange->getBody(), true), [
            'method' => 'POST',
            'uri' => 'http://localhost:8080/echo?a=1&b%5B%5D=2',
            'protocol' => '1.1',
            'query' => ['a' => '1', 'b' => ['2']],
            'cookies' => ['sid' => 'abc', 'theme' => 'dark'],
            'parsed' => ['field' => 'value'],
            'body' => 'field=value',
            'files' => [],
            'header' => 'probe',
            'remote' => '10.0.0.7',
        ]);
    }

    public function passesMultipartUploads(): void
    {
        $tmp = \tempnam(\sys_get_temp_dir(), 'rapira');
        \file_put_contents($tmp, 'file contents');
        $exchange = FakeExchange::for('/echo', method: 'POST', body: new Multipart(
            fields: [new FormField('title', 'report', [])],
            files: [new UploadedFile('document', 'report.txt', 'text/plain', [], $tmp, 13)],
        ));

        try {
            $this->serve(new FakeHttpDispatcher($exchange));
        } finally {
            @\unlink($tmp);
        }

        $data = \json_decode($exchange->getBody(), true);
        Assert::same($data['parsed'], ['title' => 'report']);
        Assert::same($data['files'], ['document' => ['name' => 'report.txt', 'size' => 13, 'content' => 'file contents']]);
    }

    public function writesHeadersWithoutAStaleContentLength(): void
    {
        $exchange = FakeExchange::for('/headers');

        $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->header('x-custom'), 'a, b');
        Assert::same($exchange->headers['Set-Cookie'], ['first=1', 'second=2']);
        Assert::null($exchange->header('content-length'));
        Assert::same($exchange->getBody(), 'headers');
    }

    public function handlerFailureIsAnsweredWithAnErrorResponse(): void
    {
        $exchange = FakeExchange::for('/fail');

        $app = $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->status, 500);
        Assert::same($exchange->header('content-type'), 'text/plain; charset=utf-8');
        Assert::string($exchange->getBody())->contains('Failure while handling the request');
        Assert::true($exchange->isFinalized());
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function failingRendererLeavesTheErrorResponseBare(): void
    {
        $failure = FakeExchange::for('/fail');
        $next = FakeExchange::for('/hello');
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher($failure, $next));
        $app->container->bindSingleton(ExceptionHandlerInterface::class, new class extends ExceptionHandler {
            public function render(
                \Throwable $exception,
                ?Verbosity $verbosity = Verbosity::BASIC,
                ?string $format = null,
            ): string {
                throw new \LogicException('The renderer failed.');
            }
        });

        $app->kernel->serve();

        Assert::same($failure->status, 500);
        Assert::same($failure->getBody(), '');
        Assert::same($next->getBody(), 'Hello, world');
    }

    public function failureThatEscapesStillFinalizesTheRequest(): void
    {
        $exchange = FakeExchange::for('/fail');
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher($exchange));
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
    }

    public function headRequestGetsTheLengthWithoutTheBody(): void
    {
        $exchange = FakeExchange::for('/hello', method: 'HEAD');

        $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->status, 200);
        Assert::same($exchange->header('content-length'), '12');
        Assert::same($exchange->getBody(), '');
    }

    public function generatorResponseIsStreamed(): void
    {
        $exchange = FakeExchange::for('/generator');

        $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->status, 200);
        Assert::same($exchange->getBody(), 'one,two');
        Assert::true($exchange->isFinalized());
    }

    public function failuresAreReported(): void
    {
        $handlerFailure = FakeExchange::for('/fail');
        $bodyFailure = FakeExchange::for('/broken-body');
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher($handlerFailure, $bodyFailure));
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($reported, ['Failure while handling the request', 'Failure while rendering the body']);
    }

    public function errorDetailsAreHiddenInProduction(): void
    {
        $exchange = FakeExchange::for('/fail');

        $this->serve(new FakeHttpDispatcher($exchange), ['APP_ENV' => 'production']);

        Assert::same($exchange->status, 500);
        Assert::same($exchange->getBody(), '');
    }

    public function bodyFailureBeforeTheHeadIsAnsweredWithAnErrorResponse(): void
    {
        $exchange = FakeExchange::for('/broken-body');

        $this->serve(new FakeHttpDispatcher($exchange));

        Assert::same($exchange->status, 500);
        Assert::string($exchange->getBody())->contains('Failure while rendering the body');
        Assert::true($exchange->isFinalized());
    }

    public function failureAfterTheHeadWentOutDoesNotStopTheWorker(): void
    {
        $first = FakeExchange::for('/partial');
        $second = FakeExchange::for('/hello');

        $app = $this->serve(new FakeHttpDispatcher($first, $second));

        Assert::same($first->status, 200);
        Assert::same($first->getBody(), 'partial');
        Assert::false($first->isFinalized());
        Assert::same($second->getBody(), 'Hello, world');
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function failedExchangeIsReleasedBeforeWaitingForMoreWork(): void
    {
        // Xdebug's develop mode keeps the last exception together with the local variables of its frames.
        \in_array('develop', \explode(',', (string) \ini_get('xdebug.mode')), true)
            and throw new SkipTest('Xdebug develop mode keeps the exchange alive.');

        $exchange = FakeExchange::for('/partial');
        $reference = \WeakReference::create($exchange);
        $dispatcher = new FakeHttpDispatcher($exchange);
        unset($exchange);

        $released = null;
        $dispatcher->beforeReceive = static function () use ($dispatcher, $reference, &$released): void {
            $dispatcher->receives === 2 and $released = $reference->get() === null;
        };
        $app = Application::boot(Mode::Dispatcher, $dispatcher, ['APP_ENV' => 'production']);
        // A reporter that keeps the exception keeps its trace, with the arguments of every frame.
        $retained = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$retained): void {
                $retained[] = $e;
            },
        );

        $app->kernel->serve();

        Assert::count($retained, 1);
        Assert::true($released);
    }

    public function failureAfterTheHeadIsReportedWithoutRendering(): void
    {
        $exchange = FakeExchange::for('/partial');
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher($exchange));
        $handler = new class extends ExceptionHandler {
            /** @var list<string> */
            public array $reported = [];

            public function report(\Throwable $exception): void
            {
                $this->reported[] = $exception->getMessage();
            }

            public function render(
                \Throwable $exception,
                ?Verbosity $verbosity = Verbosity::BASIC,
                ?string $format = null,
            ): string {
                throw new \LogicException('Nothing should be rendered.');
            }
        };
        $app->container->bindSingleton(ExceptionHandlerInterface::class, $handler);

        $app->kernel->serve();

        Assert::same($handler->reported, ['Failure after the head went out']);
        Assert::same($exchange->getBody(), 'partial');
    }

    public function exchangeCancelledWhileQueuedIsSkipped(): void
    {
        $exchange = FakeExchange::for('/hello');
        $exchange->discard();
        $next = FakeExchange::for('/hello?name=next');

        $app = $this->serve(new FakeHttpDispatcher($exchange, $next));

        Assert::null($exchange->status);
        Assert::same($next->getBody(), 'Hello, next');
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function exchangeClosedByTheHostStillGetsFinalized(): void
    {
        $exchange = FakeExchange::for('/hello');
        $exchange->discardOnWrite();

        $app = $this->serve(new FakeHttpDispatcher($exchange));

        Assert::null($exchange->status);
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    /**
     * @param array<non-empty-string, string> $env
     */
    private function serve(FakeHttpDispatcher $dispatcher, array $env = []): Application
    {
        $app = Application::boot(Mode::Dispatcher, $dispatcher, $env);
        $app->kernel->serve();

        return $app;
    }
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Grpc;

use Rapira\Grpc\StatusCode;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Spiral\Exceptions\ExceptionHandler;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;
use Spiral\RapiraBridge\Tests\App\Grpc\GrpcOnlyKernel;
use Spiral\RapiraBridge\Tests\App\Support\Finalizations;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
use Spiral\RapiraBridge\Tests\Feature\Support\Grpc\FakeGrpcDispatcher;
use Spiral\RapiraBridge\Tests\Feature\Support\Grpc\FakeServerStreamingCall;
use Spiral\RapiraBridge\Tests\Feature\Support\Grpc\FakeUnaryCall;
use Testo\Assert;
use Testo\Expect;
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

    public function servesEveryCallUntilDrained(): void
    {
        $first = self::call('first', ['x-request-id' => ['abc']]);
        $second = self::call('second');
        $dispatcher = new FakeGrpcDispatcher($first, $second);

        $app = $this->serve($dispatcher);

        Assert::same($first->response, "\x0a\x05first");
        Assert::same($first->metadata->headers()->values('x-handled-by'), ['spiral']);
        Assert::same($first->metadata->trailers()->values('x-request-id'), ['abc']);
        Assert::same($second->response, "\x0a\x06second");
        Assert::same($second->metadata->trailers()->values('x-request-id'), ['none']);
        Assert::same($dispatcher->receives, 3);
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function grpcExceptionFailsTheCallWithItsStatus(): void
    {
        $call = self::call('reject');

        $app = $this->serve(new FakeGrpcDispatcher($call));

        Assert::same($call->status?->code, StatusCode::InvalidArgument);
        Assert::same($call->status->message, 'Rejected.');
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function handlerMayFailTheCallItself(): void
    {
        $call = self::call('deny');

        $this->serve(new FakeGrpcDispatcher($call));

        Assert::same($call->status?->code, StatusCode::PermissionDenied);
    }

    public function failureIsReportedAndAnsweredInternal(): void
    {
        $call = self::call('crash');
        $next = self::call('next');
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher($call, $next));
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($reported, ['Failure at a private backend']);
        Assert::same($call->status?->code, StatusCode::Internal);
        Assert::same($call->status->message, 'Failure at a private backend');
        Assert::same($next->response, "\x0a\x04next");
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function failureDetailsAreHiddenInProduction(): void
    {
        $call = self::call('crash');

        $this->serve(new FakeGrpcDispatcher($call), ['APP_ENV' => 'production']);

        Assert::same($call->status?->code, StatusCode::Internal);
        Assert::same($call->status->message, 'Internal server error.');
    }

    public function unansweredCallIsFailed(): void
    {
        $call = self::call('forget');

        $this->serve(new FakeGrpcDispatcher($call));

        Assert::same($call->status?->code, StatusCode::Internal);
        Assert::same($call->status->message, 'The gRPC handler returned without answering `rapira.test.Echo/Ping`.');
    }

    public function failureAfterTheAnswerKeepsTheAnswer(): void
    {
        $call = self::call('answer-then-crash');
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher($call));
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($call->response, 'answered');
        Assert::null($call->status);
        Assert::same($reported, ['Failure after the answer']);
    }

    public function statusTheHostRefusesIsReplacedWithInternal(): void
    {
        $call = self::call('bad-details');
        $next = self::call('next');
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher($call, $next));
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e::class;
            },
        );

        $app->kernel->serve();

        Assert::same($reported, [\TypeError::class]);
        Assert::same($call->status?->code, StatusCode::Internal);
        Assert::same($call->status->message, 'A status detail must be an ErrorDetail.');
        Assert::same($next->response, "\x0a\x04next");
    }

    public function grpcExceptionAfterTheAnswerIsReported(): void
    {
        $call = self::call('answer-then-reject');
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher($call));
        $reported = [];
        $app->container->get(ExceptionHandler::class)->addReporter(
            static function (\Throwable $e) use (&$reported): void {
                $reported[] = $e->getMessage();
            },
        );

        $app->kernel->serve();

        Assert::same($call->response, 'answered');
        Assert::null($call->status);
        Assert::same($reported, ['Rejected after the answer.']);
    }

    public function failureThatEscapesStillFinalizesTheCall(): void
    {
        $call = new FakeServerStreamingCall(new \LogicException('The host binding broke.'));
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher($call));

        try {
            $app->kernel->serve();
            Assert::fail('The failure was swallowed.');
        } catch (\LogicException $e) {
            Assert::same($e->getMessage(), 'The host binding broke.');
        }

        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function streamingCallIsUnimplemented(): void
    {
        $call = new FakeServerStreamingCall();

        $app = $this->serve(new FakeGrpcDispatcher($call));

        Assert::same($call->status?->code, StatusCode::Unimplemented);
        Assert::same($call->status->message, 'Only unary gRPC calls are supported.');
        Assert::false($call->responded);
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function callCancelledWhileQueuedIsSkipped(): void
    {
        $call = self::call('first');
        $call->discard();
        $next = self::call('next');

        $app = $this->serve(new FakeGrpcDispatcher($call, $next));

        Assert::null($call->response);
        Assert::null($call->status);
        Assert::same($next->response, "\x0a\x04next");
        Assert::same($app->container->get(Finalizations::class)->count, 1);
    }

    public function callClosedByTheHostStillGetsFinalized(): void
    {
        $answered = self::call('first');
        $answered->discardOnWrite();
        $failed = self::call('crash');
        $failed->discardOnWrite();

        $app = $this->serve(new FakeGrpcDispatcher($answered, $failed));

        Assert::null($answered->response);
        Assert::null($failed->status);
        Assert::same($app->container->get(Finalizations::class)->count, 2);
    }

    public function callIsReleasedBeforeWaitingForMoreWork(): void
    {
        $call = self::call('crash');
        $reference = \WeakReference::create($call);
        $dispatcher = new FakeGrpcDispatcher($call);
        unset($call);

        $released = null;
        $dispatcher->beforeReceive = static function () use ($dispatcher, $reference, &$released): void {
            $dispatcher->receives === 2 and $released = $reference->get() === null;
        };

        $this->serve($dispatcher);

        Assert::true($released);
    }

    public function missingHandlerFailsTheWorkerAtItsStart(): void
    {
        $dispatcher = new FakeGrpcDispatcher(self::call('first'));
        $app = Application::boot(Mode::Dispatcher, $dispatcher, kernel: GrpcOnlyKernel::class);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(\sprintf(
            'To serve the Rapira `grpc` dispatcher, bind `%s` in the container.',
            UnaryCallHandlerInterface::class,
        ));

        try {
            $app->kernel->serve();
        } finally {
            Assert::same($dispatcher->receives, 0);
        }
    }

    /**
     * A call carrying `rapira.test.EchoMessage` with the given value.
     *
     * @param array<lowercase-string&non-empty-string, list<string>> $metadata
     */
    private static function call(string $value, array $metadata = []): FakeUnaryCall
    {
        return new FakeUnaryCall("\x0a" . \chr(\strlen($value)) . $value, metadata: $metadata);
    }

    /**
     * @param array<non-empty-string, string> $env
     */
    private function serve(FakeGrpcDispatcher $dispatcher, array $env = []): Application
    {
        $app = Application::boot(Mode::Dispatcher, $dispatcher, $env);
        $app->kernel->serve();

        return $app;
    }
}

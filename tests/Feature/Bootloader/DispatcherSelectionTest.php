<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Bootloader;

use Rapira\Dispatcher;
use Rapira\DispatcherInfo;
use Rapira\Grpc\GrpcDispatcher;
use Rapira\Http\HttpDispatcher;
use Rapira\Mode;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Rapira\Work;
use Spiral\Boot\Exception\BootException;
use Spiral\RapiraBridge\Bootloader\GrpcBootloader;
use Spiral\RapiraBridge\Bootloader\HttpBootloader;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;
use Spiral\RapiraBridge\Tests\App\Grpc\GrpcOnlyKernel;
use Spiral\RapiraBridge\Tests\App\HttpOnlyKernel;
use Spiral\RapiraBridge\Tests\App\Jobs\JobsDispatcher;
use Spiral\RapiraBridge\Tests\App\Jobs\JobsKernel;
use Spiral\RapiraBridge\Tests\App\RapiraOnlyKernel;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
use Spiral\RapiraBridge\Tests\Feature\Support\Grpc\FakeGrpcDispatcher;
use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

#[Test]
final class DispatcherSelectionTest
{
    #[AfterTest]
    public function resetRuntime(): void
    {
        FakeRuntime::reset();
    }

    public function exposesTheRuntimeToTheContainer(): void
    {
        $dispatcher = new FakeHttpDispatcher();

        $app = Application::boot(Mode::Dispatcher, $dispatcher);

        Assert::same($app->container->get(Mode::class), Mode::Dispatcher);
        Assert::same($app->container->get(Dispatcher::class), $dispatcher);
        Assert::same($app->container->get(HttpDispatcher::class), $dispatcher);
        Assert::same(
            $app->container->get(DispatcherRequestFactory::class),
            $app->container->get(DispatcherRequestFactory::class),
        );
    }

    public function classicModeIsLeftToOtherDispatchers(): void
    {
        $app = Application::boot(Mode::Classic);

        Expect::exception(BootException::class)->withMessage('Unable to locate active dispatcher.');

        $app->kernel->serve();
    }

    public function workerModeIsReported(): void
    {
        $app = Application::boot(Mode::Worker);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(
            'The Rapira worker mode is not supported by the Spiral bridge, set `mode = "dispatcher"` in the pool.',
        );

        $app->kernel->serve();
    }

    public function dispatcherOfAnotherPluginIsReported(): void
    {
        $app = Application::boot(Mode::Dispatcher, self::dispatcher('jobs'));

        Expect::exception(DispatcherNotFoundException::class)
            ->withMessage('The Rapira `jobs` dispatcher is not supported by the Spiral bridge.');

        $app->kernel->serve();
    }

    public function dispatcherAddedAfterTheBridgeIsReached(): void
    {
        JobsDispatcher::$served = false;
        $app = Application::boot(Mode::Dispatcher, self::dispatcher('jobs'), kernel: JobsKernel::class);

        $app->kernel->serve();

        Assert::true(JobsDispatcher::$served);
    }

    public function missingHttpBootloaderIsReported(): void
    {
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher(), kernel: RapiraOnlyKernel::class);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(\sprintf(
            'To serve the Rapira `http` dispatcher, add `%s` to the bootloaders of the application kernel.',
            HttpBootloader::class,
        ));

        $app->kernel->serve();
    }

    public function protocolBootloadersLoadTheRuntime(): void
    {
        foreach ([HttpOnlyKernel::class, GrpcOnlyKernel::class] as $kernel) {
            $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher(), kernel: $kernel);

            Assert::same($app->container->get(Mode::class), Mode::Dispatcher, $kernel);
        }
    }

    public function grpcDispatcherIsExposed(): void
    {
        $dispatcher = new FakeGrpcDispatcher();

        $app = Application::boot(Mode::Dispatcher, $dispatcher);

        Assert::same($app->container->get(GrpcDispatcher::class), $dispatcher);
    }

    public function missingGrpcBootloaderIsReported(): void
    {
        $app = Application::boot(Mode::Dispatcher, new FakeGrpcDispatcher(), kernel: RapiraOnlyKernel::class);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(\sprintf(
            'To serve the Rapira `grpc` dispatcher, add `%s` to the bootloaders of the application kernel.',
            GrpcBootloader::class,
        ));

        $app->kernel->serve();
    }

    public function grpcDispatcherIsRefusedForAnotherPlugin(): void
    {
        $app = Application::boot(Mode::Dispatcher, new FakeHttpDispatcher());

        try {
            $app->container->get(GrpcDispatcher::class);
            Assert::fail('The dispatcher of another plugin was accepted.');
        } catch (\Throwable $e) {
            while (!$e instanceof DispatcherNotFoundException && $e->getPrevious() !== null) {
                $e = $e->getPrevious();
            }

            Assert::instanceOf($e, DispatcherNotFoundException::class);
            Assert::same($e->getMessage(), 'The Rapira pool serves the `http` dispatcher, not `grpc`.');
        }
    }

    public function httpDispatcherIsRefusedForAnotherPlugin(): void
    {
        $app = Application::boot(Mode::Dispatcher, self::dispatcher('grpc'));

        try {
            $app->container->get(HttpDispatcher::class);
            Assert::fail('The dispatcher of another plugin was accepted.');
        } catch (\Throwable $e) {
            // The container wraps what a factory throws.
            while (!$e instanceof DispatcherNotFoundException && $e->getPrevious() !== null) {
                $e = $e->getPrevious();
            }

            Assert::instanceOf($e, DispatcherNotFoundException::class);
            Assert::same($e->getMessage(), 'The Rapira pool serves the `grpc` dispatcher, not `http`.');
        }
    }

    private static function dispatcher(string $name): Dispatcher
    {
        return new readonly class($name) implements Dispatcher {
            public function __construct(
                private string $name,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function tryReceive(): ?Work
            {
                return null;
            }

            public function receive(int $timeout = -1): Work
            {
                throw new \LogicException('Not supported by the fake.');
            }

            public function getInfo(): DispatcherInfo
            {
                throw new \LogicException('Not supported by the fake.');
            }
        };
    }
}

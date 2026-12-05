<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Bootloader;

use Rapira\Dispatcher;
use Rapira\DispatcherInfo;
use Rapira\Http\HttpDispatcher;
use Rapira\Mode;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Rapira\Work;
use Spiral\Boot\Exception\BootException;
use Spiral\RapiraBridge\Bootloader\HttpBootloader;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;
use Spiral\RapiraBridge\Tests\App\RapiraOnlyKernel;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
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

    public function nothingServesOutsideTheDispatcherMode(): void
    {
        $app = Application::boot(Mode::Worker);

        Expect::exception(BootException::class)->withMessage('Unable to locate active dispatcher.');

        $app->kernel->serve();
    }

    public function dispatcherOfAnotherPluginIsReported(): void
    {
        $app = Application::boot(Mode::Dispatcher, self::dispatcher('jobs'));

        Expect::exception(DispatcherNotFoundException::class)
            ->withMessage('The Rapira `jobs` dispatcher is not supported by the Spiral bridge.');

        $app->kernel->serve();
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

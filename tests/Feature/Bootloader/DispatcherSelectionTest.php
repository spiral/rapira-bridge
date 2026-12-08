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
use Spiral\RapiraBridge\Bootloader\Internal\FallbackDispatcher;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;
use Spiral\RapiraBridge\Http\Internal\SapiDispatcher;
use Spiral\RapiraBridge\Tests\App\Jobs\JobsDispatcher;
use Spiral\RapiraBridge\Tests\App\Jobs\JobsKernel;
use Spiral\RapiraBridge\Tests\App\RapiraOnlyKernel;
use Spiral\RapiraBridge\Tests\Feature\Support\Application;
use Testo\Assert;
use Testo\Data\DataSet;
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

    public function classicModeOutsideRapiraIsLeftToOtherDispatchers(): void
    {
        $app = Application::boot(Mode::Classic);

        Expect::exception(BootException::class)->withMessage('Unable to locate active dispatcher.');

        $app->kernel->serve();
    }

    #[DataSet([Mode::Classic, true, true], 'classic under Rapira')]
    #[DataSet([Mode::Classic, false, false], 'classic outside Rapira')]
    #[DataSet([Mode::Worker, true, true], 'worker')]
    #[DataSet([Mode::Dispatcher, true, false], 'dispatcher')]
    public function sapiDispatcherServesClassicAndWorkerModes(Mode $mode, bool $extension, bool $serves): void
    {
        Assert::same(SapiDispatcher::canServe($mode, $extension), $serves);
    }

    #[DataSet([Mode::Classic, true, true], 'classic under Rapira')]
    #[DataSet([Mode::Classic, false, false], 'classic outside Rapira')]
    #[DataSet([Mode::Worker, false, true], 'worker')]
    #[DataSet([Mode::Dispatcher, false, true], 'dispatcher')]
    public function fallbackTakesEveryRapiraProcess(Mode $mode, bool $extension, bool $serves): void
    {
        Assert::same(FallbackDispatcher::canServe($mode, $extension), $serves);
    }

    public function missingHttpBootloaderInClassicModeIsReported(): void
    {
        $app = Application::boot(Mode::Classic, kernel: RapiraOnlyKernel::class);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(\sprintf(
            'To serve the Rapira classic mode, add `%s` to the bootloaders of the application kernel.',
            HttpBootloader::class,
        ));

        // The kernel would not pick the fallback: outside Rapira the `rapira` extension is not loaded.
        $app->container->get(FallbackDispatcher::class)->serve();
    }

    public function missingHttpBootloaderInWorkerModeIsReported(): void
    {
        $app = Application::boot(Mode::Worker, kernel: RapiraOnlyKernel::class);

        Expect::exception(DispatcherNotFoundException::class)->withMessage(\sprintf(
            'To serve the Rapira worker mode, add `%s` to the bootloaders of the application kernel.',
            HttpBootloader::class,
        ));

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

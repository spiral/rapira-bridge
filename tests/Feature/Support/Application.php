<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Feature\Support;

use Rapira\Dispatcher;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Spiral\Boot\Environment;
use Spiral\Core\Container;
use Spiral\Framework\Kernel as SpiralKernel;
use Spiral\RapiraBridge\Http\Internal\Sapi;
use Spiral\RapiraBridge\Tests\App\Kernel;
use Spiral\RapiraBridge\Tests\App\Support\RecordingSapi;

/**
 * Boots a test application in-process against a {@see FakeRuntime}, the way the host would launch it.
 */
final readonly class Application
{
    private function __construct(
        public SpiralKernel $kernel,
        public Container $container,
        public RecordingSapi $sapi,
    ) {}

    /**
     * @param array<non-empty-string, string> $env
     * @param class-string<SpiralKernel> $kernel
     */
    public static function boot(
        Mode $mode,
        ?Dispatcher $dispatcher = null,
        array $env = [],
        string $kernel = Kernel::class,
    ): self {
        return self::bootIn(new FakeRuntime($mode, $dispatcher), $env, $kernel);
    }

    /**
     * @param array<non-empty-string, string> $env
     * @param class-string<SpiralKernel> $kernel
     */
    public static function bootIn(
        FakeRuntime $runtime,
        array $env = [],
        string $kernel = Kernel::class,
    ): self {
        $runtime->install();

        $root = \dirname(__DIR__, 2) . '/App';
        $container = new Container();
        $app = $kernel::create(
            directories: [
                'root' => $root,
                'app' => $root,
                'runtime' => \dirname(__DIR__, 3) . '/runtime/app/',
            ],
            handleErrors: false,
            container: $container,
        );
        $app->run(new Environment($env));

        // The CLI SAPI ignores the head and has sent it long before, with the output of the test run.
        $sapi = new RecordingSapi(echo: true, perResponse: true);
        $container->bindSingleton(Sapi::class, $sapi);

        return new self($app, $container, $sapi);
    }
}

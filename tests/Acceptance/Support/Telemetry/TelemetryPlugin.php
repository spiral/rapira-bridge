<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance\Support\Telemetry;

use Internal\Container\Container;
use Rapira\Sdk\Testing\Testo\RunRapiraPlugin;
use Testo\Common\EventListenerCollector;
use Testo\Common\Messenger;
use Testo\Common\PluginConfigurator;
use Testo\Event\TestSuite\TestSuiteFinished;
use Testo\Event\TestSuite\TestSuiteStarting;

/**
 * Starts a Trap that takes the spans the `rapira` hosts of the suite export, see `tests/App/rapira.toml`.
 *
 * Goes beside {@see RunRapiraPlugin}: the hosts it starts inherit the environment this plugin prepares.
 */
final readonly class TelemetryPlugin implements PluginConfigurator
{
    /** The `[otel] endpoint` of `tests/App/rapira.toml`. */
    public const TRAP_PORT = 18750;

    /**
     * @param non-empty-string $trapScript
     */
    public function __construct(
        private string $trapScript,
    ) {}

    #[\Override]
    public function configure(Container $container): void
    {
        $trap = new TrapProcess(
            $this->trapScript,
            self::TRAP_PORT,
            $container->get(Messenger::class)->channel('telemetry'),
        );
        $listeners = $container->get(EventListenerCollector::class);

        $listeners->addListener(TestSuiteStarting::class, static function () use ($trap): void {
            # The host batches for 5 s by default: a test would wait that long for each trace.
            \putenv('OTEL_BSP_SCHEDULE_DELAY=100');
            # A Trap already on the port is used as is: started beforehand, it saves its boot on every run.
            (new TrapClient(self::TRAP_PORT))->isReady() or $trap->start();
        });
        $listeners->addListener(TestSuiteFinished::class, static fn() => $trap->stop());
    }
}

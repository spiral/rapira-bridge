<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Jobs;

use Psr\Container\ContainerInterface;
use Rapira\Dispatcher;
use Rapira\Mode;
use Spiral\Boot\DispatcherInterface;

/**
 * A dispatcher of a Rapira plugin the bridge does not serve, as an application would add it.
 */
final class JobsDispatcher implements DispatcherInterface
{
    public static bool $served = false;

    public static function canServe(Mode $mode, ContainerInterface $container): bool
    {
        return $mode === Mode::Dispatcher && $container->get(Dispatcher::class)->name() === 'jobs';
    }

    public function serve(): void
    {
        self::$served = true;
    }
}

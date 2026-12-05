<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Jobs;

use Spiral\RapiraBridge\Bootloader\RapiraBootloader;

/**
 * Adds {@see JobsDispatcher} from a `bootstrapped` callback of a bootloader loaded after the bridge.
 */
final class JobsKernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        RapiraBootloader::class,
        JobsBootloader::class,
    ];
}

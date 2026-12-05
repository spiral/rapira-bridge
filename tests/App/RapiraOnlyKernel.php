<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App;

use Spiral\RapiraBridge\Bootloader\RapiraBootloader;

/**
 * An application that loads the bridge but none of its dispatchers.
 */
final class RapiraOnlyKernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        RapiraBootloader::class,
    ];
}

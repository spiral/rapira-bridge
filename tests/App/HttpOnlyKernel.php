<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App;

use Spiral\RapiraBridge\Bootloader\HttpBootloader;

/**
 * An application that loads the HTTP bootloader of the bridge and nothing else.
 */
final class HttpOnlyKernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        HttpBootloader::class,
    ];
}

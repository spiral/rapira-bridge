<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App;

use Spiral\Bootloader as Framework;
use Spiral\Nyholm\Bootloader\NyholmBootloader;
use Spiral\RapiraBridge\Bootloader as RapiraBridge;

/**
 * The application the feature tests boot in-process and the acceptance tests run under the `rapira` binary.
 */
final class Kernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        NyholmBootloader::class,
        Framework\Http\HttpBootloader::class,
        RapiraBridge\HttpBootloader::class,
        RapiraBridge\GrpcBootloader::class,
        AppBootloader::class,
    ];
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Grpc;

use Spiral\RapiraBridge\Bootloader\GrpcBootloader;

/**
 * An application that serves gRPC but binds no handler.
 */
final class GrpcOnlyKernel extends \Spiral\Framework\Kernel
{
    protected const LOAD = [
        GrpcBootloader::class,
    ];
}

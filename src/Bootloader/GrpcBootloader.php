<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Bootloader;

use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;
use Spiral\RapiraBridge\Grpc\Internal\Dispatcher;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;

/**
 * Serves unary gRPC calls in Rapira dispatcher mode through the application's
 * {@see UnaryCallHandlerInterface}.
 *
 * @api
 */
final class GrpcBootloader extends Bootloader
{
    #[\Override]
    public function defineDependencies(): array
    {
        return [
            RapiraBootloader::class,
        ];
    }

    public function boot(KernelInterface $kernel): void
    {
        /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
        $kernel->addDispatcher(Dispatcher::class);
    }
}

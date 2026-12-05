<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Bootloader;

use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;
use Spiral\Bootloader\Http\HttpBootloader as BaseHttpBootloader;
use Spiral\RapiraBridge\Http\Internal\Dispatcher;

/**
 * Serves the Spiral HTTP application in Rapira dispatcher mode.
 *
 * @api
 */
final class HttpBootloader extends Bootloader
{
    #[\Override]
    public function defineDependencies(): array
    {
        return [
            RapiraBootloader::class,
            BaseHttpBootloader::class,
        ];
    }

    #[\Override]
    public function defineSingletons(): array
    {
        return [
            DispatcherRequestFactory::class => static fn(
                ServerRequestFactoryInterface $requests,
                UploadedFileFactoryInterface $uploads,
                StreamFactoryInterface $streams,
            ): DispatcherRequestFactory => new DispatcherRequestFactory($requests, $uploads, $streams),
        ];
    }

    public function boot(KernelInterface $kernel): void
    {
        /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
        $kernel->addDispatcher(Dispatcher::class);
    }
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Bootloader;

use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Rapira\Sdk\Http\DispatcherRequestFactory;
use Rapira\Sdk\Http\SapiRequestFactory;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;
use Spiral\Bootloader\Http\HttpBootloader as BaseHttpBootloader;
use Spiral\Http\Config\HttpConfig;
use Spiral\RapiraBridge\Http\Internal\BufferSize;
use Spiral\RapiraBridge\Http\Internal\Dispatcher;
use Spiral\RapiraBridge\Http\Internal\NativeSapi;
use Spiral\RapiraBridge\Http\Internal\Sapi;
use Spiral\RapiraBridge\Http\Internal\SapiDispatcher;
use Spiral\RapiraBridge\Http\Internal\SapiEmitter;

/**
 * Serves the Spiral HTTP application in every Rapira mode: classic, worker and dispatcher.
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
            SapiRequestFactory::class => static fn(
                ServerRequestFactoryInterface $requests,
                UriFactoryInterface $uris,
                UploadedFileFactoryInterface $uploads,
                StreamFactoryInterface $streams,
            ): SapiRequestFactory => new SapiRequestFactory($requests, $uris, $uploads, $streams),
            Sapi::class => NativeSapi::class,
            SapiEmitter::class => static fn(HttpConfig $config, Sapi $sapi): SapiEmitter => new SapiEmitter(
                BufferSize::from($config, SapiEmitter::DEFAULT_BUFFER_SIZE),
                $sapi,
            ),
        ];
    }

    public function boot(KernelInterface $kernel): void
    {
        /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
        $kernel->addDispatcher(Dispatcher::class);
        /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
        $kernel->addDispatcher(SapiDispatcher::class);
    }
}

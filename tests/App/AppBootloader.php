<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App;

use Psr\Http\Server\RequestHandlerInterface;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\FinalizerInterface;
use Spiral\RapiraBridge\Grpc\UnaryCallHandlerInterface;
use Spiral\RapiraBridge\Tests\App\Grpc\EchoHandler;
use Spiral\RapiraBridge\Tests\App\Support\Finalizations;

final class AppBootloader extends Bootloader
{
    #[\Override]
    public function defineSingletons(): array
    {
        return [
            RequestHandlerInterface::class => Endpoints::class,
            UnaryCallHandlerInterface::class => EchoHandler::class,
            Finalizations::class => Finalizations::class,
        ];
    }

    public function boot(FinalizerInterface $finalizer, Finalizations $finalizations): void
    {
        $finalizer->addFinalizer(static function (bool $terminate) use ($finalizations): void {
            $terminate or ++$finalizations->count;
        });
    }
}

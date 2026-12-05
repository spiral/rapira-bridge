<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Bootloader;

use Rapira\Dispatcher;
use Rapira\Http\HttpDispatcher;
use Rapira\Mode;
use Spiral\Boot\AbstractKernel;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;
use Spiral\RapiraBridge\Bootloader\Internal\FallbackDispatcher;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;

use function Rapira\get_dispatcher;
use function Rapira\get_mode;

/**
 * Exposes the Rapira runtime to the container: the {@see Mode} the host launched the process in and, in
 * {@see Mode::Dispatcher}, the dispatcher of the pool.
 *
 * @api
 */
final class RapiraBootloader extends Bootloader
{
    #[\Override]
    public function defineSingletons(): array
    {
        return [
            Mode::class => static fn(): Mode => get_mode(),
            Dispatcher::class => static fn(): Dispatcher => get_dispatcher(),
            HttpDispatcher::class => static function (Dispatcher $dispatcher): HttpDispatcher {
                return $dispatcher instanceof HttpDispatcher ? $dispatcher : throw new DispatcherNotFoundException(
                    \sprintf('The Rapira pool serves the `%s` dispatcher, not `http`.', $dispatcher->name()),
                );
            },
        ];
    }

    public function init(AbstractKernel $kernel): void
    {
        // The fallback claims every dispatcher-mode process, so it must be the last dispatcher the kernel asks.
        // A callback added from a `bootstrapped` callback runs after all the others, including those that
        // bootloaders loaded later register to add their own dispatchers.
        $kernel->bootstrapped(static function (AbstractKernel $kernel): void {
            $kernel->bootstrapped(static function (KernelInterface $kernel): void {
                /** @psalm-suppress InvalidArgument KernelInterface lacks the class-name form the kernel accepts */
                $kernel->addDispatcher(FallbackDispatcher::class);
            });
        });
    }
}

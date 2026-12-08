<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Bootloader\Internal;

use Psr\Container\ContainerInterface;
use Rapira\Dispatcher;
use Rapira\Mode;
use Spiral\Boot\DispatcherInterface;
use Spiral\RapiraBridge\Bootloader\HttpBootloader;
use Spiral\RapiraBridge\Exception\DispatcherNotFoundException;

/**
 * Answers a Rapira process no other dispatcher took, with a hint instead of the kernel's generic
 * "Unable to locate active dispatcher".
 *
 * {@see Mode::Classic} is left alone: it is a plain SAPI request, and also what a process outside Rapira reports.
 *
 * @internal
 */
final readonly class FallbackDispatcher implements DispatcherInterface
{
    private const BOOTLOADER_ERROR = 'To serve the Rapira `%s` dispatcher, add `%s` to the bootloaders of the application kernel.';
    private const UNSUPPORTED_ERROR = 'The Rapira `%s` dispatcher is not supported by the Spiral bridge.';
    private const WORKER_ERROR = 'To serve the Rapira worker mode, add `%s` to the bootloaders of the application kernel.';

    /**
     * @var array<non-empty-string, class-string> Bootloaders by the name of the dispatcher they serve.
     */
    private const BOOTLOADERS = [
        'http' => HttpBootloader::class,
    ];

    public function __construct(
        private Mode $mode,
        private ContainerInterface $container,
    ) {}

    public static function canServe(Mode $mode): bool
    {
        return $mode !== Mode::Classic;
    }

    /**
     * @throws DispatcherNotFoundException
     */
    #[\Override]
    public function serve(): never
    {
        // The worker mode serves only HTTP requests.
        $this->mode === Mode::Worker and throw new DispatcherNotFoundException(
            \sprintf(self::WORKER_ERROR, HttpBootloader::class),
        );

        /** @var Dispatcher $dispatcher */
        $dispatcher = $this->container->get(Dispatcher::class);
        $name = $dispatcher->name();

        throw new DispatcherNotFoundException(
            isset(self::BOOTLOADERS[$name])
                ? \sprintf(self::BOOTLOADER_ERROR, $name, self::BOOTLOADERS[$name])
                : \sprintf(self::UNSUPPORTED_ERROR, $name),
        );
    }
}

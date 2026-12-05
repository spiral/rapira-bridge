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
 * Answers a Rapira dispatcher no bridge dispatcher took, with a hint instead of the kernel's generic
 * "Unable to locate active dispatcher".
 *
 * @internal
 */
final readonly class FallbackDispatcher implements DispatcherInterface
{
    private const BOOTLOADER_ERROR = 'To serve the Rapira `%s` dispatcher, add `%s` to the bootloaders of the application kernel.';
    private const UNSUPPORTED_ERROR = 'The Rapira `%s` dispatcher is not supported by the Spiral bridge.';

    /**
     * @var array<non-empty-string, class-string> Bootloaders by the name of the dispatcher they serve.
     */
    private const BOOTLOADERS = [
        'http' => HttpBootloader::class,
    ];

    public function __construct(
        private ContainerInterface $container,
    ) {}

    public static function canServe(Mode $mode): bool
    {
        return $mode === Mode::Dispatcher;
    }

    /**
     * @throws DispatcherNotFoundException
     */
    #[\Override]
    public function serve(): never
    {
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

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
 * {@see Mode::Classic} is taken only under Rapira: a process outside it reports the classic mode too, and belongs
 * to other dispatchers.
 *
 * @internal
 */
final readonly class FallbackDispatcher implements DispatcherInterface
{
    private const BOOTLOADER_ERROR = 'To serve the Rapira `%s` dispatcher, add `%s` to the bootloaders of the application kernel.';
    private const UNSUPPORTED_ERROR = 'The Rapira `%s` dispatcher is not supported by the Spiral bridge.';
    private const SAPI_ERROR = 'To serve the Rapira %s mode, add `%s` to the bootloaders of the application kernel.';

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

    /**
     * @param bool|null $extension Whether the Rapira extension is loaded; detected when null.
     */
    public static function canServe(Mode $mode, ?bool $extension = null): bool
    {
        return $mode !== Mode::Classic || ($extension ?? \extension_loaded('rapira'));
    }

    /**
     * @throws DispatcherNotFoundException
     */
    #[\Override]
    public function serve(): never
    {
        // The classic and worker modes serve only HTTP requests.
        $this->mode === Mode::Dispatcher or throw new DispatcherNotFoundException(
            \sprintf(self::SAPI_ERROR, \strtolower($this->mode->name), HttpBootloader::class),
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

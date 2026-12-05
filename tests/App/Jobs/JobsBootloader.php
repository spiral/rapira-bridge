<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Jobs;

use Spiral\Boot\AbstractKernel;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Boot\KernelInterface;

final class JobsBootloader extends Bootloader
{
    public function init(AbstractKernel $kernel): void
    {
        $kernel->bootstrapped(static function (KernelInterface $kernel): void {
            $kernel->addDispatcher(JobsDispatcher::class);
        });
    }
}

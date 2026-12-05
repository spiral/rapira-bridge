<?php

declare(strict_types=1);

use Spiral\RapiraBridge\Tests\App\Kernel;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

Kernel::create(
    directories: [
        'root' => __DIR__,
        'app' => __DIR__,
        'runtime' => \dirname(__DIR__, 2) . '/runtime/app/',
    ],
)->run()?->serve();

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\App\Support;

/**
 * Counts the per-request finalizations, the ones that do not terminate the application.
 */
final class Finalizations
{
    public int $count = 0;
}

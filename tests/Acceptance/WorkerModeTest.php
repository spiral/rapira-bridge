<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Spiral\RapiraBridge\Tests\Acceptance\Support\SapiModeTests;
use Testo\Filter\Group;
use Testo\Test;

/**
 * Real HTTP requests against `tests/App` served by the `rapira` binary in worker mode.
 */
#[Test]
#[Group('acceptance')]
#[RunRapira(mode: Mode::Worker, address: self::ADDRESS, readyTimeout: 15.0)]
final class WorkerModeTest
{
    use SapiModeTests;

    private const ADDRESS = '127.0.0.1:8092';
    private const MODE = 'Worker';
}

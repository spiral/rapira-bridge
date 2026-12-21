<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Spiral\RapiraBridge\Tests\Acceptance\Support\SapiModeTests;
use Spiral\RapiraBridge\Tests\Acceptance\Support\TracingTests;
use Testo\Filter\Group;
use Testo\Test;

/**
 * Real HTTP requests against `tests/App` served by the `rapira` binary in classic mode, which boots the
 * application for every request.
 */
#[Test]
#[Group('acceptance')]
#[RunRapira(mode: Mode::Classic, address: self::ADDRESS, readyTimeout: 15.0)]
final class ClassicModeTest
{
    use SapiModeTests;
    use TracingTests;

    private const ADDRESS = '127.0.0.1:8093';
    private const MODE = 'Classic';
}

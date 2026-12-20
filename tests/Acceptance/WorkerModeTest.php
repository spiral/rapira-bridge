<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance;

use Rapira\Sdk\Common\Mode;
use Rapira\Sdk\Testing\Testo\Attribute\RunRapira;
use Spiral\RapiraBridge\Tests\Acceptance\Support\Http;
use Spiral\RapiraBridge\Tests\Acceptance\Support\SapiModeTests;
use Spiral\RapiraBridge\Tests\Acceptance\Support\TracingTests;
use Testo\Assert;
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
    use TracingTests;

    private const ADDRESS = '127.0.0.1:8092';
    private const MODE = 'Worker';

    public function untypedResponseLeavesTheDefaultTypeToTheNextRequest(): void
    {
        // The worker serves both: the first clears `default_mimetype`, the second has PHP type its head.
        Http::request('GET', self::url('/untyped'));
        $response = Http::request('GET', self::url('/printed'));

        Assert::string($response->body)->startsWith('printed');
        Assert::same($response->header('content-type'), 'text/html; charset=UTF-8');
    }
}

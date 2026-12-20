<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Acceptance;

use Spiral\RapiraBridge\Tests\Acceptance\Support\SapiModeTests;
use Testo\Filter\Group;
use Testo\Lifecycle\AfterClass;
use Testo\Lifecycle\BeforeClass;
use Testo\Test;

/**
 * Real HTTP requests against `tests/App` served by `php -S`: outside Rapira the runtime reports the classic mode,
 * and the bridge serves any web SAPI the same way.
 */
#[Test]
#[Group('acceptance')]
final class BuiltinServerTest
{
    use SapiModeTests;

    private const ADDRESS = '127.0.0.1:8094';
    private const MODE = 'Classic';

    /** @var resource|null */
    private static $server = null;

    #[BeforeClass]
    public static function startServer(): void
    {
        $server = \proc_open(
            [\PHP_BINARY, '-S', self::ADDRESS, 'worker.php'],
            [['pipe', 'r'], ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
            \dirname(__DIR__) . '/App',
        );
        \is_resource($server) or throw new \RuntimeException('Unable to start `php -S`.');
        self::$server = $server;

        $deadline = \microtime(true) + 10.0;
        while (($socket = @\fsockopen('127.0.0.1', 8094, timeout: 0.2)) === false) {
            \microtime(true) < $deadline or throw new \RuntimeException('`php -S` is not listening.');
            \usleep(100_000);
        }
        \fclose($socket);
    }

    #[AfterClass]
    public static function stopServer(): void
    {
        self::$server === null or \proc_terminate(self::$server);
        self::$server = null;
    }
}

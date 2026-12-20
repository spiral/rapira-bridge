<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Tests\Unit\Http;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * Runs in a child process: closing buffers here would close the ones of the test runner, and a buffer that
 * cannot be removed stays open until the process ends.
 */
#[Test]
final class NativeSapiTest
{
    private const SCRIPT = <<<'PHP'
        <?php
        require $argv[1];
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        foreach (explode(',', $argv[2]) as $removable) {
            ob_start(null, 0, $removable === '1'
                ? PHP_OUTPUT_HANDLER_STDFLAGS
                : PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);
            echo 'x';
        }
        (new Spiral\RapiraBridge\Http\Internal\NativeSapi())->closeBuffers();
        fwrite(STDERR, (string) ob_get_level());
        PHP;

    /**
     * @param string $stack Whether each buffer is removable, bottom up.
     */
    #[DataSet(['1,1,1', 0], 'all removable')]
    #[DataSet(['1,0,1,1', 2], 'stops at a non-removable one')]
    #[DataSet(['1,1,0', 3], 'non-removable on top')]
    public function closesTheBuffersDownToTheFirstNonRemovableOne(string $stack, int $level): void
    {
        [$exitCode, $stdout, $stderr] = self::run($stack);

        // A notice would have been thrown and failed the process.
        Assert::same($exitCode, 0);
        Assert::same($stderr, (string) $level);
        // What the closed buffers held is dropped; the ones left open send theirs when the process ends.
        Assert::same($stdout, \str_repeat('x', $level));
    }

    /**
     * @return array{int, string, string}
     */
    private static function run(string $stack): array
    {
        $script = \tempnam(\sys_get_temp_dir(), 'sapi');
        \file_put_contents($script, self::SCRIPT);
        try {
            $process = \proc_open(
                [\PHP_BINARY, $script, \dirname(__DIR__, 3) . '/vendor/autoload.php', $stack],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            $stdout = (string) \stream_get_contents($pipes[1]);
            $stderr = (string) \stream_get_contents($pipes[2]);
            return [\proc_close($process), $stdout, $stderr];
        } finally {
            \unlink($script);
        }
    }
}

<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

/**
 * The SAPI of the running process.
 *
 * @internal
 */
final class NativeSapi implements Sapi
{
    #[\Override]
    public function status(int $code): void
    {
        \http_response_code($code);
    }

    #[\Override]
    public function header(string $line, bool $replace): void
    {
        \header($line, $replace);
    }

    #[\Override]
    public function clearHeaders(): void
    {
        \header_remove();
    }

    #[\Override]
    public function headersSent(): bool
    {
        return \headers_sent();
    }

    #[\Override]
    public function write(string $chunk): void
    {
        /** @psalm-suppress ForbiddenCode The SAPI takes the body as output. */
        echo $chunk;
        \flush();
    }
}

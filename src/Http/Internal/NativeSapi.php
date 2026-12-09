<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

/**
 * The SAPI of the running process.
 *
 * @internal
 */
final readonly class NativeSapi implements Sapi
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
    public function closeBuffers(): void
    {
        // The count is fixed up front: a buffer opened without the removable flag never closes, and a loop
        // waiting for the level to drop would never end.
        for ($count = \ob_get_level(); $count > 0; --$count) {
            \ob_end_flush();
        }
    }

    #[\Override]
    public function write(string $chunk): void
    {
        /** @psalm-suppress ForbiddenCode The SAPI takes the body as output. */
        echo $chunk;
        \flush();
    }

    #[\Override]
    public function finishRequest(): void
    {
        // Outside Rapira the first does nothing: PHP-FPM is asked the same.
        \rapira_finish_request() or (\function_exists('fastcgi_finish_request') && \fastcgi_finish_request());
    }
}

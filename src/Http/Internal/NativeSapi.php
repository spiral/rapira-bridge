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
    public function dropDefaultType(): void
    {
        \ini_set('default_mimetype', '');
    }

    #[\Override]
    public function restoreDefaultType(): void
    {
        \ini_restore('default_mimetype');
    }

    #[\Override]
    public function headersSent(): bool
    {
        return \headers_sent();
    }

    #[\Override]
    public function closeBuffers(): void
    {
        // Closing stops at the first buffer opened without the removable flag: `ob_end_clean()` on it only raises
        // a notice, and the buffers under it cannot be reached.
        /** @var list<array{flags: int, ...}> $buffers */
        $buffers = \ob_get_status(true);
        for ($i = \count($buffers) - 1; $i >= 0; --$i) {
            if (($buffers[$i]['flags'] & \PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                return;
            }

            \ob_end_clean();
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

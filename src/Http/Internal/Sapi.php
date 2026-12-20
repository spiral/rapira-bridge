<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

/**
 * The SAPI calls {@see SapiEmitter} answers through. The CLI SAPI ignores them, so a test sees the response only
 * through a double of its own.
 *
 * @internal
 */
interface Sapi
{
    /**
     * Sets the status; {@see \http_response_code()}.
     */
    public function status(int $code): void;

    /**
     * Sets a header line; {@see \header()}.
     */
    public function header(string $line, bool $replace): void;

    /**
     * Removes the headers set so far; {@see \header_remove()}.
     */
    public function clearHeaders(): void;

    /**
     * Keeps PHP from adding its `default_mimetype` to a response that names no type. Neither `header_remove()`
     * nor an empty header drops it.
     */
    public function dropDefaultType(): void;

    /**
     * Restores `default_mimetype` for the next request of the process.
     */
    public function restoreDefaultType(): void;

    /**
     * Whether the head went out, so the status and headers can no longer change; {@see \headers_sent()}.
     */
    public function headersSent(): bool;

    /**
     * Closes the open output buffers, dropping what they hold, so the body goes to the SAPI unbuffered and alone.
     */
    public function closeBuffers(): void;

    /**
     * Sends a piece of the body to the client now.
     */
    public function write(string $chunk): void;

    /**
     * Sends the response to the client and closes the connection; {@see \rapira_finish_request()} and
     * {@see \fastcgi_finish_request()}. A SAPI with neither sends it once the process ends the request.
     */
    public function finishRequest(): void;
}

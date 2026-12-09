<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

use Spiral\Http\Config\HttpConfig;

/**
 * @internal
 */
final class BufferSize
{
    /**
     * The `chunkSize` of the HTTP config, or $default when it is unset or zero.
     *
     * @param positive-int $default
     *
     * @return positive-int
     */
    public static function from(HttpConfig $config, int $default): int
    {
        $size = $config->getChunkSize();

        return $size !== null && $size > 0 ? $size : $default;
    }
}

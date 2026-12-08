<?php

declare(strict_types=1);

namespace Spiral\RapiraBridge\Http\Internal;

/**
 * @internal
 */
final class OutputBuffers
{
    /**
     * Closes the buffers above $level without running their handlers, and returns what they held.
     *
     * Flushing a buffer runs its handler, which may set headers, as `ob_gzhandler` sets `Content-Encoding`.
     * The count is fixed up front: a buffer opened without the removable flag never closes, and a loop
     * waiting for the level to drop would never end.
     */
    public static function close(int $level): string
    {
        $output = '';
        for ($count = \ob_get_level() - $level; $count > 0; --$count) {
            $output = (string) \ob_get_contents() . $output;
            \ob_end_clean();
        }

        return $output;
    }
}

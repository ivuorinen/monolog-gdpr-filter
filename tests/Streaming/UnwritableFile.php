<?php

declare(strict_types=1);

namespace Tests\Streaming;

use AllowDynamicProperties;

/**
 * Stream wrapper for a file with content that cannot be replaced.
 *
 * Paths that end in "full" can be opened, but not written. All others cannot be opened. File
 * permissions do not work for this, because they do not apply to root in a container.
 *
 * PHP adds the property $context.
 */
#[AllowDynamicProperties]
final class UnwritableFile
{
    /**
     * PHP calls the stream functions by their fixed names.
     *
     * @param array<mixed> $arguments
     */
    public function __call(string $function, array $arguments): mixed
    {
        return match ($function) {
            'url_stat' => ['mode' => 0o100666, 'size' => 1],
            'stream_open' => str_ends_with((string) $arguments[0], 'full'),
            'stream_write' => 0,
            default => false,
        };
    }
}

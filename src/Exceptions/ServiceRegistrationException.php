<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Exceptions;

use Throwable;

/**
 * Exception thrown when Laravel service registration fails.
 *
 * This exception is thrown when:
 * - Service provider fails to register GDPR processor
 * - Configuration publishing fails
 * - Logging channel registration fails
 * - Artisan command registration fails
 * - Service binding or resolution fails
 *
 * @api
 */
class ServiceRegistrationException extends GdprProcessorException
{
    /**
     * Create an exception for channel registration failure.
     *
     * @param string $channelName The channel that failed to register
     * @param string $reason The reason for failure
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function forChannel(
        string $channelName,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf(
            "Failed to register GDPR processor with channel '%s': %s",
            $channelName,
            $reason
        );

        return self::withContext($message, [
            'channel_name' => $channelName,
            'reason' => $reason,
            'category' => 'channel_registration',
        ], 0, $previous);
    }
}

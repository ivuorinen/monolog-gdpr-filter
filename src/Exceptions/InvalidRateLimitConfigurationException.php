<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Exceptions;

use Throwable;

/**
 * Exception thrown when rate limiter configuration is invalid.
 *
 * This exception is thrown when:
 * - Maximum requests value is invalid
 * - Time window value is invalid
 *
 * @api
 */
class InvalidRateLimitConfigurationException extends GdprProcessorException
{
    /**
     * Create an exception for an invalid maximum requests value.
     *
     * @param int|float|string $value The invalid value
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function invalidMaxRequests(
        int|float|string $value,
        ?Throwable $previous = null
    ): static {
        $message = sprintf('Maximum requests must be a positive integer, got: %s', $value);

        return self::withContext($message, [
            'parameter' => 'max_requests',
            'value' => $value,
        ], 0, $previous);
    }

    /**
     * Create an exception for an invalid time window value.
     *
     * @param int|float|string $value The invalid value
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function invalidTimeWindow(
        int|float|string $value,
        ?Throwable $previous = null
    ): static {
        $message = sprintf(
            'Time window must be a positive integer representing seconds, got: %s',
            $value
        );

        return self::withContext($message, [
            'parameter' => 'time_window',
            'value' => $value,
        ], 0, $previous);
    }

    /**
     * Create an exception for a generic parameter validation failure.
     *
     * @param string $parameter The parameter name
     * @param mixed $value The invalid value
     * @param string $reason The reason why the value is invalid
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function forParameter(
        string $parameter,
        mixed $value,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf("Invalid rate limit parameter '%s': %s", $parameter, $reason);

        return self::withContext($message, [
            'parameter' => $parameter,
            'value' => $value,
            'reason' => $reason,
        ], 0, $previous);
    }
}

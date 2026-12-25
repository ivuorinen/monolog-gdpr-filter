<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Exceptions;

use Throwable;

/**
 * Exception thrown when pattern validation fails.
 *
 * This exception is thrown when:
 * - Regex patterns are invalid or malformed
 * - Pattern security validation fails
 * - Pattern syntax is incorrect
 * - Pattern validation methods encounter errors
 *
 * @api
 */
class PatternValidationException extends GdprProcessorException
{
    /**
     * Create an exception for multiple pattern validation failures.
     *
     * @param array<string, string> $failedPatterns Array of pattern => error reason
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function forMultiplePatterns(
        array $failedPatterns,
        ?Throwable $previous = null
    ): static {
        $count = count($failedPatterns);
        $message = sprintf("Pattern validation failed for %d pattern(s)", $count);

        return self::withContext($message, [
            'failed_patterns' => $failedPatterns,
            'failure_count' => $count,
        ], 0, $previous);
    }
}

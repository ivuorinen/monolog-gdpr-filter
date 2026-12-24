<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Closure;

/**
 * Rate-limited wrapper for audit logging to prevent log flooding.
 *
 * This class wraps any audit logger callable and applies rate limiting
 * to prevent overwhelming the audit system with too many log entries.
 *
 * @api
 */
class RateLimitedAuditLogger
{
    private readonly Closure $auditLogger;

    private readonly RateLimiter $rateLimiter;

    /**
     * Limits the warnings about dropped entries to one per minute and operation type.
     */
    private readonly RateLimiter $warningRateLimiter;

    /**
     * @param callable(string,mixed,mixed):void $auditLogger The underlying audit logger
     * @param int $maxRequestsPerMinute Maximum audit log entries per minute (default: 100)
     * @param int $windowSeconds Time window for rate limiting in seconds (default: 60)
     */
    public function __construct(
        callable $auditLogger,
        int $maxRequestsPerMinute = 100,
        int $windowSeconds = 60
    ) {
        $this->auditLogger = $auditLogger(...);
        $this->rateLimiter = new RateLimiter($maxRequestsPerMinute, $windowSeconds);
        $this->warningRateLimiter = new RateLimiter(1, 60);
    }

    /**
     * Log an audit entry if rate limiting allows it.
     *
     * @param string $path The path or operation being audited
     * @param mixed $original The original value
     * @param mixed $masked The masked value
     */
    public function __invoke(string $path, mixed $original, mixed $masked): void
    {
        // Use a combination of path and operation type as the rate limiting key
        $key = $this->generateRateLimitKey($path);

        if ($this->rateLimiter->isAllowed($key)) {
            // Forward everything: StructuredAuditLogger adds its context as a fourth argument
            ($this->auditLogger)(...func_get_args());
        } else {
            // Rate limit exceeded - optionally log a rate limit warning
            $this->logRateLimitExceeded($path, $key);
        }
    }

    /**
     * Check whether an entry for this path would be logged now. Asking does not use the budget.
     */
    public function isOperationAllowed(string $path): bool
    {
        return $this->rateLimiter->getRemainingRequests($this->generateRateLimitKey($path)) > 0;
    }

    /**
     * Get rate limiting statistics for all active operation types.
     *
     * @return int[][]
     *
     * @psalm-return array{
     *     'audit:general_operations'?: array{
     *         current_requests: int<1, max>,
     *         remaining_requests: int<0, max>,
     *         time_until_reset: int<0, max>
     *     },
     *     'audit:error_operations'?: array{
     *         current_requests: int<1, max>,
     *         remaining_requests: int<0, max>,
     *         time_until_reset: int<0, max>
     *     },
     *     'audit:regex_operations'?: array{
     *         current_requests: int<1, max>,
     *         remaining_requests: int<0, max>,
     *         time_until_reset: int<0, max>
     *     },
     *     'audit:conditional_operations'?: array{
     *         current_requests: int<1, max>,
     *         remaining_requests: int<0, max>,
     *         time_until_reset: int<0, max>
     *     },
     *     'audit:json_operations'?: array{
     *         current_requests: int<1, max>,
     *         remaining_requests: int<0, max>,
     *         time_until_reset: int<0, max>
     *     }
     * }
     */
    public function getRateLimitStats(): array
    {
        // Get all possible operation types based on the classification logic
        $operationTypes = [
            'audit:json_operations',
            'audit:conditional_operations',
            'audit:regex_operations',
            'audit:error_operations',
            'audit:general_operations'
        ];

        $stats = [];
        foreach ($operationTypes as $type) {
            $typeStats = $this->rateLimiter->getStats($type);
            // Only include operation types that have been used
            if ($typeStats['current_requests'] > 0) {
                $stats[$type] = $typeStats;
            }
        }

        return $stats;
    }

    /**
     * Clear all rate limiting data.
     */
    public function clearRateLimitData(): void
    {
        RateLimiter::clearAll();
    }

    /**
     * Generate a rate limiting key based on the audit operation.
     *
     * This allows different types of operations to have separate rate limits.
     */
    private function generateRateLimitKey(string $path): string
    {
        // Group similar operations together to prevent flooding of specific operation types
        $operationType = $this->getOperationType($path);

        // Use operation type as the primary key for rate limiting
        return 'audit:' . $operationType;
    }

    /**
     * Determine the operation type from the path.
     */
    private function getOperationType(string $path): string
    {
        // Group different operations into categories for rate limiting
        return match (true) {
            str_contains($path, 'json_') => 'json_operations',
            str_contains($path, 'conditional_') => 'conditional_operations',
            str_contains($path, 'regex_') => 'regex_operations',
            str_contains($path, 'preg_replace_') => 'regex_operations',
            str_contains($path, 'error') => 'error_operations',
            default => 'general_operations'
        };
    }

    /**
     * Log when rate limiting is exceeded (with its own rate limiting to prevent spam).
     */
    private function logRateLimitExceeded(string $path, string $key): void
    {
        $warningKey = 'warning:' . $key;

        // Only log rate limit warnings once per minute per operation type to prevent warning spam
        if ($this->warningRateLimiter->isAllowed($warningKey)) {
            $statsJson = json_encode($this->rateLimiter->getStats($key));
            ($this->auditLogger)(
                'rate_limit_exceeded',
                $path,
                sprintf(
                    'Audit logging rate limit exceeded for operation type: %s. Stats: %s',
                    $key,
                    $statsJson !== false ? $statsJson : 'N/A'
                )
            );
        }
    }

    /**
     * Create a factory method for common configurations.
     *
     * @psalm-param callable(string, mixed, mixed):void $auditLogger
     */
    public static function create(
        callable $auditLogger,
        string $profile = 'default'
    ): self {
        return match ($profile) {
            'strict' => new self($auditLogger, 50, 60),    // 50 per minute
            'relaxed' => new self($auditLogger, 200, 60),  // 200 per minute
            'testing' => new self($auditLogger, 1000, 60), // 1000 per minute for testing
            default => new self($auditLogger, 100, 60),    // 100 per minute (default)
        };
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRateLimitConfigurationException;
use SplQueue;

/**
 * Simple rate limiter to prevent audit log flooding.
 *
 * Uses a sliding window approach with memory-based storage.
 * For production use, consider implementing persistent storage.
 *
 * Every instance counts on its own. The history of a key is kept until the key is used again, so
 * use a fixed set of keys, like the operation types of RateLimitedAuditLogger.
 *
 * @api
 */
class RateLimiter
{
    /**
     * Request timestamps per key, oldest first.
     *
     * This used to be static, so limiters with different limits and windows spent each other's
     * budget.
     *
     * @var array<string, SplQueue<int>>
     */
    private array $requests = [];

    /**
     * @param int $maxRequests Maximum number of requests allowed
     * @param int $windowSeconds Time window in seconds
     *
     * @throws InvalidRateLimitConfigurationException When parameters are invalid
     */
    public function __construct(
        private readonly int $maxRequests,
        private readonly int $windowSeconds
    ) {
        // Validate maxRequests
        if ($this->maxRequests <= 0) {
            throw InvalidRateLimitConfigurationException::invalidMaxRequests($this->maxRequests);
        }

        if ($this->maxRequests > 1000000) {
            throw InvalidRateLimitConfigurationException::forParameter(
                'max_requests',
                $this->maxRequests,
                'Cannot exceed 1,000,000 for memory safety'
            );
        }

        // Validate windowSeconds
        if ($this->windowSeconds <= 0) {
            throw InvalidRateLimitConfigurationException::invalidTimeWindow($this->windowSeconds);
        }

        if ($this->windowSeconds > 86400) { // 24 hours max
            throw InvalidRateLimitConfigurationException::forParameter(
                'window_seconds',
                $this->windowSeconds,
                'Cannot exceed 86,400 (24 hours) for practical reasons'
            );
        }
    }

    /**
     * Check if a request is allowed for the given key.
     */
    public function isAllowed(string $key): bool
    {
        $now = time();
        $this->dropExpired($key, $now);

        if (count($this->requests[$key] ?? []) >= $this->maxRequests) {
            return false;
        }

        $this->requests[$key] ??= new SplQueue();
        $this->requests[$key]->enqueue($now);

        return true;
    }

    /**
     * Remove the timestamps of one key that have left the window.
     *
     * The oldest timestamp is always in front, so nothing behind the first valid one has to be
     * read. Filtering the whole list made every call as slow as the limit is high.
     */
    private function dropExpired(string $key, int $now): void
    {
        $queue = $this->requests[$key] ?? null;

        if ($queue === null) {
            return;
        }

        while (!$queue->isEmpty() && $queue->bottom() <= $now - $this->windowSeconds) {
            $queue->dequeue();
        }

        if ($queue->isEmpty()) {
            unset($this->requests[$key]);
        }
    }

    /**
     * Get time until next request is allowed (in seconds).
     *
     * @psalm-return int<0, max>
     */
    public function getTimeUntilReset(string $key): int
    {
        $now = time();
        $this->dropExpired($key, $now);

        if (!isset($this->requests[$key])) {
            return 0;
        }

        return max(0, $this->requests[$key]->bottom() + $this->windowSeconds - $now);
    }

    /**
     * Get statistics for a specific key.
     *
     * @return int[]
     *
     * @psalm-return array{
     *     current_requests: int<0, max>,
     *     remaining_requests: int<0, max>,
     *     time_until_reset: int<0, max>
     * }
     */
    public function getStats(string $key): array
    {
        $this->dropExpired($key, time());
        $currentRequests = count($this->requests[$key] ?? []);

        return [
            'current_requests' => $currentRequests,
            'remaining_requests' => max(0, $this->maxRequests - $currentRequests),
            'time_until_reset' => $this->getTimeUntilReset($key),
        ];
    }

    /**
     * Get remaining requests for a specific key.
     *
     * @param string $key The rate limiting key
     * @return int The number of remaining requests
     *
     * @psalm-return int<0, max>
     */
    public function getRemainingRequests(string $key): int
    {
        return $this->getStats($key)['remaining_requests'] ?? 0;
    }
}

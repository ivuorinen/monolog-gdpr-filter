<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRateLimitConfigurationException;
use SplQueue;
use WeakMap;

/**
 * Simple rate limiter to prevent audit log flooding.
 *
 * Uses a sliding window approach with memory-based storage.
 * For production use, consider implementing persistent storage.
 *
 * Every instance counts on its own. The static methods act on all instances that still exist.
 *
 * @api
 */
class RateLimiter
{
    /**
     * All existing instances, for the static methods and the cleanup.
     *
     * @var WeakMap<self, true>|null
     */
    private static ?WeakMap $instances = null;

    /**
     * Request timestamps per key, oldest first.
     *
     * This used to be static, so limiters with different limits and windows spent each other's
     * budget, and the cleanup of a short window erased the history of a long one.
     *
     * @var array<string, SplQueue<int>>
     */
    private array $requests = [];

    /**
     * Last time global cleanup was performed.
     */
    private static int $lastCleanup = 0;

    /**
     * How often to perform global cleanup (in seconds).
     */
    private static int $cleanupInterval = 300; // 5 minutes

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

        self::instances()[$this] = true;
    }

    /**
     * @return WeakMap<self, true>
     */
    private static function instances(): WeakMap
    {
        return self::$instances ??= new WeakMap();
    }

    /**
     * Check if a request is allowed for the given key.
     *
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    public function isAllowed(string $key): bool
    {
        $this->validateKey($key);
        $now = time();

        // Perform global cleanup periodically to prevent memory leaks
        self::performGlobalCleanupIfNeeded($now);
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
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    public function getTimeUntilReset(string $key): int
    {
        $this->validateKey($key);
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
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    public function getStats(string $key): array
    {
        $this->validateKey($key);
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
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    public function getRemainingRequests(string $key): int
    {
        $this->validateKey($key);
        return $this->getStats($key)['remaining_requests'] ?? 0;
    }

    public static function clearAll(): void
    {
        foreach (self::instances() as $limiter => $_) {
            $limiter->requests = [];
        }
    }

    public static function clearKey(string $key): void
    {
        self::validateKeyStatic($key);

        foreach (self::instances() as $limiter => $_) {
            unset($limiter->requests[$key]);
        }
    }

    /**
     * Perform global cleanup if enough time has passed.
     * This prevents memory leaks from accumulating unused keys.
     */
    private static function performGlobalCleanupIfNeeded(int $now): void
    {
        if ($now - self::$lastCleanup >= self::$cleanupInterval) {
            self::performGlobalCleanup($now);
            self::$lastCleanup = $now;
        }
    }

    /**
     * Clean up all expired entries, for every instance with its own window.
     * This prevents memory leaks from accumulating old unused keys.
     */
    private static function performGlobalCleanup(int $now): void
    {
        foreach (self::instances() as $limiter => $_) {
            foreach (array_keys($limiter->requests) as $key) {
                $limiter->dropExpired((string) $key, $now);
            }
        }
    }

    /**
     * Get memory usage statistics for debugging.
     *
     * @return int[]
     *
     * @psalm-return array{
     *     total_keys: int<0, max>,
     *     total_timestamps: int,
     *     estimated_memory_bytes: int<min, max>,
     *     last_cleanup: int,
     *     cleanup_interval: int
     * }
     */
    public static function getMemoryStats(): array
    {
        $totalKeys = 0;
        $totalTimestamps = 0;

        foreach (self::instances() as $limiter => $_) {
            $totalKeys += count($limiter->requests);
            $totalTimestamps += array_sum(array_map(count(...), $limiter->requests));
        }

        $estimatedMemory = $totalKeys * 50 + $totalTimestamps * 8; // Rough estimate

        return [
            'total_keys' => $totalKeys,
            'total_timestamps' => $totalTimestamps,
            'estimated_memory_bytes' => $estimatedMemory,
            'last_cleanup' => self::$lastCleanup,
            'cleanup_interval' => self::$cleanupInterval,
        ];
    }

    /**
     * Configure the global cleanup interval.
     *
     * @param int $seconds Cleanup interval in seconds (minimum 60)
     * @throws InvalidRateLimitConfigurationException When seconds is invalid
     */
    public static function setCleanupInterval(int $seconds): void
    {
        if ($seconds <= 0) {
            throw InvalidRateLimitConfigurationException::invalidCleanupInterval($seconds);
        }

        if ($seconds < 60) {
            throw InvalidRateLimitConfigurationException::cleanupIntervalTooShort($seconds, 60);
        }

        if ($seconds > 604800) { // 1 week max
            throw InvalidRateLimitConfigurationException::forParameter(
                'cleanup_interval',
                $seconds,
                'Cannot exceed 604,800 seconds (1 week) for practical reasons'
            );
        }

        self::$cleanupInterval = $seconds;
    }

    /**
     * Validate a rate limiting key.
     *
     * @param string $key The key to validate
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    private function validateKey(string $key): void
    {
        self::validateKeyStatic($key);
    }

    /**
     * Static version of key validation for use in static methods.
     *
     * @param string $key The key to validate
     * @throws InvalidRateLimitConfigurationException When key is invalid
     */
    private static function validateKeyStatic(string $key): void
    {
        if (trim($key) === '') {
            throw InvalidRateLimitConfigurationException::emptyKey();
        }

        if (strlen($key) > 250) {
            throw InvalidRateLimitConfigurationException::keyTooLong($key, 250);
        }

        // Check for potential problematic characters that could cause issues
        if (preg_match('/[\x00-\x1F\x7F]/', $key)) {
            throw InvalidRateLimitConfigurationException::invalidKeyFormat(
                'Rate limiting key cannot contain control characters'
            );
        }
    }
}

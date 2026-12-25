<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\RateLimiter;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRateLimitConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateLimiter::class)]
final class RateLimiterComprehensiveTest extends TestCase
{
    use TestHelpers;

    public function testGetRemainingRequestsReturnsTheLimitForAnUnusedKey(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $this->assertSame(10, $limiter->getRemainingRequests('nonexistent_key'));
    }

    public function testGetStatsWithExpiredTimestamps(): void
    {
        $limiter = new RateLimiter(maxRequests: 5, windowSeconds: 60);

        $limiter->isAllowed('test_key');
        $limiter->isAllowed('test_key');
        $this->letTimePass($limiter, 60);

        $stats = $limiter->getStats('test_key');

        $this->assertSame(0, $stats['current_requests']);
        $this->assertSame(5, $stats['remaining_requests']);
    }

    public function testIsAllowedFiltersExpiredRequests(): void
    {
        $limiter = new RateLimiter(maxRequests: 2, windowSeconds: 60);

        // Fill up the limit
        $this->assertTrue($limiter->isAllowed('key'));
        $this->assertTrue($limiter->isAllowed('key'));
        $this->assertFalse($limiter->isAllowed('key')); // Limit reached

        $this->letTimePass($limiter, 60);

        // Should be allowed again after window expires
        $this->assertTrue($limiter->isAllowed('key'));
    }

    public function testGetTimeUntilResetWithNoRequests(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $time = $limiter->getTimeUntilReset('never_used_key');

        $this->assertSame(0, $time);
    }

    public function testStatsOfAnExhaustedKey(): void
    {
        $limiter = new RateLimiter(maxRequests: 2, windowSeconds: 60);

        $this->assertTrue($limiter->isAllowed('fast_key'));
        $this->assertTrue($limiter->isAllowed('fast_key'));
        $this->assertFalse($limiter->isAllowed('fast_key'));

        // Immediate stats
        $stats = $limiter->getStats('fast_key');
        $this->assertSame(2, $stats['current_requests']);
        $this->assertSame(0, $stats['remaining_requests']);
        $this->assertGreaterThan(0, $stats['time_until_reset']);
    }
}

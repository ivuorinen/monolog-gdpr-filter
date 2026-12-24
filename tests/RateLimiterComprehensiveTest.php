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

    #[\Override]
    protected function setUp(): void
    {
        // Clear all rate limiter data before each test
        RateLimiter::clearAll();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Clean up after each test
        RateLimiter::clearAll();
    }

    public function testGetRemainingRequestsReturnsTheLimitForAnUnusedKey(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $this->assertSame(10, $limiter->getRemainingRequests('nonexistent_key'));
    }

    public function testGlobalCleanupTriggeredAfterInterval(): void
    {
        RateLimiter::setCleanupInterval(60);
        $limiter = new RateLimiter(maxRequests: 5, windowSeconds: 10);

        // The first request cleans up if other tests ran long ago, and starts a new interval
        $this->letTimePass(60);
        $limiter->isAllowed('test_key_1');
        $limiter->isAllowed('test_key_2');

        $this->letTimePass(30);
        $limiter->isAllowed('test_key_3');
        $this->assertSame(3, RateLimiter::getMemoryStats()['total_keys']);

        $this->letTimePass(30);
        $before = time();
        $limiter->isAllowed('test_key_4');
        $stats = RateLimiter::getMemoryStats();

        $this->assertSame(1, $stats['total_keys']);
        $this->assertGreaterThanOrEqual($before, $stats['last_cleanup']);
    }

    public function testPerformGlobalCleanupRemovesEmptyKeys(): void
    {
        RateLimiter::setCleanupInterval(60);
        $limiter = new RateLimiter(maxRequests: 5, windowSeconds: 60);

        $limiter->isAllowed('key1');
        $limiter->isAllowed('key2');

        $this->letTimePass(60);
        $limiter->isAllowed('new_key');

        $this->assertSame(1, RateLimiter::getMemoryStats()['total_keys']);
    }

    public function testSetCleanupIntervalValidation(): void
    {
        // Test minimum value
        $this->expectException(InvalidRateLimitConfigurationException::class);
        RateLimiter::setCleanupInterval(30); // Below minimum of 60
    }

    public function testSetCleanupIntervalTooLarge(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        RateLimiter::setCleanupInterval(700000); // Above maximum of 604800
    }

    public function testSetCleanupIntervalNegative(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        RateLimiter::setCleanupInterval(-10);
    }

    public function testSetCleanupIntervalZero(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        RateLimiter::setCleanupInterval(0);
    }

    public function testSetCleanupIntervalValid(): void
    {
        RateLimiter::setCleanupInterval(120);

        $stats = RateLimiter::getMemoryStats();
        $this->assertSame(120, $stats['cleanup_interval']);

        // Reset to default
        RateLimiter::setCleanupInterval(300);
    }

    public function testValidateKeyWithControlCharacters(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('control characters');

        // Key with null byte (control character)
        $limiter->isAllowed("key\x00with\x00null");
    }

    public function testValidateKeyWithOtherControlCharacters(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $this->expectException(InvalidRateLimitConfigurationException::class);

        // Key with other control characters
        $limiter->isAllowed("key\x01\x02\x03");
    }

    public function testClearKeyValidatesKey(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);

        RateLimiter::clearKey('');
    }

    public function testClearKeyWithControlCharacters(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);

        RateLimiter::clearKey("bad\x00key");
    }

    public function testClearKeyWithTooLongKey(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);

        $longKey = str_repeat('a', 251);
        RateLimiter::clearKey($longKey);
    }

    public function testGetStatsWithExpiredTimestamps(): void
    {
        $limiter = new RateLimiter(maxRequests: 5, windowSeconds: 60);

        $limiter->isAllowed('test_key');
        $limiter->isAllowed('test_key');
        $this->letTimePass(60);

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

        $this->letTimePass(60);

        // Should be allowed again after window expires
        $this->assertTrue($limiter->isAllowed('key'));
    }

    public function testGetTimeUntilResetWithNoRequests(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        $time = $limiter->getTimeUntilReset('never_used_key');

        $this->assertSame(0, $time);
    }

    public function testGetTimeUntilResetWithEmptyArray(): void
    {
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 60);

        // Make a request then clear it
        $limiter->isAllowed('test_key');
        RateLimiter::clearKey('test_key');

        $time = $limiter->getTimeUntilReset('test_key');

        $this->assertSame(0, $time);
    }

    public function testMemoryStatsEstimation(): void
    {
        RateLimiter::clearAll();

        $limiter = new RateLimiter(maxRequests: 100, windowSeconds: 60);

        // Make several requests across different keys
        for ($i = 0; $i < 10; $i++) {
            $limiter->isAllowed("key_$i");
            $limiter->isAllowed("key_$i");
        }

        $stats = RateLimiter::getMemoryStats();

        $this->assertSame(10, $stats['total_keys']);
        $this->assertSame(20, $stats['total_timestamps']); // 2 per key
        $this->assertGreaterThan(0, $stats['estimated_memory_bytes']);

        // Estimated memory should be: 10 keys * 50 + 20 timestamps * 8 = 500 + 160 = 660
        $this->assertSame(660, $stats['estimated_memory_bytes']);
    }

    public function testPerformGlobalCleanupKeepsValidTimestamps(): void
    {
        RateLimiter::setCleanupInterval(60);
        $limiter = new RateLimiter(maxRequests: 10, windowSeconds: 100);

        $limiter->isAllowed('key1');
        $limiter->isAllowed('key2');
        $this->letTimePass(40);
        $limiter->isAllowed('key1');
        $limiter->isAllowed('key3');
        $this->letTimePass(40);

        $before = time();
        $limiter->isAllowed('key4');
        $stats = RateLimiter::getMemoryStats();

        // The cleanup ran, and everything is still within the window
        $this->assertGreaterThanOrEqual($before, $stats['last_cleanup']);
        $this->assertSame(4, $stats['total_keys']);
        $this->assertSame(5, $stats['total_timestamps']);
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

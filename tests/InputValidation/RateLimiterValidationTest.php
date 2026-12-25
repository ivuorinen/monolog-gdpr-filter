<?php

declare(strict_types=1);

namespace Tests\InputValidation;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRateLimitConfigurationException;
use Ivuorinen\MonologGdprFilter\RateLimiter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * Tests for the RateLimiter class.
 *
 * @api
 */
#[CoversClass(RateLimiter::class)]
class RateLimiterValidationTest extends TestCase
{
    #[Test]
    public function constructorThrowsExceptionForZeroMaxRequests(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(
            'Maximum requests must be a positive integer, got: 0'
        );

        new RateLimiter(0, 60);
    }

    #[Test]
    public function constructorThrowsExceptionForNegativeMaxRequests(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(
            'Maximum requests must be a positive integer, got: -10'
        );

        new RateLimiter(-10, 60);
    }

    #[Test]
    public function constructorThrowsExceptionForExcessiveMaxRequests(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('Cannot exceed 1,000,000 for memory safety');

        new RateLimiter(1000001, 60);
    }

    #[Test]
    public function constructorThrowsExceptionForZeroWindowSeconds(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(
            'Time window must be a positive integer representing seconds, got: 0'
        );

        new RateLimiter(10, 0);
    }

    #[Test]
    public function constructorThrowsExceptionForNegativeWindowSeconds(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(
            'Time window must be a positive integer representing seconds, got: -30'
        );

        new RateLimiter(10, -30);
    }

    #[Test]
    public function constructorThrowsExceptionForExcessiveWindowSeconds(): void
    {
        $this->expectException(InvalidRateLimitConfigurationException::class);
        $this->expectExceptionMessageIsOrContains(
            'Cannot exceed 86,400 (24 hours) for practical reasons'
        );

        new RateLimiter(10, 86401);
    }

    #[Test]
    public function constructorAcceptsValidParameters(): void
    {
        $rateLimiter = new RateLimiter(100, 3600);
        $this->assertInstanceOf(RateLimiter::class, $rateLimiter);
    }

    #[Test]
    public function constructorAcceptsBoundaryValues(): void
    {
        // Test minimum valid values
        $rateLimiter1 = new RateLimiter(1, 1);
        $this->assertInstanceOf(RateLimiter::class, $rateLimiter1);

        // Test maximum valid values
        $rateLimiter2 = new RateLimiter(1000000, 86400);
        $this->assertInstanceOf(RateLimiter::class, $rateLimiter2);
    }
}

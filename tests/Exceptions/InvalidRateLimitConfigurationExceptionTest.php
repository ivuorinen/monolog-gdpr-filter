<?php

declare(strict_types=1);

namespace Tests\Exceptions;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRateLimitConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * Test InvalidRateLimitConfigurationException factory methods.
 *
 * @api
 */
#[CoversClass(InvalidRateLimitConfigurationException::class)]
class InvalidRateLimitConfigurationExceptionTest extends TestCase
{
    #[Test]
    public function invalidMaxRequestsCreatesException(): void
    {
        $exception = InvalidRateLimitConfigurationException::invalidMaxRequests(0);

        $this->assertInstanceOf(InvalidRateLimitConfigurationException::class, $exception);
        $this->assertStringContainsString(
            'Maximum requests must be a positive integer',
            $exception->getMessage()
        );
        $this->assertStringContainsString('max_requests', $exception->getMessage());
    }

    #[Test]
    public function invalidTimeWindowCreatesException(): void
    {
        $exception = InvalidRateLimitConfigurationException::invalidTimeWindow(-5);

        $this->assertInstanceOf(InvalidRateLimitConfigurationException::class, $exception);
        $this->assertStringContainsString(
            'Time window must be a positive integer',
            $exception->getMessage()
        );
        $this->assertStringContainsString('time_window', $exception->getMessage());
    }

    #[Test]
    public function forParameterCreatesException(): void
    {
        $exception = InvalidRateLimitConfigurationException::forParameter(
            'custom_param',
            'invalid_value',
            'Must meet specific criteria'
        );

        $this->assertInstanceOf(InvalidRateLimitConfigurationException::class, $exception);
        $this->assertStringContainsString('Invalid rate limit parameter', $exception->getMessage());
        $this->assertStringContainsString('custom_param', $exception->getMessage());
        $this->assertStringContainsString('Must meet specific criteria', $exception->getMessage());
    }

    #[Test]
    public function exceptionsIncludeContextInformation(): void
    {
        $exception = InvalidRateLimitConfigurationException::invalidMaxRequests(1000000);

        // Verify context is included
        $message = $exception->getMessage();
        $this->assertStringContainsString('Context:', $message);
        $this->assertStringContainsString('parameter', $message);
        $this->assertStringContainsString('value', $message);
    }
}

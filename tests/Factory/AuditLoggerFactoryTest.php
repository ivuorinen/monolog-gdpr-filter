<?php

declare(strict_types=1);

namespace Tests\Factory;

use Closure;
use Ivuorinen\MonologGdprFilter\Factory\AuditLoggerFactory;
use Ivuorinen\MonologGdprFilter\RateLimitedAuditLogger;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

#[CoversClass(AuditLoggerFactory::class)]
final class AuditLoggerFactoryTest extends TestCase
{
    public function testCreateReturnsFactoryInstance(): void
    {
        $factory = AuditLoggerFactory::create();

        $this->assertInstanceOf(AuditLoggerFactory::class, $factory);
    }

    /**
     * How many more entries of the same kind a logger accepts after the first one.
     */
    private function remainingAfterOneEntry(RateLimitedAuditLogger $logger): ?int
    {
        $logger('test.path', 'original', TestConstants::DATA_MASKED);

        $stats = $logger->getRateLimitStats();

        return $stats['audit:general_operations']['remaining_requests'] ?? null;
    }

    public function testCreateRateLimitedUsesTheDefaultProfile(): void
    {
        $result = AuditLoggerFactory::create()
            ->createRateLimited(fn(string $path, mixed $original, mixed $masked): mixed => null);

        $this->assertSame(99, $this->remainingAfterOneEntry($result));
    }

    public function testCreateRateLimitedWithProfile(): void
    {
        $result = AuditLoggerFactory::create()
            ->createRateLimited(
                fn(string $path, mixed $original, mixed $masked): mixed => null,
                'strict'
            );

        $this->assertSame(49, $this->remainingAfterOneEntry($result));
    }

    public function testCreateArrayLoggerReturnsClosureByDefault(): void
    {
        $factory = AuditLoggerFactory::create();
        $storage = [];

        $result = $factory->createArrayLogger($storage);

        $this->assertInstanceOf(Closure::class, $result);
    }

    public function testCreateArrayLoggerWithRateLimiting(): void
    {
        $factory = AuditLoggerFactory::create();
        $storage = [];

        $result = $factory->createArrayLogger($storage, true);

        $this->assertInstanceOf(RateLimitedAuditLogger::class, $result);
        $this->assertSame(999, $this->remainingAfterOneEntry($result));
        $this->assertSame(['test.path'], array_column($storage, 'path'));
    }

    public function testCreateArrayLoggerStoresLogs(): void
    {
        $factory = AuditLoggerFactory::create();
        $storage = [];

        $logger = $factory->createArrayLogger($storage);
        $logger('test.path', 'original', TestConstants::DATA_MASKED);

        $this->assertCount(1, $storage);
        $this->assertSame('test.path', $storage[0]['path']);
        $this->assertSame('original', $storage[0]['original']);
        $this->assertSame(TestConstants::DATA_MASKED, $storage[0][TestConstants::DATA_MASKED]);
        $this->assertArrayHasKey('timestamp', $storage[0]);
    }

    public function testCreateNullLoggerReturnsClosure(): void
    {
        $factory = AuditLoggerFactory::create();

        $result = $factory->createNullLogger();

        $this->assertInstanceOf(Closure::class, $result);
    }

    #[DoesNotPerformAssertions]
    public function testCreateNullLoggerDoesNothing(): void
    {
        // Void validator: passing means not throwing. Declared explicitly rather than
        // faked with a vacuous assertion; rejection is covered by the matching negative tests.
        $factory = AuditLoggerFactory::create();
        $logger = $factory->createNullLogger();

        // Should not throw
        $logger('path', 'original', TestConstants::DATA_MASKED);
    }

    public function testCreateCallbackLoggerReturnsClosure(): void
    {
        $factory = AuditLoggerFactory::create();
        $callback = fn(string $path, mixed $original, mixed $masked): mixed => null;

        $result = $factory->createCallbackLogger($callback);

        $this->assertInstanceOf(Closure::class, $result);
    }

    public function testCreateCallbackLoggerInvokesCallback(): void
    {
        $factory = AuditLoggerFactory::create();
        $calls = [];
        $callback = function (string $path, mixed $original, mixed $masked) use (&$calls): void {
            $calls[] = ['path' => $path, 'original' => $original, TestConstants::DATA_MASKED => $masked];
        };

        $logger = $factory->createCallbackLogger($callback);
        $logger('test.path', 'original', TestConstants::DATA_MASKED);

        $this->assertCount(1, $calls);
        $this->assertSame('test.path', $calls[0]['path']);
    }

    /**
     * @psalm-suppress DeprecatedMethod - Testing deprecated method
     */
    public function testDeprecatedRateLimitedStaticMethod(): void
    {
        $auditLogger = fn(string $path, mixed $original, mixed $masked): mixed => null;

        $result = AuditLoggerFactory::rateLimited($auditLogger);

        $this->assertInstanceOf(RateLimitedAuditLogger::class, $result);
    }

    /**
     * @psalm-suppress DeprecatedMethod - Testing deprecated method
     */
    public function testDeprecatedArrayLoggerStaticMethod(): void
    {
        $storage = [];

        $result = AuditLoggerFactory::arrayLogger($storage);

        $this->assertInstanceOf(Closure::class, $result);
    }

    public function testMultipleLogEntriesStoredCorrectly(): void
    {
        $factory = AuditLoggerFactory::create();
        $storage = [];

        $logger = $factory->createArrayLogger($storage);
        $logger('path1', 'orig1', 'mask1');
        $logger('path2', 'orig2', 'mask2');
        $logger('path3', 'orig3', 'mask3');

        $this->assertCount(3, $storage);
        $this->assertSame('path1', $storage[0]['path']);
        $this->assertSame('path2', $storage[1]['path']);
        $this->assertSame('path3', $storage[2]['path']);
    }
}

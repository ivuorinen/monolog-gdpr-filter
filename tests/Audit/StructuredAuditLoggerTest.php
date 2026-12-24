<?php

declare(strict_types=1);

namespace Tests\Audit;

use Ivuorinen\MonologGdprFilter\Audit\AuditContext;
use Ivuorinen\MonologGdprFilter\Audit\ErrorContext;
use Ivuorinen\MonologGdprFilter\Audit\StructuredAuditLogger;
use Ivuorinen\MonologGdprFilter\RateLimitedAuditLogger;
use Ivuorinen\MonologGdprFilter\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * Tests for StructuredAuditLogger.
 *
 * @api
 */
final class StructuredAuditLoggerTest extends TestCase
{
    /** @var array<array{path: string, original: mixed, masked: mixed}> */
    private array $logs;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = [];
        RateLimiter::clearAll();
    }

    #[\Override]
    protected function tearDown(): void
    {
        RateLimiter::clearAll();
        parent::tearDown();
    }

    /**
     * @psalm-return \Closure(string, mixed, mixed):void
     */
    private function createBaseLogger(): \Closure
    {
        return function (string $path, mixed $original, mixed $masked): void {
            $this->logs[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked
            ];
        };
    }

    public function testBasicLogging(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());

        $logger->log(
            TestConstants::FIELD_USER_EMAIL,
            TestConstants::EMAIL_JOHN,
            TestConstants::MASK_MASKED_BRACKETS
        );

        $this->assertCount(1, $this->logs);
        $this->assertSame(TestConstants::FIELD_USER_EMAIL, $this->logs[0]['path']);
        $this->assertSame(TestConstants::EMAIL_JOHN, $this->logs[0]['original']);
        $this->assertSame(
            TestConstants::MASK_MASKED_BRACKETS,
            $this->logs[0][TestConstants::DATA_MASKED]
        );
    }

    public function testLogWithContext(): void
    {
        $contexts = [];
        $logger = new StructuredAuditLogger(
            static function (mixed ...$arguments) use (&$contexts): void {
                $contexts[] = $arguments[3] ?? [];
            },
            includeTimestamp: false
        );

        $logger->log(
            TestConstants::FIELD_USER_EMAIL,
            TestConstants::EMAIL_JOHN,
            TestConstants::MASK_MASKED_BRACKETS,
            AuditContext::success(AuditContext::OP_REGEX, 5.0)
        );

        $this->assertCount(1, $contexts);
        $this->assertSame(AuditContext::OP_REGEX, $contexts[0]['operation_type']);
        $this->assertSame(AuditContext::STATUS_SUCCESS, $contexts[0]['status']);
        $this->assertSame(['duration_ms' => 5.0], $contexts[0]['metadata']);
    }

    public function testLogSuccess(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());

        $logger->logSuccess(
            TestConstants::FIELD_USER_SSN,
            TestConstants::SSN_US,
            TestConstants::MASK_SSN_BRACKETS,
            AuditContext::OP_REGEX,
            10.5
        );

        $this->assertCount(1, $this->logs);
        $this->assertSame(TestConstants::FIELD_USER_SSN, $this->logs[0]['path']);
    }

    public function testLogFailure(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());
        $error = ErrorContext::create('RegexError', 'Pattern failed');

        $logger->logFailure(
            TestConstants::FIELD_USER_DATA,
            'sensitive value',
            AuditContext::OP_REGEX,
            $error
        );

        $this->assertCount(1, $this->logs);
        $this->assertSame('[MASKING_FAILED]', $this->logs[0][TestConstants::DATA_MASKED]);
    }

    public function testLogRecovery(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());

        $logger->logRecovery(
            TestConstants::FIELD_USER_EMAIL,
            TestConstants::EMAIL_JOHN,
            TestConstants::MASK_MASKED_BRACKETS,
            AuditContext::OP_REGEX,
            2,
            25.0
        );

        $this->assertCount(1, $this->logs);
    }

    public function testLogSkipped(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());

        $logger->logSkipped(
            'user.public_name',
            TestConstants::NAME_FULL,
            AuditContext::OP_CONDITIONAL,
            'Field not in mask list'
        );

        $this->assertCount(1, $this->logs);
        $this->assertSame(TestConstants::NAME_FULL, $this->logs[0]['original']);
        $this->assertSame(TestConstants::NAME_FULL, $this->logs[0][TestConstants::DATA_MASKED]);
    }

    public function testWrapStaticFactory(): void
    {
        $logger = StructuredAuditLogger::wrap($this->createBaseLogger());

        $logger->log('test.path', 'original', TestConstants::DATA_MASKED);

        $this->assertCount(1, $this->logs);
    }

    public function testWithRateLimitedLogger(): void
    {
        $rateLimited = new RateLimitedAuditLogger(
            $this->createBaseLogger(),
            100,
            60
        );
        $logger = new StructuredAuditLogger($rateLimited);

        $logger->log(
            TestConstants::FIELD_USER_EMAIL,
            TestConstants::EMAIL_JOHN,
            TestConstants::MASK_MASKED_BRACKETS
        );

        $this->assertCount(1, $this->logs);
    }

    public function testTimerMethods(): void
    {
        $logger = new StructuredAuditLogger($this->createBaseLogger());

        $start = $logger->startTimer();
        usleep(10000);
        $elapsed = $logger->elapsed($start);

        $this->assertGreaterThan(0, $elapsed);
        $this->assertLessThan(100, $elapsed);
    }

    public function testGetWrappedLogger(): void
    {
        $baseLogger = $this->createBaseLogger();
        $logger = new StructuredAuditLogger($baseLogger);

        $wrapped = $logger->getWrappedLogger();

        // Verify the wrapped logger works by calling it
        $wrapped('test.path', 'original', TestConstants::DATA_MASKED);
        $this->assertCount(1, $this->logs);
    }

    public function testDisableTimestamp(): void
    {
        $logger = new StructuredAuditLogger(
            $this->createBaseLogger(),
            includeTimestamp: false
        );

        $logger->log('test', 'original', TestConstants::DATA_MASKED);

        $this->assertCount(1, $this->logs);
    }

    public function testDisableDuration(): void
    {
        $logger = new StructuredAuditLogger(
            $this->createBaseLogger(),
            includeDuration: false
        );

        $logger->log('test', 'original', TestConstants::DATA_MASKED);

        $this->assertCount(1, $this->logs);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function wrapperProvider(): array
    {
        return ['directly' => [false], 'through the rate limiter' => [true]];
    }

    /**
     * The class exists for this context, but used to throw it away.
     */
    #[DataProvider('wrapperProvider')]
    public function testTheContextReachesTheWrappedLogger(bool $rateLimited): void
    {
        $calls = [];
        $base = function (mixed ...$arguments) use (&$calls): void {
            $calls[] = $arguments;
        };
        $logger = new StructuredAuditLogger(
            $rateLimited ? new RateLimitedAuditLogger($base) : $base
        );

        $logger->logFailure('field', 'a', 'regex', ErrorContext::create('timeout', 'Too slow'), 2);
        $logger->log('field', 'a', 'b');

        $this->assertSame(['field', 'a', 'b'], $calls[1]);
        $this->assertCount(4, $calls[0]);

        $context = $calls[0][3];
        $this->assertIsArray($context);
        $this->assertSame('regex', $context['operation_type']);
        $this->assertSame(2, $context['attempt_number']);
        $this->assertStringContainsString('Too slow', (string) json_encode($context['error']));
        $this->assertArrayHasKey('timestamp', $context['metadata'] ?? []);
    }
}

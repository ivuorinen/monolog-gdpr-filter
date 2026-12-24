<?php

declare(strict_types=1);

namespace Tests\Recovery;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use Ivuorinen\MonologGdprFilter\Exceptions\RecursionDepthExceededException;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\Recovery\FailureMode;
use Ivuorinen\MonologGdprFilter\Recovery\RecoveryResult;
use Ivuorinen\MonologGdprFilter\Recovery\RetryStrategy;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\TestConstants;

/**
 * Tests for RetryStrategy.
 *
 * @api
 */
final class RetryStrategyTest extends TestCase
{
    public function testDefaultFactory(): void
    {
        $strategy = RetryStrategy::default();

        $this->assertSame(3, $strategy->getMaxAttempts());
        $this->assertSame(FailureMode::FAIL_SAFE, $strategy->getFailureMode());
    }

    public function testNoRetryFactory(): void
    {
        $strategy = RetryStrategy::noRetry();

        $this->assertSame(1, $strategy->getMaxAttempts());
    }

    public function testFastFactory(): void
    {
        $strategy = RetryStrategy::fast();

        $this->assertSame(2, $strategy->getMaxAttempts());
        $this->assertSame(FailureMode::FAIL_SAFE, $strategy->getFailureMode());
    }

    public function testThoroughFactory(): void
    {
        $strategy = RetryStrategy::thorough();

        $this->assertSame(5, $strategy->getMaxAttempts());
        $this->assertSame(FailureMode::FAIL_CLOSED, $strategy->getFailureMode());
    }

    public function testSuccessfulExecution(): void
    {
        $strategy = new RetryStrategy(maxAttempts: 3);
        $operation = fn(): string => TestConstants::MASK_MASKED_BRACKETS;

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertTrue($result->isSuccess());
        $this->assertSame(TestConstants::MASK_MASKED_BRACKETS, $result->value);
        $this->assertSame(1, $result->attempts);
        $this->assertSame(RecoveryResult::OUTCOME_SUCCESS, $result->outcome);
    }

    public function testRecoveryAfterRetry(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 3,
            baseDelayMs: 1,
            maxDelayMs: 5
        );

        $attemptCount = 0;
        $operation = function () use (&$attemptCount): string {
            $attemptCount++;
            if ($attemptCount < 3) {
                throw MaskingOperationFailedException::regexMaskingFailed(
                    'Temporary failure',
                    TestConstants::PATTERN_TEST,
                    'test'
                );
            }
            return TestConstants::MASK_MASKED_BRACKETS;
        };

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertTrue($result->isSuccess());
        $this->assertSame(TestConstants::MASK_MASKED_BRACKETS, $result->value);
        $this->assertSame(3, $result->attempts);
        $this->assertSame(RecoveryResult::OUTCOME_RECOVERED, $result->outcome);
    }

    public function testFallbackAfterAllFailures(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 2,
            baseDelayMs: 1,
            maxDelayMs: 5,
            failureMode: FailureMode::FAIL_SAFE
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed(
                'Permanent failure',
                TestConstants::PATTERN_TEST,
                'test'
            );
        };

        $result = $strategy->execute($operation, 'original string', 'test.path');

        $this->assertTrue($result->usedFallback());
        $this->assertSame(2, $result->attempts);
        $this->assertNotNull($result->lastError);
        $this->assertSame(MaskConstants::MASK_STRING, $result->value);
    }

    public function testFailOpenMode(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 1,
            failureMode: FailureMode::FAIL_OPEN
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertSame('original', $result->value);
    }

    public function testFailClosedMode(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 1,
            failureMode: FailureMode::FAIL_CLOSED
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertSame(MaskConstants::MASK_REDACTED, $result->value);
    }

    public function testCustomFallbackMask(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 1,
            fallbackMask: '[CUSTOM_FALLBACK]'
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertSame('[CUSTOM_FALLBACK]', $result->value);
    }

    public function testNonRecoverableErrorSkipsRetry(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 5,
            baseDelayMs: 1,
            maxDelayMs: 5
        );

        $attemptCount = 0;
        $operation = function () use (&$attemptCount): never {
            $attemptCount++;
            throw RecursionDepthExceededException::depthExceeded(100, 50, 'path');
        };

        $result = $strategy->execute($operation, 'original', 'test.path');

        $this->assertSame(1, $attemptCount);
        $this->assertTrue($result->usedFallback());
    }

    public function testIsRecoverableWithRecursionDepthException(): void
    {
        $strategy = new RetryStrategy();
        $exception = RecursionDepthExceededException::depthExceeded(100, 50, 'path');

        $this->assertFalse($strategy->isRecoverable($exception));
    }

    public function testIsRecoverableWithPatternCompilationError(): void
    {
        $strategy = new RetryStrategy();
        $exception = MaskingOperationFailedException::regexMaskingFailed(
            TestConstants::PATTERN_TEST,
            'input',
            'Pattern compilation failed'
        );

        $this->assertFalse($strategy->isRecoverable($exception));
    }

    public function testIsRecoverableWithReDoSError(): void
    {
        $strategy = new RetryStrategy();
        $exception = MaskingOperationFailedException::regexMaskingFailed(
            TestConstants::PATTERN_TEST,
            'input',
            'Potential ReDoS vulnerability detected'
        );

        $this->assertFalse($strategy->isRecoverable($exception));
    }

    public function testIsRecoverableWithTransientError(): void
    {
        $strategy = new RetryStrategy();
        $exception = MaskingOperationFailedException::regexMaskingFailed(
            'Temporary failure',
            TestConstants::PATTERN_TEST,
            'test'
        );

        $this->assertTrue($strategy->isRecoverable($exception));
    }

    public function testGetConfiguration(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 5,
            baseDelayMs: 20,
            maxDelayMs: 200,
            failureMode: FailureMode::FAIL_CLOSED,
            fallbackMask: '[CUSTOM]'
        );

        $config = $strategy->getConfiguration();

        $this->assertArrayHasKey('max_attempts', $config);
        $this->assertArrayHasKey('base_delay_ms', $config);
        $this->assertArrayHasKey('max_delay_ms', $config);
        $this->assertArrayHasKey('failure_mode', $config);
        $this->assertArrayHasKey('fallback_mask', $config);

        $this->assertSame(5, $config['max_attempts']);
        $this->assertSame(20, $config['base_delay_ms']);
        $this->assertSame(200, $config['max_delay_ms']);
        $this->assertSame('fail_closed', $config['failure_mode']);
        $this->assertSame('[CUSTOM]', $config['fallback_mask']);
    }

    public function testTypeFallbackForInteger(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 1,
            failureMode: FailureMode::FAIL_SAFE
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $result = $strategy->execute($operation, 42, 'test.path');

        $this->assertSame(MaskConstants::MASK_INT, $result->value);
    }

    public function testTypeFallbackForArray(): void
    {
        $strategy = new RetryStrategy(
            maxAttempts: 1,
            failureMode: FailureMode::FAIL_SAFE
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $result = $strategy->execute($operation, ['key' => 'value'], 'test.path');

        $this->assertSame(MaskConstants::MASK_ARRAY, $result->value);
    }

    public function testAuditLoggerCalledOnRetry(): void
    {
        $auditLogs = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLogs): void {
            $auditLogs[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked
            ];
        };

        $strategy = new RetryStrategy(
            maxAttempts: 2,
            baseDelayMs: 1,
            maxDelayMs: 2
        );

        $operation = function (): never {
            throw MaskingOperationFailedException::regexMaskingFailed('Failure', TestConstants::PATTERN_TEST, 'test');
        };

        $strategy->execute($operation, 'original', 'test.path', $auditLogger);

        $this->assertSame(
            ['recovery_retry', 'recovery_fallback'],
            array_column($auditLogs, 'path')
        );
    }

    public function testANonRecoverableErrorIsReportedAsOneAttemptWithoutRetry(): void
    {
        $operations = [];
        $result = new RetryStrategy(maxAttempts: 5)->execute(
            static fn(): never => throw MaskingOperationFailedException::regexMaskingFailed(
                TestConstants::PATTERN_TEST,
                'input',
                'Pattern compilation failed'
            ),
            'original',
            'test.path',
            function (string $operation) use (&$operations): void {
                $operations[] = $operation;
            }
        );

        $this->assertSame(1, $result->attempts);
        $this->assertSame(['recovery_fallback'], $operations);
    }

    public function testAFailingAuditLoggerDoesNotPreventTheFallback(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gdpr');
        $setting = (string) ini_set('error_log', $file);

        try {
            $result = new RetryStrategy(maxAttempts: 2, baseDelayMs: 0)->execute(
                static fn(): never => throw new RuntimeException('failed'),
                'original',
                'test.path',
                static fn(): never => throw new LogicException('sink down for original')
            );
            $reported = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $setting);
            unlink($file);
        }

        $this->assertSame(MaskConstants::MASK_STRING, $result->value);
        $this->assertSame(2, $result->attempts);
        $this->assertSame(2, substr_count($reported, 'GDPR audit logger failed: LogicException'));
        $this->assertStringNotContainsString('original', $reported);
    }

    public function testZeroAttemptsAreRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $strategy = new RetryStrategy(maxAttempts: 0, failureMode: FailureMode::FAIL_OPEN);
        $this->assertSame(0, $strategy->getMaxAttempts());
    }
}

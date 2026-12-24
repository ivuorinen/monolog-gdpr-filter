<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Recovery;

use Ivuorinen\MonologGdprFilter\Audit\ErrorContext;
use Ivuorinen\MonologGdprFilter\DataTypeMasker;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use Ivuorinen\MonologGdprFilter\Exceptions\RecursionDepthExceededException;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Throwable;

/**
 * Retry strategy with exponential backoff and fallback behavior.
 *
 * Attempts to retry failed masking operations with configurable
 * delays and maximum attempts, then falls back to a safe value.
 *
 * @api
 */
final class RetryStrategy implements RecoveryStrategy
{
    private const int DEFAULT_MAX_ATTEMPTS = 3;
    private const int DEFAULT_BASE_DELAY_MS = 10;
    private const int DEFAULT_MAX_DELAY_MS = 100;

    /**
     * @param int $maxAttempts Maximum number of attempts (1 = no retry)
     * @param int $baseDelayMs Base delay in milliseconds for exponential backoff
     * @param int $maxDelayMs Maximum delay cap in milliseconds
     * @param FailureMode $failureMode How to handle final failure
     * @param string|null $fallbackMask Custom fallback mask value
     *
     * @throws InvalidConfigurationException When no attempt is allowed
     */
    public function __construct(
        private readonly int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        private readonly int $baseDelayMs = self::DEFAULT_BASE_DELAY_MS,
        private readonly int $maxDelayMs = self::DEFAULT_MAX_DELAY_MS,
        private readonly FailureMode $failureMode = FailureMode::FAIL_SAFE,
        private readonly ?string $fallbackMask = null,
    ) {
        // Zero attempts with FAIL_OPEN returned the raw value and never ran the masking
        if ($maxAttempts < 1) {
            throw InvalidConfigurationException::forParameter(
                'maxAttempts',
                $maxAttempts,
                'At least one attempt is required'
            );
        }
    }

    /**
     * Create a retry strategy with default settings.
     */
    public static function default(): self
    {
        return new self();
    }

    /**
     * Create a strategy that doesn't retry (immediate fallback).
     */
    public static function noRetry(FailureMode $failureMode = FailureMode::FAIL_SAFE): self
    {
        return new self(maxAttempts: 1, failureMode: $failureMode);
    }

    /**
     * Create a strategy optimized for fast recovery.
     */
    public static function fast(): self
    {
        return new self(
            maxAttempts: 2,
            baseDelayMs: 5,
            maxDelayMs: 20,
            failureMode: FailureMode::FAIL_SAFE
        );
    }

    /**
     * Create a strategy for thorough retry attempts.
     */
    public static function thorough(): self
    {
        return new self(
            maxAttempts: 5,
            baseDelayMs: 20,
            maxDelayMs: 200,
            failureMode: FailureMode::FAIL_CLOSED
        );
    }

    #[\Override]
    public function execute(
        callable $operation,
        mixed $originalValue,
        string $path,
        ?callable $auditLogger = null
    ): RecoveryResult {
        $startTime = microtime(true);

        for ($attempt = 1;; $attempt++) {
            try {
                $result = $operation();
                $duration = $this->elapsedMs($startTime);

                return $attempt === 1
                    ? RecoveryResult::success($result, $duration)
                    : RecoveryResult::recovered($result, $attempt, $duration);
            } catch (Throwable $e) {
                $error = ErrorContext::fromThrowable($e);

                if ($attempt >= $this->maxAttempts || !$this->isRecoverable($e)) {
                    return $this->applyFallback(
                        $originalValue,
                        $path,
                        $startTime,
                        $attempt,
                        $error,
                        $auditLogger
                    );
                }

                $this->audit(
                    $auditLogger,
                    'recovery_retry',
                    ['path' => $path, 'attempt' => $attempt],
                    ['error' => $error->message, 'will_retry' => true]
                );
                $this->delay($attempt);
            }
        }
    }

    #[\Override]
    public function isRecoverable(Throwable $error): bool
    {
        // These errors indicate permanent failures that won't recover with retry
        if ($error instanceof RecursionDepthExceededException) {
            return false;
        }

        // Some MaskingOperationFailedException errors are non-recoverable
        if ($error instanceof MaskingOperationFailedException) {
            $message = $error->getMessage();
            $isNonRecoverable = str_contains($message, 'Pattern compilation failed')
                || str_contains($message, 'ReDoS');

            return !$isNonRecoverable;
        }

        // Transient errors like timeouts might recover
        return true;
    }

    #[\Override]
    public function getFailureMode(): FailureMode
    {
        return $this->failureMode;
    }

    #[\Override]
    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * @return (int|string)[]
     *
     * @psalm-return array{
     *     max_attempts: int,
     *     base_delay_ms: int,
     *     max_delay_ms: int,
     *     failure_mode: 'fail_closed'|'fail_open'|'fail_safe',
     *     fallback_mask: string
     * }
     */
    #[\Override]
    public function getConfiguration(): array
    {
        return [
            'max_attempts' => $this->maxAttempts,
            'base_delay_ms' => $this->baseDelayMs,
            'max_delay_ms' => $this->maxDelayMs,
            'failure_mode' => $this->failureMode->value,
            'fallback_mask' => $this->fallbackMask ?? '[auto]',
        ];
    }

    private function elapsedMs(float $startTime): float
    {
        return (microtime(true) - $startTime) * 1000.0;
    }

    /**
     * Call the audit logger, but never let it decide about the result.
     *
     * An exception from it used to leave execute() before the fallback was applied. Only the class
     * is reported, because the message may quote the value.
     *
     * @param array<string, int|string> $original
     * @param array<string, bool|string> $masked
     */
    private function audit(
        ?callable $auditLogger,
        string $operation,
        array $original,
        array $masked
    ): void {
        try {
            if ($auditLogger !== null) {
                $auditLogger($operation, $original, $masked);
            }
        } catch (Throwable $e) {
            error_log('GDPR audit logger failed: ' . $e::class);
        }
    }

    /**
     * Apply the fallback value after the last attempt.
     *
     * @param int $attempts Attempts that were made, which is fewer than the maximum when the
     *                      error cannot be cured by trying again
     */
    private function applyFallback(
        mixed $originalValue,
        string $path,
        float $startTime,
        int $attempts,
        ErrorContext $lastError,
        ?callable $auditLogger
    ): RecoveryResult {
        $this->audit(
            $auditLogger,
            'recovery_fallback',
            ['path' => $path, 'mode' => $this->failureMode->value],
            ['error' => $lastError->message, 'fallback_applied' => true]
        );

        return RecoveryResult::fallback(
            $this->getFallbackValue($originalValue),
            $attempts,
            $lastError,
            $this->elapsedMs($startTime)
        );
    }

    /**
     * Get the fallback value based on failure mode.
     */
    private function getFallbackValue(mixed $originalValue): mixed
    {
        if ($this->fallbackMask !== null) {
            return $this->fallbackMask;
        }

        return match ($this->failureMode) {
            FailureMode::FAIL_OPEN => $originalValue,
            FailureMode::FAIL_CLOSED => MaskConstants::MASK_REDACTED,
            FailureMode::FAIL_SAFE => $this->getSafeFallback($originalValue),
        };
    }

    /**
     * Get the default mask for the type of a value.
     */
    private function getSafeFallback(mixed $originalValue): string
    {
        return DataTypeMasker::getDefaultMasks()[gettype($originalValue)]
            ?? MaskConstants::MASK_MASKED;
    }

    /**
     * Apply exponential backoff delay.
     *
     * @param int $attempt Current attempt number (1-based)
     */
    private function delay(int $attempt): void
    {
        $maxDelay = (float) $this->maxDelayMs;

        // Exponential backoff: baseDelay * 2^(attempt-1), capped before the jitter is
        // derived so a high attempt number cannot overflow the integer range
        $delay = min((float) $this->baseDelayMs * (2.0 ** (float) ($attempt - 1)), $maxDelay);

        // Apply jitter (random 0-25% of delay)
        $jitter = (float) random_int(0, (int) floor($delay * 0.25));

        // Cap at max delay, convert to microseconds and sleep
        usleep((int) (min($delay + $jitter, $maxDelay) * 1000.0));
    }
}

<?php

/**
 * @noinspection GrazieInspection
 * @noinspection PhpMultipleClassDeclarationsInspection
 */

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\RateLimiter;
use Ivuorinen\MonologGdprFilter\PatternValidator;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;
use DateTimeImmutable;
use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use ReflectionClass;
use ReflectionMethod;
use SplQueue;
use Stringable;

trait TestHelpers
{
    private const string GDPR_REPLACEMENT = '[GDPR]';
    private const string TEST_HETU = '131052-308T';
    private const string TEST_CC = '1234567812345678';

    public const string TEST_EMAIL = TestConstants::EMAIL_JOHN_DOE;
    public const string MASKED_EMAIL = MaskConstants::MASK_EMAIL;
    public const string MASKED_SECRET = MaskConstants::MASK_MASKED;
    public const string USER_REGISTERED = 'User registered';

    private const string INVALID_REGEX = '/[invalid/';
    // ]'/' this should fix the issue with the regex breaking highlighting in the test

    // Additional test data constants (referencing TestConstants)
    public const string TEST_US_SSN = TestConstants::SSN_US;
    public const string TEST_CREDIT_CARD_FORMATTED = TestConstants::CC_FORMATTED;
    public const string TEST_PHONE_US = TestConstants::PHONE_US;
    public const string TEST_PHONE_INTL = TestConstants::PHONE_INTL;
    public const string TEST_IP_ADDRESS = TestConstants::IP_ADDRESS_ALT;
    public const string TEST_IBAN = TestConstants::IBAN_FI_COMPACT;
    public const string TEST_IBAN_FORMATTED = TestConstants::IBAN_FI;
    public const string TEST_MAC_ADDRESS = TestConstants::MAC_ADDRESS;
    public const string TEST_BEARER_TOKEN = TestConstants::BEARER_TOKEN;
    public const string TEST_API_KEY = TestConstants::API_KEY_TEST;
    public const string TEST_PASSPORT = TestConstants::PASSPORT;
    public const string TEST_DOB = TestConstants::DOB;

    /**
     * @source \Monolog\LogRecord::__construct
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    protected function logEntry(
        int|string|Level $level = Level::Warning,
        string|Stringable $message = "test",
        array $context = [],
        string $channel = "test",
        DateTimeImmutable $datetime = new JsonSerializableDateTimeImmutable(true),
        array $extra = [],
    ): LogRecord {
        return new LogRecord(
            datetime: $datetime,
            channel: $channel,
            level: Logger::toMonologLevel($level),
            message: (string) $message,
            context: $context,
            extra: $extra,
        );
    }

    protected function getReflection(
        object|string $object,
        string $methodName = '',
    ): ReflectionMethod {
        if (($methodName === '' || $methodName === '0') && is_string($object)) {
            $method = new ReflectionMethod($object);
        } else {
            $method = new ReflectionMethod($object, $methodName);
        }
        return $method;
    }

    /**
     * Returns a reflection of the given class.
     *
     * @api
     * @noinspection PhpUnused
     */
    protected function noOperation(): void
    {
        // This method intentionally left blank.
        // It can be used to indicate a no-operation in tests.
    }

    /**
     * Create a LogRecord with simplified parameters.
     *
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    protected function createLogRecord(
        string $message = TestConstants::MESSAGE_DEFAULT,
        array $context = [],
        Level $level = Level::Info,
        string $channel = 'test',
        ?DateTimeImmutable $datetime = null,
        array $extra = []
    ): LogRecord {
        return new LogRecord(
            datetime: $datetime ?? new DateTimeImmutable(),
            channel: $channel,
            level: $level,
            message: $message,
            context: $context,
            extra: $extra
        );
    }

    /**
     * Create a GdprProcessor with common defaults.
     *
     * @param array<string, string> $patterns
     * @param array<string, \Ivuorinen\MonologGdprFilter\FieldMaskConfig|string> $fieldPaths
     * @param array<string, callable> $customCallbacks
     * @param array<string, string> $dataTypeMasks
     * @param array<string, callable> $conditionalRules
     */
    protected function createProcessor(
        array $patterns = [],
        array $fieldPaths = [],
        array $customCallbacks = [],
        ?callable $auditLogger = null,
        int $maxDepth = 100,
        array $dataTypeMasks = [],
        array $conditionalRules = []
    ): GdprProcessor {
        return new GdprProcessor(
            $patterns,
            $fieldPaths,
            $customCallbacks,
            $auditLogger,
            $maxDepth,
            $dataTypeMasks,
            $conditionalRules
        );
    }

    /**
     * Create a GdprProcessor with default patterns.
     *
     * @param array<string, \Ivuorinen\MonologGdprFilter\FieldMaskConfig|string> $fieldPaths
     * @param array<string, callable> $customCallbacks
     */
    protected function createProcessorWithDefaults(
        array $fieldPaths = [],
        array $customCallbacks = []
    ): GdprProcessor {
        return new GdprProcessor(
            DefaultPatterns::get(),
            $fieldPaths,
            $customCallbacks
        );
    }

    /**
     * Create an audit logger that stores calls in an array.
     *
     * @param array<array{path: string, original: mixed, masked: mixed}> $storage
     *
     * @psalm-return \Closure(string, mixed, mixed):void
     */
    /**
     * Build a masking plugin whose only distinguishing feature is its name.
     *
     * Most plugin tests only need "a plugin called X"; defining an anonymous class
     * inline for each one duplicated the same three lines a dozen times. Tests that
     * need a real hook (preProcessMessage, getPatterns, a priority, …) still declare
     * their own anonymous class.
     */
    protected function namedPlugin(string $name): AbstractMaskingPlugin
    {
        return new class ($name) extends AbstractMaskingPlugin {
            public function __construct(private readonly string $pluginName)
            {
                parent::__construct();
            }

            #[\Override]
            public function getName(): string
            {
                return $this->pluginName;
            }
        };
    }

    /**
     * @param list<array{path: string, original: mixed, masked: mixed}> $storage
     */
    protected function createAuditLogger(array &$storage): \Closure
    {
        return function (string $path, mixed $original, mixed $masked) use (&$storage): void {
            $storage[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };
    }

    /**
     * Clear RateLimiter state for clean tests.
     */
    protected function clearRateLimiter(): void
    {
        RateLimiter::clearAll();
    }

    /**
     * Clear PatternValidator cache for clean tests.
     */
    protected function clearPatternCache(): void
    {
        /** @psalm-suppress DeprecatedMethod - Test helper for deprecated cache API */
        PatternValidator::clearCache();
    }

    /**
     * Get common test pattern for email masking.
     *
     * @return array<string, string>
     */
    protected function getEmailPattern(): array
    {
        return [TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL];
    }

    /**
     * Get common test pattern for SSN masking.
     *
     * @return array<string, string>
     */
    protected function getSsnPattern(): array
    {
        return ['/\b\d{3}-\d{2}-\d{4}\b/' => MaskConstants::MASK_SSN];
    }

    /**
     * Get common test pattern for credit card masking.
     *
     * @return array<string, string>
     */
    protected function getCreditCardPattern(): array
    {
        return ['/\b\d{4}[-\s]?\d{4}[-\s]?\d{4}[-\s]?\d{4}\b/' => MaskConstants::MASK_CARD];
    }

    /**
     * Get all common test patterns.
     *
     * @return array<string, string>
     */
    protected function getCommonPatterns(): array
    {
        return array_merge(
            $this->getEmailPattern(),
            $this->getSsnPattern(),
            $this->getCreditCardPattern()
        );
    }

    /**
     * Assert that a message contains masked value and not original.
     */
    protected function assertMasked(
        string $maskedValue,
        string $originalValue,
        string $actualMessage
    ): void {
        $this->assertStringContainsString($maskedValue, $actualMessage);
        $this->assertStringNotContainsString($originalValue, $actualMessage);
    }

    /**
     * Measure execution time and memory of a callable.
     *
     * @return array{duration_ms: float, memory_kb: float, result: mixed}
     */
    protected function measurePerformance(callable $callable): array
    {
        $startTime = microtime(true);
        $startMemory = memory_get_usage(true);

        $result = $callable();

        $endTime = microtime(true);
        $endMemory = memory_get_usage(true);

        return [
            'duration_ms' => ($endTime - $startTime) * 1000.0,
            'memory_kb' => ((float) $endMemory - (float) $startMemory) / 1024.0,
            'result' => $result,
        ];
    }

    /**
     * Make all rate limiters behave as if some seconds had passed.
     *
     * Waiting for real took most of the run time of the suite.
     */
    protected function letTimePass(int $seconds): void
    {
        $class = new ReflectionClass(RateLimiter::class);
        $requests = $class->getProperty('requests');
        $older = static function (SplQueue $timestamps) use ($seconds): SplQueue {
            $queue = new SplQueue();
            foreach ($timestamps as $timestamp) {
                $queue->enqueue((int) $timestamp - $seconds);
            }

            return $queue;
        };

        foreach ($class->getStaticPropertyValue('instances') ?? [] as $limiter => $_) {
            $requests->setValue($limiter, array_map($older, $requests->getValue($limiter)));
        }

        $lastCleanup = $class->getStaticPropertyValue('lastCleanup');
        $class->setStaticPropertyValue('lastCleanup', $lastCleanup - $seconds);
    }
}

<?php

/**
 * @noinspection GrazieInspection
 * @noinspection PhpMultipleClassDeclarationsInspection
 */

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\RateLimiter;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use ReflectionClass;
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
        DateTimeImmutable $datetime = new DateTimeImmutable(),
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
     * Create an audit logger that stores calls in an array.
     *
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

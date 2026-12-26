<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\Exceptions\PatternValidationException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Closure;
use Throwable;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use ReflectionReference;

/**
 * GdprProcessor is a Monolog processor that masks sensitive information in log messages
 * according to specified regex patterns and field paths.
 *
 * This class serves as a Monolog adapter, delegating actual masking work to MaskingOrchestrator.
 *
 * @psalm-api
 */
class GdprProcessor implements ProcessorInterface
{
    private readonly MaskingOrchestrator $orchestrator;

    /**
     * The fixed items of a context that is being logged after this processor has masked it, each
     * with the ID of the reference that marks it. See logMasked().
     *
     * @var array<array-key, array{mixed, string|null}>
     */
    private array $maskedItems = [];

    /**
     * @param array<string,string> $patterns Regex pattern => replacement
     * @param array<string,FieldMaskConfig|string> $fieldPaths Dot-notation path => FieldMaskConfig
     * @param array<string,callable(mixed):string> $customCallbacks Dot-notation path => callback
     * @param callable(string,mixed,mixed):void|null $auditLogger Opt. audit logger callback:
     *                                   fn(string $path, mixed $original, mixed $masked)
     * @param int $maxDepth Maximum recursion depth for nested structures (default: 100)
     * @param array<string,string> $dataTypeMasks Type-based masking: type => mask pattern
     * @param array<string,callable(LogRecord):bool> $conditionalRules Conditional masking rules:
     *                                   rule_name => condition_callback
     *
     * @throws InvalidConfigurationException When any parameter is invalid
     */
    public function __construct(
        array $patterns,
        array $fieldPaths = [],
        array $customCallbacks = [],
        $auditLogger = null,
        private readonly int $maxDepth = 100,
        array $dataTypeMasks = [],
        private readonly array $conditionalRules = []
    ) {
        // Validate all constructor parameters using InputValidator
        InputValidator::validateAll(
            $patterns,
            $fieldPaths,
            $customCallbacks,
            $auditLogger,
            $maxDepth,
            $dataTypeMasks,
            $conditionalRules
        );

        // Create orchestrator to handle actual masking work
        $this->orchestrator = new MaskingOrchestrator(
            $patterns,
            $fieldPaths,
            $customCallbacks,
            $auditLogger,
            $maxDepth,
            $dataTypeMasks
        );
    }

    /**
     * Mask a field with the patterns of the processor.
     *
     * Version 1.0.0 documents this method, so it stays for configurations written for that version.
     */
    #[\Deprecated(message: 'Use FieldMaskConfig::useProcessorPatterns() instead')]
    public static function maskWithRegex(): FieldMaskConfig
    {
        return FieldMaskConfig::useProcessorPatterns();
    }

    /**
     * Remove a field from the context.
     *
     * Version 1.0.0 documents this method, so it stays for configurations written for that version.
     */
    #[\Deprecated(message: 'Use FieldMaskConfig::remove() instead')]
    public static function removeField(): FieldMaskConfig
    {
        return FieldMaskConfig::remove();
    }

    /**
     * Replace the value of a field with a fixed text.
     *
     * Version 1.0.0 documents this method, so it stays for configurations written for that version.
     */
    #[\Deprecated(message: 'Use FieldMaskConfig::replace() instead')]
    public static function replaceWith(string $replacement): FieldMaskConfig
    {
        return FieldMaskConfig::replace($replacement);
    }

    /**
     * Create a rate-limited audit logger wrapper.
     *
     * @param callable(string,mixed,mixed):void $auditLogger The underlying audit logger
     * @param string $profile Rate limiting profile: 'strict', 'default', 'relaxed', or 'testing'
     */
    public static function createRateLimitedAuditLogger(
        callable $auditLogger,
        string $profile = 'default'
    ): RateLimitedAuditLogger {
        return RateLimitedAuditLogger::create($auditLogger, $profile);
    }

    /**
     * Create a simple audit logger that logs to an array (useful for testing).
     *
     * @param array<array-key, mixed> $logStorage Reference to array for storing logs
     * @psalm-param array<array{
     *     path: string, original: mixed, masked: mixed, timestamp?: int
     * }> $logStorage
     * @psalm-param-out array<array{
     *     path: string, original: mixed, masked: mixed, timestamp?: int
     * }> $logStorage
     * @phpstan-param-out array<array-key, mixed> $logStorage
     * @param bool $rateLimited Whether to apply rate limiting (default: false for testing)
     *
     * @psalm-return RateLimitedAuditLogger|Closure(string, mixed, mixed):void
     */
    public static function createArrayAuditLogger(
        array &$logStorage,
        bool $rateLimited = false
    ): Closure|RateLimitedAuditLogger {
        $logger = static function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$logStorage): void {
            $logStorage[] = [
                'path' => $path,
                'original' => $original,
                'masked' => $masked,
                'timestamp' => time(),
            ];
        };

        return $rateLimited ? RateLimitedAuditLogger::create($logger, 'testing') : $logger;
    }

    /**
     * Process a log record to mask sensitive information.
     *
     * Field paths and callbacks address the context. The extra data that other processors add is
     * masked with the patterns and data type masks. Monolog runs the processor that was pushed
     * last first, so push this one before the processors whose output it has to mask.
     *
     * @param LogRecord $record The log record to process
     * @return LogRecord The processed log record with masked message, context and extra data
     */
    #[\Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        // Check conditional rules first - if any rule returns false, skip masking
        if (!$this->shouldApplyMasking($record)) {
            return $record;
        }

        // Delegate to orchestrator
        $masked = $this->alreadyMasked($record->context);
        $result = $this->orchestrator->process(
            $record->message,
            array_diff_key($record->context, $masked)
        );

        $context = $result['context'] + $masked;

        return $record->with(
            message: $result['message'],
            // In the order of the record, so that a list stays a list
            context: array_replace(array_intersect_key($record->context, $context), $context),
            extra: $this->orchestrator->getRecursiveProcessor()->processContext(
                $record->extra,
                root: 'extra'
            )
        );
    }

    /**
     * Log a context that this processor has masked before.
     *
     * The channel often runs the same processor. A callback would then get its own result, and one
     * that hashes would give the same user two pseudonyms. Values that change on the way to the
     * channel, or that are added there, are masked as usual. So are values with an object or a
     * reference, because their content can change without a trace. GdprLogMiddleware logs this way.
     *
     * The items that $log receives are references. This marks them, because a pseudonym can equal
     * the real value in another entry that is written in the meantime. A copy of the context keeps
     * the marks. When they are lost, the values are only masked again.
     *
     * @param array<array-key, mixed> $context
     * @param callable(array<array-key, mixed>): void $log Writes the entry with the given context
     */
    public function logMasked(array $context, callable $log): void
    {
        $previous = $this->maskedItems;
        $marked = [];

        foreach ($context as $key => $value) {
            if (self::isFixed($context, $key, $this->maxDepth)) {
                $marked[$key] = $value;
                $context[$key] = &$marked[$key];
                $this->maskedItems[$key] = [$value, self::referenceId($context, $key)];
            }
        }

        try {
            $log($context);
        } finally {
            $this->maskedItems = $previous;
        }
    }

    /**
     * Get the items of a context that came from logMasked() and are still the same.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function alreadyMasked(array $context): array
    {
        $masked = [];

        foreach ($this->maskedItems as $key => [$value, $id]) {
            if (
                array_key_exists($key, $context)
                && $context[$key] === $value
                && self::referenceId($context, $key) === $id
            ) {
                $masked[$key] = $value;
            }
        }

        return $masked;
    }

    /**
     * Check that an item cannot change from outside: it holds no object and no reference.
     *
     * An array below the depth limit is no result of this processor. It is not searched, because
     * thousands of levels would crash PHP.
     *
     * @param array<array-key, mixed> $items
     */
    private static function isFixed(array $items, int|string $key, int $levels): bool
    {
        $value = $items[$key];

        if (is_object($value) || self::referenceId($items, $key) !== null) {
            return false;
        }

        return !is_array($value) || $levels > 0 && array_all(
            array_keys($value),
            static fn(int|string $inner): bool => self::isFixed($value, $inner, $levels - 1)
        );
    }

    /**
     * Get the ID that all copies of a reference share, or null when the item is none.
     *
     * @param array<array-key, mixed> $items
     */
    private static function referenceId(array $items, int|string $key): ?string
    {
        return ReflectionReference::fromArrayElement($items, $key)?->getId();
    }

    /**
     * Check if masking should be applied based on conditional rules.
     */
    private function shouldApplyMasking(LogRecord $record): bool
    {
        // If no conditional rules are defined, always apply masking
        if ($this->conditionalRules === []) {
            return true;
        }

        // All conditional rules must return true for masking to be applied
        foreach ($this->conditionalRules as $ruleName => $ruleCallback) {
            try {
                if (!$ruleCallback($record)) {
                    // Log which rule prevented masking
                    $this->orchestrator->audit(
                        'conditional_skip',
                        $ruleName,
                        'Masking skipped due to conditional rule'
                    );

                    return false;
                }
            } catch (Throwable $e) {
                // If a rule throws an exception, log it and default to applying masking
                $sanitized = SecuritySanitizer::sanitizeErrorMessage($e->getMessage());
                $this->orchestrator->audit(
                    'conditional_error',
                    $ruleName,
                    'Rule error: ' . $sanitized
                );

                continue;
            }
        }

        return true;
    }

    /**
     * Mask the JSON inside a string and then the whole string with all patterns.
     */
    public function regExpMessage(string $message = ''): string
    {
        return $this->orchestrator->regExpMessage($message);
    }

    /**
     * Mask all strings in an array with the patterns. What lies below the maximum depth is
     * replaced.
     *
     * @param array<mixed>|string $data
     * @param int $currentDepth Current recursion depth
     * @return array<mixed>|string
     */
    public function recursiveMask(array|string $data, int $currentDepth = 0): array|string
    {
        return $this->orchestrator->recursiveMask($data, $currentDepth);
    }

    /**
     * Mask a string using all regex patterns.
     *
     * Delegates to the orchestrator so there is a single pattern-application
     * implementation, in which a failing pattern cannot void the masking performed by the
     * others. JSON inside the string is not decoded.
     */
    public function maskMessage(string $value = ''): string
    {
        return $this->orchestrator->applyPatterns($value);
    }

    /**
     * Set the audit logger callable.
     *
     * @param callable(string,mixed,mixed):void|null $auditLogger
     */
    public function setAuditLogger(?callable $auditLogger): void
    {
        $this->orchestrator->setAuditLogger($auditLogger);
    }

    /**
     * Get the underlying orchestrator for direct access.
     */
    public function getOrchestrator(): MaskingOrchestrator
    {
        return $this->orchestrator;
    }

    /**
     * Validate an array of patterns for security and syntax.
     *
     * @param array<string, string> $patterns Array of regex pattern => replacement
     *
     * @throws PatternValidationException When patterns are invalid
     */
    public static function validatePatternsArray(array $patterns): void
    {
        try {
            new PatternValidator()->validateAllPatterns($patterns);
        } catch (InvalidRegexPatternException $e) {
            throw PatternValidationException::forMultiplePatterns(
                ['validation_error' => $e->getMessage()],
                $e
            );
        }
    }

    /**
     * Get default GDPR regex patterns for common sensitive data types.
     *
     * @return array<string, string>
     */
    public static function getDefaultPatterns(): array
    {
        return DefaultPatterns::get();
    }
}

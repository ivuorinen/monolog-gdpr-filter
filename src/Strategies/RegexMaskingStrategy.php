<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Strategies;

use Throwable;
use Monolog\LogRecord;
use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\ObjectMasker;

/**
 * Regex-based masking strategy.
 *
 * Applies regex pattern matching to mask sensitive data based on patterns.
 * Supports multiple patterns with corresponding replacements.
 *
 * @api
 */
class RegexMaskingStrategy extends AbstractMaskingStrategy
{
    /**
     * Nested data below this level is redacted, as in the processor.
     */
    private const int MAX_DEPTH = 100;

    /**
     * Write text the way patterns are written, and never fail on a single value.
     */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Applies the patterns. The strategy had its own copy, which returned values with malformed
     * UTF-8 unmasked long after the processor had learned to handle them.
     */
    private readonly MaskingOrchestrator $core;

    /**
     * @param array<string, string> $patterns Array of regex pattern => replacement pairs
     * @param array<string> $includePaths Optional field paths to include (empty = all paths)
     * @param array<string> $excludePaths Optional field paths to exclude
     * @param int $priority Strategy priority (default: 60)
     */
    public function __construct(
        private readonly array $patterns,
        private readonly array $includePaths = [],
        private readonly array $excludePaths = [],
        int $priority = 60
    ) {
        parent::__construct($priority, [
            'patterns' => $patterns,
            'include_paths' => $includePaths,
            'exclude_paths' => $excludePaths,
        ]);

        $this->validatePatterns();
        $this->core = new MaskingOrchestrator($patterns);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function mask(mixed $value, string $path, LogRecord $logRecord): mixed
    {
        try {
            return $this->maskValue($value);
        } catch (Throwable $throwable) {
            throw MaskingOperationFailedException::regexMaskingFailed(
                implode(', ', array_keys($this->patterns)),
                get_debug_type($value),
                $throwable->getMessage(),
                $throwable
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function shouldApply(mixed $value, string $path, LogRecord $logRecord): bool
    {
        // Check exclude paths first
        foreach ($this->excludePaths as $excludePath) {
            if ($this->pathMatches($path, $excludePath)) {
                return false;
            }
        }

        // If include paths are specified, check them
        if ($this->includePaths !== []) {
            $included = array_any(
                $this->includePaths,
                fn(string $includePath): bool => $this->pathMatches(
                    $path,
                    $includePath
                )
            );
            if (!$included) {
                return false;
            }
        }

        // Ask the masking itself. A separate check can miss what the masking would have changed.
        try {
            return $this->maskValue($value) !== $value;
        } catch (MaskingOperationFailedException) {
            // Only a resource gets here. It holds no text, and formatters write just its type.
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getName(): string
    {
        $patternCount = count($this->patterns);
        return sprintf('Regex Pattern Masking (%d patterns)', $patternCount);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function validate(): bool
    {
        if ($this->patterns === []) {
            return false;
        }

        try {
            $this->validatePatterns();
            return true;
        } catch (InvalidRegexPatternException) {
            return false;
        }
    }

    /**
     * Mask a value of any type.
     *
     * Integers, floats, booleans and null are matched in their string form.
     *
     * @throws MaskingOperationFailedException When the value is a resource
     */
    private function maskValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->maskStructure($value);
        }

        if (is_object($value)) {
            $masked = (new ObjectMasker())->mask(
                $value,
                fn(string $text): string => $this->core->applyPatterns($text),
                fn(array $data): array => (array) $this->maskStructure($data)
            );

            return is_array($masked) ? (object) $masked : $masked;
        }

        return $this->maskScalar($value, $this->patterns);
    }

    /**
     * @param array<string, string> $patterns
     * @throws MaskingOperationFailedException When the value is a resource
     */
    private function maskScalar(mixed $value, array $patterns): mixed
    {
        $text = $this->valueToString($value);
        $masked = $this->core->applyPatterns($text, $patterns);

        return $masked === $text ? $value : $this->preserveValueType($value, $masked);
    }

    /**
     * Mask an array, item by item and in its JSON form.
     *
     * The JSON form alone is not enough. One value that JSON cannot express kept the whole array
     * unmasked. It is still needed for patterns that include a key, like /"email":"[^"]+"/.
     *
     * When an item matches, each pattern goes through both steps before the next one starts. A
     * later pattern could otherwise change a value before an earlier one has seen its key.
     *
     * @param array<mixed> $data
     * @return mixed An array, or a string when a pattern has broken the JSON syntax
     */
    private function maskStructure(array $data): mixed
    {
        $steps = $this->maskItems($data, 0, $this->patterns) === $data
            ? [$this->patterns]
            : array_chunk($this->patterns, 1, true);
        $result = $data;

        foreach ($steps as $patterns) {
            if (!is_array($result)) {
                $result = $this->core->applyPatterns((string) $result, $patterns);
                continue;
            }

            $result = $this->maskItems($result, 0, $patterns);
            $json = (string) json_encode($result, self::JSON_FLAGS);
            $maskedJson = $this->core->applyPatterns($json, $patterns);

            if ($maskedJson !== $json) {
                $result = $this->preserveValueType($data, $maskedJson);
            }
        }

        return $result;
    }

    /**
     * Mask the strings, numbers and objects in an array.
     *
     * @param array<mixed> $data
     * @param array<string, string> $patterns
     * @return array<mixed>
     */
    private function maskItems(array $data, int $depth, array $patterns): array
    {
        if ($data !== [] && $depth >= self::MAX_DEPTH) {
            return [MaskConstants::MASK_REDACTED];
        }

        return array_map(fn(mixed $item): mixed => match (true) {
            is_array($item) => $this->maskItems($item, $depth + 1, $patterns),
            is_object($item) => (new ObjectMasker())->mask(
                $item,
                fn(string $text): string => $this->core->applyPatterns($text, $patterns),
                fn(array $plain): array => $this->maskItems($plain, $depth + 1, $patterns)
            ),
            is_string($item), is_int($item), is_float($item) => $this->maskScalar($item, $patterns),
            default => $item,
        }, $data);
    }

    /**
     * Validate all regex patterns.
     *
     * @throws InvalidRegexPatternException
     */
    private function validatePatterns(): void
    {
        foreach (array_keys($this->patterns) as $pattern) {
            $this->validateSinglePattern($pattern);
        }
    }

    /**
     * Validate a single regex pattern.
     *
     * @param string $pattern The pattern to validate
     *
     * @throws InvalidRegexPatternException
     */
    private function validateSinglePattern(string $pattern): void
    {
        // Test pattern compilation by attempting a match
        /** @psalm-suppress ArgumentTypeCoercion - Pattern validated during construction */
        $testResult = @preg_match($pattern, '');

        if ($testResult === false) {
            $error = preg_last_error();
            throw InvalidRegexPatternException::compilationFailed($pattern, $error);
        }

        // Basic ReDoS detection - look for potentially dangerous patterns
        if ($this->detectReDoSRisk($pattern)) {
            throw InvalidRegexPatternException::redosVulnerable(
                $pattern,
                'Pattern contains potentially catastrophic backtracking sequences'
            );
        }
    }

    /**
     * Basic ReDoS (Regular Expression Denial of Service) risk detection.
     *
     * @param string $pattern The pattern to analyze
     * @return bool True if pattern appears to have ReDoS risk
     */
    private function detectReDoSRisk(string $pattern): bool
    {
        // Look for common ReDoS patterns
        $riskyPatterns = [
            '/\([^)]*\+[^)]*\)[*+]/',           // (x+)+ or (x+)*
            '/\([^)]*\*[^)]*\)[*+]/',           // (x*)+ or (x*)*
            '/\([^)]*\+[^)]*\)\{[0-9,]+\}/',    // (x+){n,m}
            '/\([^)]*\*[^)]*\)\{[0-9,]+\}/',    // (x*){n,m}
            '/\(\.\*\s*\|\s*\.\*\)/',           // (.*|.*) - identical alternations
            '/\(\.\+\s*\|\s*\.\+\)/',           // (.+|.+) - identical alternations
            // Multiple overlapping alternations with *
            '/\([a-zA-Z0-9]+(\s*\|\s*[a-zA-Z0-9]+){2,}\)\*/',
            // Multiple overlapping alternations with +
            '/\([a-zA-Z0-9]+(\s*\|\s*[a-zA-Z0-9]+){2,}\)\+/',
        ];
        return array_any(
            $riskyPatterns,
            fn(string $riskyPattern): bool => preg_match($riskyPattern, $pattern) === 1
        );
    }
}

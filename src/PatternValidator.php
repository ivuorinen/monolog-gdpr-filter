<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Error;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;

/**
 * Validates regex patterns for safety and correctness.
 *
 * This class provides pattern validation with ReDoS (Regular Expression Denial of Service)
 * protection and caching for improved performance.
 *
 * @api
 */
final class PatternValidator
{
    /**
     * Instance cache for compiled regex patterns.
     * @var array<string, bool>
     */
    private array $instanceCache = [];

    /**
     * Upper bound on validation-cache entries, so neither cache grows without limit
     * in a long-running worker process.
     */
    private const int MAX_CACHE_ENTRIES = 1000;

    /**
     * Static cache for compiled regex patterns (for backward compatibility).
     * @var array<string, bool>
     */
    private static array $validPatternCache = [];

    /**
     * Dangerous pattern checks.
     * @var list<non-empty-string>
     */
    private static array $dangerousPatterns = [
        // Nested quantifiers (classic ReDoS patterns)
        '/\([^)]*\+[^)]*\)\+/',     // (a+)+ pattern
        '/\([^)]*\*[^)]*\)\*/',     // (a*)* pattern
        '/\([^)]*\+[^)]*\)\*/',     // (a+)* pattern
        '/\([^)]*\*[^)]*\)\+/',     // (a*)+ pattern

        // Alternation with overlapping patterns
        '/\([^|)]*\|[^|)]*\)\*/',   // (a|a)* pattern
        '/\([^|)]*\|[^|)]*\)\+/',   // (a|a)+ pattern

        // Complex nested structures
        '/\(\([^)]*\+[^)]*\)[^)]*\)\+/',  // ((a+)...)+ pattern

        // Character classes with nested quantifiers
        '/\([^)]*\[[^\]]*\][^)]*\)\*/', // ([a-z])* pattern
        '/\([^)]*\[[^\]]*\][^)]*\)\+/', // ([a-z])+ pattern

        // Lookahead/lookbehind with quantifiers
        '/\(\?\=[^)]*\)\([^)]*\)\+/', // (?=...)(...)+
        '/\(\?\<[^)]*\)\([^)]*\)\+/', // (?<...)(...)+

        // Dot with dangerous quantifiers
        '/\(\.\*\)\+/',             // (.*)+ pattern
        '/\(\.\+\)\*/',             // (.+)* pattern

        // Legacy dangerous patterns (keeping for backward compatibility)
        '/\(\?.*\*.*\+/',           // (?:...*...)+
        '/\(.*\*.*\).*\*/',         // (...*...).*

        // Overlapping alternation patterns - catastrophic backtracking
        '/\(\.\*\s*\|\s*\.\*\)/',   // (.*|.*) pattern - identical alternations
        '/\(\.\+\s*\|\s*\.\+\)/',   // (.+|.+) pattern - identical alternations

        // Multiple alternations with overlapping/expanding strings causing exponential backtracking
        // Matches patterns like (a|ab|abc|abcd)* where alternatives overlap/extend each other
        '/\([a-zA-Z0-9]+(\s*\|\s*[a-zA-Z0-9]+){2,}\)\*/',
        '/\([a-zA-Z0-9]+(\s*\|\s*[a-zA-Z0-9]+){2,}\)\+/',
    ];

    /**
     * A repeated group in which every part is optional or repeated itself, one without a limit.
     *
     * Examples are (a+)+$ and (\w+\s?){2,}$.
     *
     * Such a group has no fixed character that marks where one iteration ends, so PCRE tries
     * every way to split the subject. A group with a fixed part, like (?:\.\w+)+, is not matched.
     * Neither is a group at the end of a pattern: nothing after it can fail and start the search.
     */
    private const string CATASTROPHIC_GROUP = '/\((?:\?:)?'
        . '(?=(?:\[\^?\]?[^\]]*\]|[^()\[\]])*?(?:[*+]|\{\d+,\}))'
        . '(?:(?:\[\^?\]?[^\]]*\]|[^()\[\]|*+?{}])(?:[*+?]|\{\d+,\d*\})\??)+'
        . '\)(?:[*+]|\{\d+,\})(?!\??[^\w\s][a-zA-Z]*$)/';

    /**
     * Closing delimiters that differ from the opening one.
     */
    private const array BRACKET_DELIMITERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * Create a new PatternValidator instance.
     */
    public function __construct()
    {
        // Instance cache starts empty
    }

    /**
     * Static factory method.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Clear the instance cache.
     */
    public function clearInstanceCache(): void
    {
        $this->instanceCache = [];
    }

    /**
     * Validate that a regex pattern is safe and well-formed.
     */
    public function validate(string $pattern): bool
    {
        // Check instance cache first
        if (isset($this->instanceCache[$pattern])) {
            return $this->instanceCache[$pattern];
        }

        $isValid = $this->performValidation($pattern);
        self::rememberIn($this->instanceCache, $pattern, $isValid);

        return $isValid;
    }

    /**
     * Record a validation result, bounding the cache.
     *
     * Callers may validate attacker- or config-supplied patterns, and under a
     * long-running worker (Octane, RoadRunner, Swoole) an unbounded cache would grow
     * for the worker's whole lifetime. Oldest entries are dropped first.
     *
     * @param array<string, bool> $cache
     */
    private static function rememberIn(array &$cache, string $pattern, bool $isValid): void
    {
        if (count($cache) >= self::MAX_CACHE_ENTRIES) {
            $cache = array_slice($cache, intdiv(self::MAX_CACHE_ENTRIES, 2), null, true);
        }

        $cache[$pattern] = $isValid;
    }

    /**
     * Pre-validate patterns for better runtime performance.
     *
     * @param array<string, string> $patterns
     */
    public function cacheAllPatterns(array $patterns): void
    {
        foreach (array_keys($patterns) as $pattern) {
            $this->instanceCache[$pattern] ??= $this->validate($pattern);
        }
    }

    /**
     * Validate all patterns for security before use.
     *
     * @param array<string, string> $patterns
     * @throws InvalidRegexPatternException If any pattern is invalid or unsafe
     */
    public function validateAllPatterns(array $patterns): void
    {
        foreach (array_keys($patterns) as $pattern) {
            if (!$this->validate($pattern)) {
                throw InvalidRegexPatternException::forPattern(
                    $pattern,
                    'Pattern failed validation or is potentially unsafe'
                );
            }
        }
    }

    /**
     * Get the instance cache.
     *
     * @return array<string, bool>
     */
    public function getInstanceCache(): array
    {
        return $this->instanceCache;
    }

    /**
     * Trigger a deprecation notice for a pattern that can take exponential time.
     *
     * Such patterns were always accepted, except for the shapes that validate() knows, and an
     * exception would stop an application that works. Nothing leaks in the meantime: a value is
     * redacted when PCRE gives up on it.
     *
     * @internal Shared by the classes that accept patterns
     */
    public static function reportExponentialPattern(string $pattern): void
    {
        if (preg_match(self::CATASTROPHIC_GROUP, self::withoutHarmlessSyntax($pattern)) !== 1) {
            return;
        }

        trigger_error(
            sprintf(
                'The pattern %s can take exponential time on text that it does not match. '
                    . 'The next major version will reject it.',
                $pattern
            ),
            E_USER_DEPRECATED
        );
    }

    /**
     * Reduce a pattern to the syntax that matters for backtracking.
     *
     * An escaped character is a literal, whatever it looks like. A possessive quantifier such as
     * ++ never gives characters back, so it is the cure for backtracking and not a sign of it.
     */
    private static function withoutHarmlessSyntax(string $pattern): string
    {
        return (string) preg_replace(
            ['/\\\\./s', '/(?:[*+?]|\{\d*,?\d*\})\+/'],
            ['x', ''],
            $pattern
        );
    }

    /**
     * Perform the actual validation logic.
     */
    private function performValidation(string $pattern): bool
    {
        if (strlen($pattern) < 3) {
            return false;
        }

        // Check for basic regex structure
        $lastDelimPos = strrpos($pattern, self::BRACKET_DELIMITERS[$pattern[0]] ?? $pattern[0]);

        // Consolidated validation checks - return false if any basic check fails
        if (
            $lastDelimPos === false
            || $lastDelimPos === 0
            || $this->checkDangerousPattern($pattern)
        ) {
            return false;
        }

        // Test if the pattern is valid by trying to compile it
        return $this->testPatternCompilation($pattern);
    }

    /**
     * Check if a pattern contains dangerous constructs that could cause ReDoS.
     */
    private function checkDangerousPattern(string $pattern): bool
    {
        $reduced = self::withoutHarmlessSyntax($pattern);

        return array_any(
            self::$dangerousPatterns,
            fn(string $dangerousPattern): bool => preg_match($dangerousPattern, $reduced) === 1
        );
    }

    /**
     * Test if the pattern compiles successfully.
     */
    private function testPatternCompilation(string $pattern): bool
    {
        set_error_handler(
            /**
             * @return true
             */
            static fn(): bool => true
        );

        try {
            /** @psalm-suppress ArgumentTypeCoercion */
            $result = preg_match($pattern, '');
            return $result !== false;
        } catch (Error) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    // =========================================================================
    // DEPRECATED STATIC METHODS - Use instance methods instead
    // =========================================================================
    /**
     * Clear the pattern validation cache (useful for testing).
     */
    #[\Deprecated(message: 'Use instance method clearInstanceCache() instead')]
    public static function clearCache(): void
    {
        self::$validPatternCache = [];
    }

    /**
     * Validate that a regex pattern is safe and well-formed.
     * This helps prevent regex injection and ReDoS attacks.
     */
    #[\Deprecated(message: 'Use instance method validate() instead')]
    public static function isValid(string $pattern): bool
    {
        // Check cache first
        if (isset(self::$validPatternCache[$pattern])) {
            return self::$validPatternCache[$pattern];
        }

        $validator = new self();
        $isValid = $validator->performValidation($pattern);

        self::rememberIn(self::$validPatternCache, $pattern, $isValid);
        return $isValid;
    }

    /**
     * Pre-validate patterns during construction for better runtime performance.
     *
     * @param array<string, string> $patterns
     */
    #[\Deprecated(message: 'Use instance method cacheAllPatterns() instead')]
    public static function cachePatterns(array $patterns): void
    {
        $instance = new self();
        foreach (array_keys($patterns) as $pattern) {
            if (!isset(self::$validPatternCache[$pattern])) {
                self::rememberIn(self::$validPatternCache, $pattern, $instance->validate($pattern));
            }
        }
    }

    /**
     * Validate all patterns for security before use.
     * This method can be called to validate patterns before creating a processor.
     *
     * @param array<string, string> $patterns
     * @throws InvalidRegexPatternException If any pattern is invalid or unsafe
     */
    #[\Deprecated(message: 'Use instance method validateAllPatterns() instead')]
    public static function validateAll(array $patterns): void
    {
        $instance = new self();
        foreach (array_keys($patterns) as $pattern) {
            if (!$instance->validate($pattern)) {
                throw InvalidRegexPatternException::forPattern(
                    $pattern,
                    'Pattern failed validation or is potentially unsafe'
                );
            }
        }
    }

    /**
     * Get the current pattern cache.
     *
     * @return array<string, bool>
     */
    #[\Deprecated(message: 'Use instance method getInstanceCache() instead')]
    public static function getCache(): array
    {
        return self::$validPatternCache;
    }
}

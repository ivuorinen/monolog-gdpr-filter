<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Error;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;

/**
 * Validates regex patterns for safety and correctness.
 *
 * This class provides pattern validation with ReDoS (Regular Expression Denial of Service)
 * protection.
 *
 * @api
 */
final class PatternValidator
{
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
     * Validate that a regex pattern is safe and well-formed.
     */
    public function validate(string $pattern): bool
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
     * Say why validate() refuses a pattern.
     *
     * Many patterns that can be slow are correct otherwise. Their author needs to know what to
     * change, not to look for a syntax error.
     */
    public function describeProblem(string $pattern): string
    {
        return $this->testPatternCompilation($pattern) && $this->checkDangerousPattern($pattern)
            ? 'The pattern can be slow. Replace * and + by a limit such as {0,200}, or add a + to '
                . 'make them possessive'
            : 'Invalid regex pattern syntax';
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
}

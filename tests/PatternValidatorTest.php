<?php

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Ivuorinen\MonologGdprFilter\PatternValidator;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Test PatternValidator functionality.
 *
 * @api
 */
#[CoversClass(PatternValidator::class)]
class PatternValidatorTest extends TestCase
{
    /**
     * @return string[][]
     *
     * @psalm-return array{
     *     'simple digits': array{pattern: TestConstants::PATTERN_DIGITS},
     *     'email pattern': array{pattern: '/[a-z]+@[a-z]+\.[a-z]+/'},
     *     'phone pattern': array{pattern: '/\+?\d{1,3}[\s-]?\d{3}[\s-]?\d{4}/'},
     *     'ssn pattern': array{pattern: TestConstants::PATTERN_SSN_FORMAT},
     *     'word boundary': array{pattern: '/\b\w+\b/'},
     *     'case insensitive': array{pattern: '/test/i'},
     *     multiline: array{pattern: '/^test$/m'},
     *     unicode: array{pattern: '/\p{L}+/u'}
     * }
     */
    public static function validPatternProvider(): array
    {
        return [
            'simple digits' => ['pattern' => TestConstants::PATTERN_DIGITS],
            'email pattern' => ['pattern' => '/[a-z]+@[a-z]+\.[a-z]+/'],
            'phone pattern' => ['pattern' => '/\+?\d{1,3}[\s-]?\d{3}[\s-]?\d{4}/'],
            'ssn pattern' => ['pattern' => TestConstants::PATTERN_SSN_FORMAT],
            'word boundary' => ['pattern' => '/\b\w+\b/'],
            'case insensitive' => ['pattern' => '/test/i'],
            'multiline' => ['pattern' => '/^test$/m'],
            'unicode' => ['pattern' => '/\p{L}+/u'],
        ];
    }

    /**
     * @return string[][]
     *
     * @psalm-return array{
     *     'no delimiters': array{pattern: 'test'},
     *     unclosed: array{pattern: TestConstants::PATTERN_INVALID_UNCLOSED},
     *     empty: array{pattern: '//'},
     *     'invalid bracket': array{pattern: '/[invalid/'},
     *     recursive: array{pattern: TestConstants::PATTERN_RECURSIVE},
     *     'named recursion': array{pattern: TestConstants::PATTERN_NAMED_RECURSION},
     *     'nested quantifiers': array{pattern: TestConstants::PATTERN_REDOS_VULNERABLE},
     *     'invalid unicode': array{pattern: '/\x{10000000}/'}
     * }
     */
    public static function invalidPatternProvider(): array
    {
        return [
            'no delimiters' => ['pattern' => 'test'],
            'unclosed' => ['pattern' => TestConstants::PATTERN_INVALID_UNCLOSED],
            'empty' => ['pattern' => '//'],
            'invalid bracket' => ['pattern' => '/[invalid/'],
            'recursive' => ['pattern' => TestConstants::PATTERN_RECURSIVE],
            'named recursion' => ['pattern' => TestConstants::PATTERN_NAMED_RECURSION],
            'nested quantifiers' => ['pattern' => TestConstants::PATTERN_REDOS_VULNERABLE],
            'invalid unicode' => ['pattern' => '/\x{10000000}/'],
        ];
    }

    // =========================================================================
    // INSTANCE METHOD TESTS
    // =========================================================================

    #[Test]
    public function validateReturnsTrueForValidPattern(): void
    {
        $validator = new PatternValidator();

        $this->assertTrue($validator->validate(TestConstants::PATTERN_DIGITS));
        $this->assertTrue($validator->validate('/[a-z]+/i'));
        $this->assertTrue($validator->validate(TestConstants::PATTERN_VALID_SIMPLE));
    }

    #[Test]
    public function validateReturnsFalseForInvalidPattern(): void
    {
        $validator = new PatternValidator();

        $this->assertFalse($validator->validate('invalid'));
        $this->assertFalse($validator->validate(TestConstants::PATTERN_INVALID_UNCLOSED));
        $this->assertFalse($validator->validate('//'));
    }

    #[Test]
    public function validateReturnsFalseForDangerousPatterns(): void
    {
        $validator = new PatternValidator();

        $this->assertFalse($validator->validate(TestConstants::PATTERN_RECURSIVE));
        $this->assertFalse($validator->validate(TestConstants::PATTERN_NAMED_RECURSION));
        $this->assertFalse($validator->validate(TestConstants::PATTERN_REDOS_VULNERABLE));
    }

    #[Test]
    public function validateAllPatternsThrowsForInvalidPattern(): void
    {
        $validator = new PatternValidator();

        $this->expectException(InvalidRegexPatternException::class);
        $this->expectExceptionMessageIsOrContains(
            'Pattern failed validation or is potentially unsafe'
        );

        $validator->validateAllPatterns(['invalid_pattern' => 'mask']);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function validateAllPatternsPassesForValidPatterns(): void
    {
        // Void validator: passing means not throwing. Declared explicitly rather than
        // faked with a vacuous assertion; rejection is covered by the matching negative tests.
        $validator = new PatternValidator();
        $patterns = [
            TestConstants::PATTERN_SSN_FORMAT => 'SSN',
            '/[a-z]+@[a-z]+\.[a-z]+/' => 'Email',
        ];

        // Should not throw
        $validator->validateAllPatterns($patterns);
    }

    #[Test]
    public function validateAllPatternsThrowsForDangerousPattern(): void
    {
        $validator = new PatternValidator();

        $this->expectException(InvalidRegexPatternException::class);

        $validator->validateAllPatterns([TestConstants::PATTERN_RECURSIVE => 'mask']);
    }

    #[Test]
    #[DataProvider('validPatternProvider')]
    public function validateAcceptsVariousValidPatterns(string $pattern): void
    {
        $validator = new PatternValidator();

        $this->assertTrue($validator->validate($pattern));
    }

    #[Test]
    #[DataProvider('invalidPatternProvider')]
    public function validateRejectsVariousInvalidPatterns(string $pattern): void
    {
        $validator = new PatternValidator();

        $this->assertFalse($validator->validate($pattern));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function catastrophicPatternProvider(): array
    {
        return [
            'nested plus' => [TestConstants::PATTERN_REDOS_VULNERABLE],
            'bracket delimiters' => ['{^(a+)+$}'],
        ];
    }

    #[Test]
    #[DataProvider('catastrophicPatternProvider')]
    public function catastrophicPatternsAreRejected(string $pattern): void
    {
        $this->assertFalse((new PatternValidator())->validate($pattern));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function linearPatternProvider(): array
    {
        return [
            'possessive class' => ['/[A-Z]++/'],
            'possessive dot' => ['/"[^"]*+"/'],
            'possessive inside a repeated group' => ['/(?:x++)y/'],
            'brace delimiters' => ['{\d{4}}'],
            'parenthesis delimiters' => ['(\d{4})i'],
            'escaped quantifier characters' => ['/\(a\+\)\+/'],
            'bounded repeat of a separated group' => ['/(?:\d+\.){3}\d+/'],
            'plus sign in a repeated class' => ['/(?:[ +]?\d{2}){3,}x/'],
        ];
    }

    #[Test]
    #[DataProvider('linearPatternProvider')]
    public function linearPatternsAreAccepted(string $pattern): void
    {
        $this->assertTrue((new PatternValidator())->validate($pattern));
    }

    #[Test]
    public function anEmptyPatternIsInvalidWithoutAWarning(): void
    {
        $this->assertFalse((new PatternValidator())->validate(''));
    }

    /**
     * An author who reads "invalid syntax" about a correct pattern looks for the wrong mistake.
     */
    public function testTheReasonForARefusalTellsSlowFromInvalid(): void
    {
        $validator = new PatternValidator();

        $this->assertSame('Invalid regex pattern syntax', $validator->describeProblem('/[/'));
        $this->assertStringStartsWith(
            'The pattern can be slow.',
            $validator->describeProblem(TestConstants::PATTERN_REDOS_VULNERABLE)
        );
    }
}

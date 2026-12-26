<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\PatternValidator;

/**
 * Test field mask configuration.
 *
 * @api
 */
#[CoversClass(FieldMaskConfig::class)]
#[CoversClass(PatternValidator::class)]
#[CoversMethod(FieldMaskConfig::class, '__construct')]
class FieldMaskConfigTest extends TestCase
{
    public function testMaskRegexConfig(): void
    {
        $config = new FieldMaskConfig(FieldMaskConfig::MASK_REGEX);
        $this->assertSame(FieldMaskConfig::MASK_REGEX, $config->type);
        $this->assertNull($config->replacement);
    }

    public function testRemoveConfig(): void
    {
        $config = new FieldMaskConfig(FieldMaskConfig::REMOVE);
        $this->assertSame(FieldMaskConfig::REMOVE, $config->type);
        $this->assertNull($config->replacement);
    }

    public function testReplaceConfig(): void
    {
        $config = new FieldMaskConfig(FieldMaskConfig::REPLACE, 'MASKED');
        $this->assertSame(FieldMaskConfig::REPLACE, $config->type);
        $this->assertSame('MASKED', $config->replacement);
    }

    /**
     * Pattern and replacement share one public string, joined by "::", which either may contain.
     *
     * @return array<string, array{string, string}>
     */
    public static function joinedPatternProvider(): array
    {
        return [
            'neither' => ['/foo/', 'X'],
            'colons in the pattern' => ['/foo::(\d+)/', 'X'],
            'colons in the replacement' => ['/foo/i', 'A::B'],
            'colons in both' => ['/::1|fe80::/', '::masked::'],
        ];
    }

    #[DataProvider('joinedPatternProvider')]
    public function testPatternAndReplacementSurviveJoiningAndExport(
        string $pattern,
        string $replacement
    ): void {
        $config = FieldMaskConfig::regexMask($pattern, $replacement);

        foreach ([$config, FieldMaskConfig::__set_state($config->toArray())] as $candidate) {
            $this->assertSame($pattern, $candidate->getRegexPattern());
            $this->assertSame($replacement, $candidate->getReplacement());
            $this->assertSame($pattern . '::' . $replacement, $candidate->replacement);
        }
    }

    /**
     * Laravel's config:cache writes the config with var_export() and reads it back.
     */
    public function testConfigSurvivesVarExport(): void
    {
        $configs = [
            FieldMaskConfig::remove(),
            FieldMaskConfig::replace(TestConstants::MASK_REDACTED_PLAIN),
            FieldMaskConfig::useProcessorPatterns(),
            FieldMaskConfig::regexMask('/foo::(\d+)/', 'X'),
        ];

        foreach ($configs as $config) {
            $this->assertStringContainsString(
                'FieldMaskConfig::__set_state(',
                var_export($config, true)
            );
            $this->assertEquals($config, FieldMaskConfig::__set_state(get_object_vars($config)));
        }
    }

    #[IgnoreDeprecations]
    public function testRegexMaskReportsCatastrophicPatterns(): void
    {
        $this->expectUserDeprecationMessageMatches('/exponential time/');

        $rule = FieldMaskConfig::regexMask(TestConstants::PATTERN_REDOS_VULNERABLE);

        $this->assertSame(TestConstants::PATTERN_REDOS_VULNERABLE, $rule->getRegexPattern());
    }

    /**
     * These were accepted before the check existed, so rejecting them would stop an application
     * from starting although the patterns are harmless.
     */
    public function testRegexMaskStillAcceptsRepeatedGroupsWithAFixedPart(): void
    {
        $patterns = ['/(?:\.\w+)+/', '/(?:\w+-)+\w+/', '/(foo|bar|baz)+/', '/([A-Z]{2})+/'];

        foreach ($patterns as $pattern) {
            $this->assertSame($pattern, FieldMaskConfig::regexMask($pattern)->getRegexPattern());
        }
    }

    /**
     * Only the constructor accepts such a rule. The pattern must not swallow the replacement.
     */
    public function testAnInvalidPatternEndsAtTheFirstSeparator(): void
    {
        $rule = new FieldMaskConfig(FieldMaskConfig::MASK_REGEX, '/[/::a::b');

        $this->assertSame('/[/', $rule->getRegexPattern());
        $this->assertSame('a::b', $rule->getReplacement());
    }
}

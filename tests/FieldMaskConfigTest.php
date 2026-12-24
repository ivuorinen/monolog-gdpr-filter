<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

/**
 * Test field mask configuration.
 *
 * @api
 */
#[CoversClass(className: FieldMaskConfig::class)]
#[CoversMethod(className: FieldMaskConfig::class, methodName: '__construct')]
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
}

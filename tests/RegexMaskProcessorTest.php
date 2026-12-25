<?php

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

/**
 * Test regex mask processor functionality.
 *
 * @api
 */
#[CoversClass(GdprProcessor::class)]
#[CoversMethod(GdprProcessor::class, '__construct')]
#[CoversMethod(GdprProcessor::class, '__invoke')]
#[CoversMethod(DefaultPatterns::class, 'get')]
#[CoversMethod(GdprProcessor::class, 'maskMessage')]
#[CoversMethod(GdprProcessor::class, 'recursiveMask')]
#[CoversMethod(GdprProcessor::class, 'regExpMessage')]
class RegexMaskProcessorTest extends TestCase
{
    use TestHelpers;

    private GdprProcessor $processor;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $patterns = [
            "/\b\d{6}[-+A]?\d{3}[A-Z]\b/u" => Mask::MASK_MASKED,
        ];
        $fieldPaths = [
            TestConstants::FIELD_USER_SSN => self::GDPR_REPLACEMENT,
            "order.total" => FieldMaskConfig::useProcessorPatterns(),
        ];
        $this->processor = new GdprProcessor($patterns, $fieldPaths);
    }

    public function testRemoveFieldRemovesKey(): void
    {
        $patterns = DefaultPatterns::get();
        $fieldPaths = [TestConstants::FIELD_USER_SSN => FieldMaskConfig::remove()];
        $processor = new GdprProcessor($patterns, $fieldPaths);
        $record = $this->logEntry()->with(
            message: "Remove SSN",
            context: ["user" => ["ssn" => self::TEST_HETU, "name" => TestConstants::NAME_FIRST]],
        );
        $result = ($processor)($record)->toArray();
        $this->assertArrayNotHasKey("ssn", $result["context"]["user"]);
        $this->assertSame(TestConstants::NAME_FIRST, $result["context"]["user"]["name"]);
    }

    public function testValidRegexPatternsWorkCorrectly(): void
    {
        // Test that valid regex patterns work correctly
        $validPatterns = [
            TestConstants::PATTERN_TEST => 'REPLACED',
            TestConstants::PATTERN_DIGITS => 'NUMBER',
        ];

        $processor = new GdprProcessor($validPatterns);
        $this->assertInstanceOf(GdprProcessor::class, $processor);

        // Test that the patterns actually work
        $result = $processor->regExpMessage('test 123');
        $this->assertStringContainsString('REPLACED', $result);
        $this->assertStringContainsString('NUMBER', $result);
    }

    public function testHetuMasking(): void
    {
        $testHetu = [self::TEST_HETU, "131052+308T", "131052A308T"];
        foreach ($testHetu as $hetu) {
            $record = $this->logEntry()->with(message: 'ID: ' . $hetu);
            $result = ($this->processor)($record)->toArray();
            $this->assertSame("ID: " . Mask::MASK_MASKED, $result[TestConstants::FIELD_MESSAGE]);
        }
    }

    public function testReplacesContextUserSsnWithCustomReplacement(): void
    {
        $record = $this->logEntry()->with(
            message: "Login",
            context: ["user" => ["ssn" => self::TEST_HETU]],
        );
        $result = ($this->processor)($record)->toArray();
        $this->assertSame(self::GDPR_REPLACEMENT, $result["context"]["user"]["ssn"]);
    }

    public function testMasksOrderTotalUsingRegexWhenReplacementIsEmpty(): void
    {
        $record = $this->logEntry()->with(
            message: "Order created",
            context: ["order" => ["total" => self::TEST_HETU . " €150"]],
        );
        $result = ($this->processor)($record)->toArray();
        $this->assertSame(Mask::MASK_MASKED . " €150", $result["context"]["order"]["total"]);
    }

    public function testNoMaskingWhenPatternDoesNotMatch(): void
    {
        $record = $this->logEntry()->with(
            message: "No sensitive data here",
            context: ["user" => ["ssn" => "not-a-hetu"]],
        );
        $result = ($this->processor)($record)->toArray();
        $this->assertSame("No sensitive data here", $result[TestConstants::FIELD_MESSAGE]);
        $this->assertSame(self::GDPR_REPLACEMENT, $result["context"]["user"]["ssn"]);
    }

    public function testMissingFieldPathIsIgnored(): void
    {
        $record = $this->logEntry()->with(
            message: "Missing field",
            context: ["user" => ["name" => TestConstants::NAME_FIRST]],
        );
        $result = ($this->processor)($record)->toArray();
        $this->assertArrayNotHasKey("ssn", $result["context"]["user"]);
    }
}

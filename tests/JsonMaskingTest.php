<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Ivuorinen\MonologGdprFilter\ConditionalRuleFactory;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestHelpers;
use Tests\TestConstants;

/**
 * Test JSON string masking functionality within log messages.
 *
 * @api
 */
class JsonMaskingTest extends TestCase
{
    use TestHelpers;

    public function testSimpleJsonObjectMasking(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'User data: {"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_USER
            . '", "name": "' . TestConstants::NAME_FULL . '"}';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_USER, $result);

        // Verify it's still valid JSON
        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[TestConstants::CONTEXT_EMAIL]
        );
        $this->assertEquals(TestConstants::NAME_FULL, $extractedJson['name']);
    }

    public function testJsonArrayMasking(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Users: [{"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_ADMIN
            . '"}, {"' . TestConstants::CONTEXT_EMAIL . '": "user@test.com"}]';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_ADMIN, $result);
        $this->assertStringNotContainsString('user@test.com', $result);

        // Verify it's still valid JSON
        $extractedJson = $this->extractJsonArrayFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[0][TestConstants::CONTEXT_EMAIL]
        );
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[1][TestConstants::CONTEXT_EMAIL]
        );
    }

    public function testNestedJsonMasking(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL,
            '/\b\d{3}-\d{2}-\d{4}\b/' => MaskConstants::MASK_USSSN
        ]);

        $message = 'Complex data: {"user": {"contact": '
            . '{"' . TestConstants::CONTEXT_EMAIL
            . '": "nested@example.com", "ssn": "'
            . TestConstants::SSN_US . '"}, "id": 42}}';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringContainsString(MaskConstants::MASK_USSSN, $result);
        $this->assertStringNotContainsString('nested@example.com', $result);
        $this->assertStringNotContainsString(TestConstants::SSN_US, $result);

        // Verify nested structure is maintained
        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson['user']['contact'][TestConstants::CONTEXT_EMAIL]
        );
        $this->assertEquals(MaskConstants::MASK_USSSN, $extractedJson['user']['contact']['ssn']);
        $this->assertEquals(42, $extractedJson['user']['id']);
    }

    public function testMultipleJsonStringsInMessage(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Request: {"' . TestConstants::CONTEXT_EMAIL
            . '": "req@example.com"} Response: {"'
            . TestConstants::CONTEXT_EMAIL . '": "resp@test.com", "status": "ok"}';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString('req@example.com', $result);
        $this->assertStringNotContainsString('resp@test.com', $result);

        // Both JSON objects should be masked
        preg_match_all('/\{[^}]+\}/', $result, $matches);
        $this->assertCount(2, $matches[0]);

        foreach ($matches[0] as $jsonStr) {
            $decoded = json_decode($jsonStr, true);
            $this->assertNotNull($decoded);
            if (isset($decoded[TestConstants::CONTEXT_EMAIL])) {
                $this->assertEquals(
                    MaskConstants::MASK_EMAIL,
                    $decoded[TestConstants::CONTEXT_EMAIL]
                );
            }
        }
    }

    public function testInvalidJsonStillGetsMasked(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Invalid JSON: {email: "invalid@example.com", missing quotes} '
            . 'and email@test.com';
        $result = $processor->regExpMessage($message);

        // Since it's not valid JSON, regular patterns should apply to everything
        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString('invalid@example.com', $result);
        $this->assertStringNotContainsString('email@test.com', $result);

        // The structure should still be there, just with masked emails
        $this->assertStringContainsString(
            '{email: "' . MaskConstants::MASK_EMAIL . '", missing quotes}',
            $result
        );
    }

    public function testJsonWithSpecialCharacters(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Data: {"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_USER
            . '", "' . TestConstants::FIELD_MESSAGE
            . '": "Hello \"world\"", "unicode": "café ñoño"}';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_USER, $result);

        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[TestConstants::CONTEXT_EMAIL]
        );
        $this->assertEquals('Hello "world"', $extractedJson[TestConstants::FIELD_MESSAGE]);
        $this->assertEquals('café ñoño', $extractedJson['unicode']);
    }

    public function testJsonMaskingWithDataTypeMasks(): void
    {
        $processor = $this->createProcessor(
            [TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL],
            [],
            [],
            null,
            100,
            ['integer' => MaskConstants::MASK_INT, 'string' => MaskConstants::MASK_STRING]
        );

        $message = 'Data: {"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_USER
            . '", "id": 12345, "active": true}';
        $result = $processor->regExpMessage($message);

        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);

        // Email should be masked by regex pattern (takes precedence over data type masking)
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[TestConstants::CONTEXT_EMAIL]
        );
        // Integer should be masked by data type rule
        $this->assertEquals(MaskConstants::MASK_INT, $extractedJson['id']);
        // Boolean should remain unchanged (no data type mask configured)
        $this->assertTrue($extractedJson['active']);
    }

    public function testJsonMaskingWithAuditLogger(): void
    {
        $auditLogs = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLogs): void {
            $auditLogs[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $processor = $this->createProcessor(
            [TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL],
            [],
            [],
            $auditLogger
        );

        $message = 'User: {"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_TEST . '", "name": "Test User"}';
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);

        // Should have logged the JSON masking operation
        $jsonMaskingLogs = array_filter(
            $auditLogs,
            fn(array $log): bool => $log['path'] === 'json_masked'
        );
        $this->assertNotEmpty($jsonMaskingLogs);

        $jsonLog = reset($jsonMaskingLogs);
        $this->assertStringContainsString(TestConstants::EMAIL_TEST, (string) $jsonLog['original']);
        $this->assertStringContainsString(
            MaskConstants::MASK_EMAIL,
            (string) $jsonLog[TestConstants::DATA_MASKED]
        );
    }

    public function testJsonMaskingInLogRecord(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $logRecord = new LogRecord(
            new DateTimeImmutable(),
            'test',
            Level::Info,
            'API Response: {"user": {"' . TestConstants::CONTEXT_EMAIL
                . '": "api@example.com"}, "status": "success"}',
            []
        );

        $result = $processor($logRecord);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result->message);
        $this->assertStringNotContainsString('api@example.com', $result->message);

        // Verify JSON structure is maintained
        $extractedJson = $this->extractJsonFromMessage($result->message);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson['user'][TestConstants::CONTEXT_EMAIL]
        );
        $this->assertEquals('success', $extractedJson['status']);
    }

    public function testJsonMaskingWithConditionalRules(): void
    {
        $processor = $this->createProcessor(
            [TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL],
            [],
            [],
            null,
            100,
            [],
            [
                'error_level' => ConditionalRuleFactory::createLevelBasedRule(['Error'])
            ]
        );

        // ERROR level - should mask JSON
        $errorRecord = new LogRecord(
            new DateTimeImmutable(),
            'test',
            Level::Error,
            'Error data: {"' . TestConstants::CONTEXT_EMAIL . '": "error@example.com"}',
            []
        );

        $result = $processor($errorRecord);
        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result->message);
        $this->assertStringNotContainsString('error@example.com', $result->message);

        // INFO level - should NOT mask JSON
        $infoRecord = new LogRecord(
            new DateTimeImmutable(),
            'test',
            Level::Info,
            'Info data: {"' . TestConstants::CONTEXT_EMAIL . '": "info@example.com"}',
            []
        );

        $result = $processor($infoRecord);
        $this->assertStringNotContainsString(MaskConstants::MASK_EMAIL, $result->message);
        $this->assertStringContainsString('info@example.com', $result->message);
    }

    public function testComplexJsonWithArraysAndObjects(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL,
            '/\+1-\d{3}-\d{3}-\d{4}/' => MaskConstants::MASK_PHONE
        ]);

        $complexJson = '{
            "users": [
                {
                    "id": 1,
                    "' . TestConstants::CONTEXT_EMAIL . '": "' . TestConstants::EMAIL_JOHN . '",
                    "contacts": {
                        "' . TestConstants::CONTEXT_PHONE . '": "' . TestConstants::PHONE_US . '",
                        "emergency": {
                            "' . TestConstants::CONTEXT_EMAIL . '": "emergency@example.com",
                            "' . TestConstants::CONTEXT_PHONE . '": "'
                                . TestConstants::PHONE_US_ALT . '"
                        }
                    }
                },
                {
                    "id": 2,
                    "' . TestConstants::CONTEXT_EMAIL . '": "jane@test.com",
                    "contacts": {
                        "' . TestConstants::CONTEXT_PHONE . '": "+1-555-456-7890"
                    }
                }
            ]
        }';

        $message = 'Complex data: ' . $complexJson;
        $result = $processor->regExpMessage($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringContainsString(MaskConstants::MASK_PHONE, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_JOHN, $result);
        $this->assertStringNotContainsString('jane@test.com', $result);
        $this->assertStringNotContainsString('emergency@example.com', $result);
        $this->assertStringNotContainsString(TestConstants::PHONE_US, $result);

        // Verify complex structure is maintained
        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertCount(2, $extractedJson['users']);
        $user0 = $extractedJson['users'][0];
        $this->assertEquals(MaskConstants::MASK_EMAIL, $user0[TestConstants::CONTEXT_EMAIL]);
        $this->assertEquals(
            MaskConstants::MASK_PHONE,
            $user0['contacts'][TestConstants::CONTEXT_PHONE]
        );
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $user0['contacts']['emergency'][TestConstants::CONTEXT_EMAIL]
        );
    }

    public function testJsonMaskingErrorHandling(): void
    {
        $auditLogs = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLogs): void {
            $auditLogs[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $processor = $this->createProcessor(
            [TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL],
            [],
            [],
            $auditLogger
        );

        // Test with JSON that becomes invalid after processing (edge case)
        $message = 'Malformed after processing: {"valid": true}';
        $result = $processor->regExpMessage($message);

        // Nothing to mask, so the text stays as it was written
        $this->assertSame($message, $result);

        // No error logs should be generated for valid JSON
        $errorLogs = array_filter(
            $auditLogs,
            fn(array $log): bool => str_contains($log['path'], 'error')
        );
        $this->assertEmpty($errorLogs);
    }

    /**
     * Helper method to extract JSON object from a message string.
     */
    private function extractJsonFromMessage(string $message): ?array
    {
        // Find the first opening brace
        $startPos = strpos($message, '{');
        if ($startPos === false) {
            return null;
        }

        // Count braces to find the matching closing brace
        $braceCount = 0;
        $length = strlen($message);
        $endPos = -1;

        for ($i = $startPos; $i < $length; $i++) {
            if ($message[$i] === '{') {
                $braceCount++;
            } elseif ($message[$i] === '}') {
                $braceCount--;
                if ($braceCount === 0) {
                    $endPos = $i;
                    break;
                }
            }
        }

        if ($endPos === -1) {
            return null;
        }

        $jsonString = substr($message, $startPos, $endPos - $startPos + 1);
        return json_decode($jsonString, true);
    }

    /**
     * Helper method to extract JSON array from a message string.
     */
    private function extractJsonArrayFromMessage(string $message): ?array
    {
        if (preg_match('/\[[^\]]+\]/', $message, $matches)) {
            return json_decode($matches[0], true);
        }

        return null;
    }

    public function testEmptyJsonHandling(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Empty objects: {} [] {"empty": {}}';
        $result = $processor->regExpMessage($message);

        // Empty JSON structures should remain as-is
        $this->assertSame($message, $result);
    }

    public function testJsonWithNullValues(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL
        ]);

        $message = 'Data: {"' . TestConstants::CONTEXT_EMAIL
            . '": "' . TestConstants::EMAIL_USER
            . '", "optional": null, "empty": ""}';
        $result = $processor->regExpMessage($message);

        $extractedJson = $this->extractJsonFromMessage($result);
        $this->assertNotNull($extractedJson);
        $this->assertEquals(
            MaskConstants::MASK_EMAIL,
            $extractedJson[TestConstants::CONTEXT_EMAIL]
        );
        $this->assertNull($extractedJson['optional']);
        $this->assertEquals('', $extractedJson['empty']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function harmlessJsonProvider(): array
    {
        return [
            'large integer' => ['id {"id": 12345678901234567890}'],
            'zero fraction' => ['price {"price": 10.0}'],
            'spacing' => ['spaced {  "a" :  [1 , 2] }'],
        ];
    }

    #[DataProvider('harmlessJsonProvider')]
    public function testJsonWithoutSensitiveDataIsNotRewritten(string $message): void
    {
        $processor = $this->createProcessor(DefaultPatterns::get());

        $this->assertSame($message, $processor->regExpMessage($message));
    }

    public function testMaskedJsonKeepsLargeIntegersAndFractions(): void
    {
        $processor = $this->createProcessor([
            TestConstants::PATTERN_EMAIL_FULL => MaskConstants::MASK_EMAIL,
        ]);

        $this->assertSame(
            '{"id":12345678901234567890,"price":10.0,"mail":"' . MaskConstants::MASK_EMAIL . '"}',
            $processor->regExpMessage(
                '{"id": 12345678901234567890, "price": 10.0, "mail": "'
                . TestConstants::EMAIL_TEST . '"}'
            )
        );
    }

    /**
     * Scanning from every bracket took quadratic time: this input kept a worker busy for hours.
     */
    public function testUnbalancedBracketsAreScannedInOnePass(): void
    {
        $processor = $this->createProcessor(DefaultPatterns::get());
        $noise = str_repeat('[{"', 50000);

        $this->assertSame($noise, $processor->regExpMessage($noise));
    }

    public function testJsonAfterAnUnbalancedBracketIsStillMasked(): void
    {
        $processor = $this->createProcessor(dataTypeMasks: ['integer' => '0']);

        $this->assertSame(
            '[ open "quote {"n":0} { [0]',
            $processor->regExpMessage('[ open "quote {"n":5} { [5]')
        );
    }

    public function testABraceInsideAStringDoesNotEndTheJson(): void
    {
        $processor = $this->createProcessor(
            dataTypeMasks: ['integer' => MaskConstants::MASK_INT]
        );

        $this->assertSame(
            '{"a":"}","n":"' . MaskConstants::MASK_INT . '"}',
            $processor->regExpMessage('{"a":"}","n":5}')
        );
    }
}

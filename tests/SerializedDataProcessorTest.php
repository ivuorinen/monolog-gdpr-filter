<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\SerializedDataProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

#[CoversClass(SerializedDataProcessor::class)]
final class SerializedDataProcessorTest extends TestCase
{
    /**
     * A well-known test number. Without separators, so that it can also be an integer.
     */
    private const string CARD = '4111111111111111';

    private function createProcessor(?callable $auditLogger = null): SerializedDataProcessor
    {
        $stringMasker = fn(string $value): string => preg_replace(
            '/\b[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}\b/',
            MaskConstants::MASK_EMAIL,
            $value
        ) ?? $value;

        return new SerializedDataProcessor($stringMasker, $auditLogger);
    }

    public function testProcessEmptyMessage(): void
    {
        $processor = $this->createProcessor();

        $this->assertSame('', $processor->process(''));
    }

    public function testProcessPlainTextUnchanged(): void
    {
        $processor = $this->createProcessor();

        $message = 'This is a plain text message without serialized data';
        $this->assertSame($message, $processor->process($message));
    }

    public function testProcessEmbeddedJsonMasksEmail(): void
    {
        $processor = $this->createProcessor();

        $message = 'User data: {"' . TestConstants::CONTEXT_EMAIL
            . '":"' . TestConstants::EMAIL_JOHN
            . '","name":"' . TestConstants::NAME_FIRST . '"}';
        $result = $processor->process($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_JOHN, $result);
    }

    public function testProcessEmbeddedJsonPreservesStructure(): void
    {
        $processor = $this->createProcessor();

        $message = 'Data: {"id":123,"' . TestConstants::CONTEXT_EMAIL . '":"'
            . TestConstants::EMAIL_TEST . '"}';
        $result = $processor->process($message);

        // Should still be valid JSON in the message
        preg_match('/\{[^}]+\}/', $result, $matches);
        $this->assertNotEmpty($matches);

        $decoded = json_decode($matches[0], true);
        $this->assertNotNull($decoded);
        $this->assertSame(123, $decoded['id']);
    }

    public function testProcessNestedJson(): void
    {
        $processor = $this->createProcessor();

        $message = 'User: {"user":{"contact":{"'
            . TestConstants::CONTEXT_EMAIL . '":"'
            . TestConstants::EMAIL_TEST . '"}}}';
        $result = $processor->process($message);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_TEST, $result);
    }

    public function testProcessPrintROutput(): void
    {
        $processor = $this->createProcessor();

        $printROutput = 'Array
(
    [name] => ' . TestConstants::NAME_FULL . '
    [' . TestConstants::CONTEXT_EMAIL . '] => ' . TestConstants::EMAIL_JOHN . '
    [age] => 30
)';

        $result = $processor->process($printROutput);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_JOHN, $result);
        $this->assertStringContainsString(TestConstants::NAME_FULL, $result); // Name not masked
    }

    public function testProcessPrintROutputWithNestedArrays(): void
    {
        $processor = $this->createProcessor();

        $printROutput = <<<'PRINT_R'
Array
(
    [user] => Array
        (
            [email] => user@example.com
        )
)
PRINT_R;

        $result = $processor->process($printROutput);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
    }

    public function testProcessVarExportOutput(): void
    {
        $processor = $this->createProcessor();

        $varExportOutput = "array (
  'name' => '" . TestConstants::NAME_FULL . "',
  '" . TestConstants::CONTEXT_EMAIL . "' => '" . TestConstants::EMAIL_JOHN . "',
  'active' => true,
)";

        $result = $processor->process($varExportOutput);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_JOHN, $result);
    }

    public function testProcessSerializeOutput(): void
    {
        $processor = $this->createProcessor();

        $data = [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST, 'name' => 'Test'];
        $serialized = serialize($data);

        $result = $processor->process($serialized);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
        $this->assertStringNotContainsString(TestConstants::EMAIL_TEST, $result);
    }

    public function testProcessSerializeOutputUpdatesLength(): void
    {
        $processor = $this->createProcessor();

        // test@example.com is 16 characters, so s:16:"test@example.com";
        $email = TestConstants::EMAIL_TEST;
        $serialized = 's:' . strlen($email) . ':"' . $email . '";';
        $result = $processor->process($serialized);

        // Should update the length prefix to match the mask
        $maskLength = strlen(MaskConstants::MASK_EMAIL);
        $this->assertStringContainsString("s:{$maskLength}:", $result);
        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
    }

    public function testProcessMixedContent(): void
    {
        $processor = $this->createProcessor();

        $message = 'Log entry: User {"' . TestConstants::CONTEXT_EMAIL
            . '":"' . TestConstants::EMAIL_TEST . '"} performed action';
        $result = $processor->process($message);

        $this->assertStringContainsString('Log entry: User', $result);
        $this->assertStringContainsString('performed action', $result);
        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
    }

    public function testProcessWithAuditLogger(): void
    {
        $logs = [];
        $auditLogger = function (string $path, mixed $original, mixed $masked) use (&$logs): void {
            $logs[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $processor = $this->createProcessor($auditLogger);

        $processor->process(
            '{"' . TestConstants::CONTEXT_EMAIL . '":"' . TestConstants::EMAIL_TEST . '"}'
        );

        $this->assertNotEmpty($logs);
        $this->assertStringContainsString('json', $logs[0]['path']);
    }

    public function testSetAuditLogger(): void
    {
        $logs = [];
        $auditLogger = function (string $path) use (&$logs): void {
            $logs[] = ['path' => $path];
        };

        $processor = $this->createProcessor();
        $processor->setAuditLogger($auditLogger);

        $processor->process(
            '{"' . TestConstants::CONTEXT_EMAIL . '":"' . TestConstants::EMAIL_TEST . '"}'
        );

        $this->assertNotEmpty($logs);
    }

    public function testProcessInvalidJsonNotModified(): void
    {
        $processor = $this->createProcessor();

        $message = '{invalid json here}';
        $result = $processor->process($message);

        $this->assertSame($message, $result);
    }

    public function testProcessJsonArray(): void
    {
        $processor = $this->createProcessor();

        $message = 'Users: [{"' . TestConstants::CONTEXT_EMAIL
            . '":"a@example.com"},{"' . TestConstants::CONTEXT_EMAIL
            . '":"b@example.com"}]';
        $result = $processor->process($message);

        $this->assertStringNotContainsString('a@example.com', $result);
        $this->assertStringNotContainsString('b@example.com', $result);
    }

    public function testProcessDoesNotMaskNonSensitiveData(): void
    {
        $processor = $this->createProcessor();

        $message = '{"status":"ok","count":42}';
        $result = $processor->process($message);

        // Should remain unchanged since no sensitive data
        $this->assertSame($message, $result);
    }

    public function testProcessWithDoubleQuotesInVarExport(): void
    {
        $processor = $this->createProcessor();

        $varExportOutput = 'array (
  "' . TestConstants::CONTEXT_EMAIL . '" => "' . TestConstants::EMAIL_JOHN . '",
)';

        $result = $processor->process($varExportOutput);

        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $result);
    }

    public function testProcessMultipleFormatsInSameMessage(): void
    {
        $processor = $this->createProcessor();

        $email = MaskConstants::MASK_EMAIL;
        $message = 'JSON: {"' . TestConstants::CONTEXT_EMAIL
            . '":"a@example.com"} and serialized: s:13:"b@example.com";';

        $this->assertSame(
            'JSON: {"' . TestConstants::CONTEXT_EMAIL . '":"' . $email . '"} and serialized: s:'
                . strlen($email) . ':"' . $email . '";',
            $processor->process($message)
        );
    }

    public function testProcessWithCustomMasker(): void
    {
        $customMasker = fn(string $value): string => str_replace(
            'secret',
            TestConstants::MASK_REDACTED_BRACKETS,
            $value
        );
        $processor = new SerializedDataProcessor($customMasker);

        $message = '{"data":"this is secret information"}';
        $result = $processor->process($message);

        $this->assertStringContainsString(TestConstants::MASK_REDACTED_BRACKETS, $result);
        $this->assertStringNotContainsString('secret', $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formerlyLeakedDumpProvider(): array
    {
        $card = self::CARD;
        $object = new class ($card, $card) {
            public function __construct(
                public string $number,
                protected string $copy
            ) {}
        };

        return [
            'JSON with a brace in a string' => ['{"note":"a } b","card":"' . $card . '"}'],
            'JSON integer' => ['{"card":' . $card . '}'],
            'long JSON' => [
                'x {"pad":"' . str_repeat('p', 20000) . '","card":"' . $card . '"} y',
            ],
            'serialized string with a quote' => [serialize(['note' => 'say "hi" ' . $card])],
            'serialized string with an end marker' => [serialize(['note' => 'x"; ' . $card])],
            'serialized integer' => [serialize([(int) $card])],
            'serialized with a wrong length' => ['a:1:{i:0;s:99:"' . $card . '";}'],
            'var_export list' => [var_export([$card], true)],
            'var_export integer' => [var_export(['card' => (int) $card], true)],
            'var_export key with a dash' => [var_export(['card-no' => $card], true)],
            'var_export escaped quote' => [var_export(['note' => "it's " . $card], true)],
            'print_r key with a space' => [print_r(['card no' => $card], true)],
            'print_r object' => [print_r($object, true)],
            'print_r nested' => [print_r(['a' => ['b' => $card], 'c' => 'd'], true)],
            'print_r with a bracket in the value' => [print_r(['a' => 'x [1] ' . $card], true)],
            'print_r with a line break in the value' => [print_r(['a' => "x\n" . $card], true)],
            'print_r on one line' => ['Array ( [a] => ' . $card . ' [b] => x )'],
        ];
    }

    #[DataProvider('formerlyLeakedDumpProvider')]
    public function testDumpsOutsideTheSimplestShapeAreMasked(string $dump): void
    {
        $audit = [];
        $processor = new SerializedDataProcessor(
            static fn(string $value): string => str_replace(self::CARD, '[CC]', $value),
            function (string $path) use (&$audit): void {
                $audit[] = $path;
            }
        );

        $masked = $processor->process('before ' . $dump . ' after');

        $this->assertStringNotContainsString(self::CARD, $masked);
        $this->assertStringContainsString('[CC]', $masked);
        $this->assertStringStartsWith('before ', $masked);
        $this->assertStringEndsWith(' after', $masked);
        $this->assertNotSame([], $audit);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function structureProvider(): array
    {
        return [
            'quotes and escapes' => [
                ['a' => "it's \\ \"x\" secret", 'secret-key' => 'b', 3 => 'secret'],
            ],
            'nested' => [['a' => ['b' => ['secret', 5, 1.5, true, null]], 'c' => []]],
        ];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('structureProvider')]
    public function testMaskedDumpsCanStillBeRead(array $data): void
    {
        $mask = static fn(string $value): string => str_replace('secret', "[it's]", $value);
        $processor = new SerializedDataProcessor($mask);
        $expected = $data;
        array_walk_recursive($expected, static function (mixed &$value) use ($mask): void {
            $value = is_string($value) ? $mask($value) : $value;
        });

        $this->assertSame(
            $expected,
            json_decode($processor->process((string) json_encode($data)), true)
        );
        $this->assertSame(
            var_export($expected, true),
            $processor->process(var_export($data, true))
        );
        $this->assertSame(print_r($expected, true), $processor->process(print_r($data, true)));

        $serialized = $processor->process(serialize($data));
        $this->assertSame(
            array_values($expected),
            array_values((array) unserialize($serialized, ['allowed_classes' => false]))
        );
    }

    /**
     * The masker cut a letter in half, encoding failed, and the original came back.
     */
    public function testJsonThatCannotBeEncodedAgainIsNotReturnedUnmasked(): void
    {
        $processor = new SerializedDataProcessor(
            static fn(string $value): string => substr($value, 0, 1) . MaskConstants::MASK_GENERIC
        );

        $masked = $processor->process('{"name":"Äijälä"}');

        $this->assertStringNotContainsString('ijälä', $masked);
        $this->assertStringContainsString(MaskConstants::MASK_GENERIC, $masked);
    }

    /**
     * A pattern that includes the key is written for JSON without spaces.
     */
    public function testAPatternWithAKeyFindsItsMatchInJsonWithSpaces(): void
    {
        $processor = new SerializedDataProcessor(
            static fn(string $value): string => str_replace('"pin":1234', '"pin":0', $value)
        );

        $this->assertSame('login {"pin":0}', $processor->process('login { "pin" : 1234 }'));
    }

    /**
     * The masker only accepts a whole value, and a dump that was cut off has no end marker.
     */
    public function testAValueInAnUnfinishedDumpEndsWithItsLine(): void
    {
        $processor = new SerializedDataProcessor(
            static fn(string $value): string => $value === 'Jane' ? '[NAME]' : $value
        );

        $this->assertSame(
            "Array\n(\n    [name] => [NAME]\nnext line",
            $processor->process("Array\n(\n    [name] => Jane\nnext line")
        );
    }

    public function testTextAfterASerializedStringWithoutAnEndIsKept(): void
    {
        $masked = serialize(MaskConstants::MASK_EMAIL);

        $this->assertSame(
            'a:2:{i:0;' . $masked . 'i:1;s:99:"cut off',
            $this->createProcessor()->process(
                'a:2:{i:0;' . serialize(TestConstants::EMAIL_TEST) . 'i:1;s:99:"cut off'
            )
        );
    }

    /**
     * The number of groups in the key matters: PCRE has to reach its limit with and without JIT.
     */
    public function testADumpThatPcreCannotReadIsRedactedAndAudited(): void
    {
        $audit = [];
        $processor = $this->createProcessor(
            static function (string $path, mixed $original, mixed $masked) use (&$audit): void {
                $audit[] = [$path, $masked];
            }
        );
        $dump = "Array\n(\n    [" . str_repeat('[a]', 150) . "] => Jane\n)\n";
        $limit = (string) ini_set('pcre.backtrack_limit', '30');

        try {
            $result = $processor->process($dump);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertSame(MaskConstants::MASK_REDACTED, $result);
        $this->assertSame([['print_r_error', MaskConstants::MASK_REDACTED]], $audit);
        $this->assertSame($dump, $processor->process($dump));
    }
}

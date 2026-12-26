<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\ArrayAccessor\DotArrayAccessor;
use Ivuorinen\MonologGdprFilter\ContextProcessor;
use Ivuorinen\MonologGdprFilter\Exceptions\GdprProcessorException;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * @psalm-suppress InternalClass - Testing internal ContextProcessor class
 * @psalm-suppress InternalMethod - Testing internal methods
 */
#[CoversClass(ContextProcessor::class)]
final class ContextProcessorTest extends TestCase
{
    public function testMaskFieldPathsWithRegexMask(): void
    {
        $regexProcessor = fn(string $val): string => str_replace(
            'test',
            MaskConstants::MASK_GENERIC,
            $val
        );
        $emailConfig = FieldMaskConfig::regexMask(
            TestConstants::PATTERN_TEST,
            MaskConstants::MASK_GENERIC
        );
        $processor = new ContextProcessor(
            [TestConstants::CONTEXT_EMAIL => $emailConfig],
            [],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor([
            TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST,
        ]);
        $processed = $processor->maskFieldPaths($accessor);

        $this->assertSame(
            [TestConstants::CONTEXT_EMAIL => [[TestConstants::CONTEXT_EMAIL]]],
            $processed
        );
        $this->assertSame('***@example.com', $accessor->get(TestConstants::CONTEXT_EMAIL));
    }

    public function testMaskFieldPathsWithRemove(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor(
            ['secret' => FieldMaskConfig::remove()],
            [],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['secret' => 'confidential', 'public' => 'data']);
        $processed = $processor->maskFieldPaths($accessor);

        $this->assertSame(['secret' => [['secret']]], $processed);
        $this->assertFalse($accessor->has('secret'));
        $this->assertTrue($accessor->has('public'));
    }

    public function testMaskFieldPathsWithReplace(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor(
            [
                TestConstants::CONTEXT_PASSWORD => FieldMaskConfig::replace(
                    TestConstants::MASK_REDACTED_BRACKETS
                ),
            ],
            [],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor([TestConstants::CONTEXT_PASSWORD => 'secret123']);
        $processed = $processor->maskFieldPaths($accessor);

        $this->assertSame(
            [TestConstants::CONTEXT_PASSWORD => [[TestConstants::CONTEXT_PASSWORD]]],
            $processed
        );
        $this->assertSame(
            TestConstants::MASK_REDACTED_BRACKETS,
            $accessor->get(TestConstants::CONTEXT_PASSWORD)
        );
    }

    public function testMaskFieldPathsSkipsNonExistentPaths(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor(
            ['nonexistent' => FieldMaskConfig::replace(MaskConstants::MASK_GENERIC)],
            [],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['other' => 'value']);
        $processed = $processor->maskFieldPaths($accessor);

        $this->assertSame([], $processed);
        $this->assertSame('value', $accessor->get('other'));
    }

    public function testMaskFieldPathsWithAuditLogger(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor(
            ['field' => FieldMaskConfig::replace(MaskConstants::MASK_GENERIC)],
            [],
            $auditLogger,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['field' => 'value']);
        $processor->maskFieldPaths($accessor);

        $this->assertCount(1, $auditLog);
        $this->assertSame('field', $auditLog[0]['path']);
        $this->assertSame('value', $auditLog[0]['original']);
        $this->assertSame(MaskConstants::MASK_GENERIC, $auditLog[0][TestConstants::DATA_MASKED]);
    }

    public function testMaskFieldPathsWithRemoveLogsAudit(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor(
            ['secret' => FieldMaskConfig::remove()],
            [],
            $auditLogger,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['secret' => 'data']);
        $processor->maskFieldPaths($accessor);

        $this->assertCount(1, $auditLog);
        $this->assertSame('secret', $auditLog[0]['path']);
        $this->assertNull($auditLog[0][TestConstants::DATA_MASKED]);
    }

    public function testProcessCustomCallbacksSuccess(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $callback = fn(mixed $val): string => strtoupper((string) $val);

        $processor = new ContextProcessor(
            [],
            ['name' => $callback],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['name' => 'john']);
        $processed = $processor->processCustomCallbacks($accessor);

        $this->assertSame(['name' => [['name']]], $processed);
        $this->assertSame('JOHN', $accessor->get('name'));
    }

    public function testProcessCustomCallbacksSkipsNonExistent(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $callback = fn(mixed $val): string => TestConstants::DATA_MASKED;

        $processor = new ContextProcessor(
            [],
            ['missing' => $callback],
            null,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['other' => 'value']);
        $processed = $processor->processCustomCallbacks($accessor);

        $this->assertSame([], $processed);
    }

    public function testProcessCustomCallbacksWithException(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $callback = function (): never {
            throw new GdprProcessorException('Callback error');
        };

        $processor = new ContextProcessor(
            [],
            ['field' => $callback],
            $auditLogger,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['field' => 'value']);
        $processed = $processor->processCustomCallbacks($accessor);

        $this->assertSame(['field' => [['field']]], $processed);
        // The field was meant to be masked, so its value must not survive the exception
        $this->assertSame(MaskConstants::MASK_REDACTED, $accessor->get('field'));
        // Should log the error
        $this->assertCount(1, $auditLog);
        $this->assertStringContainsString('_callback_error', $auditLog[0]['path']);
    }

    public function testProcessCustomCallbacksWithAuditLog(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $callback = fn(mixed $val): string => TestConstants::DATA_MASKED;

        $processor = new ContextProcessor(
            [],
            ['field' => $callback],
            $auditLogger,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['field' => 'original']);
        $processor->processCustomCallbacks($accessor);

        $this->assertCount(1, $auditLog);
        $this->assertSame('field', $auditLog[0]['path']);
        $this->assertSame('original', $auditLog[0]['original']);
        $this->assertSame(TestConstants::DATA_MASKED, $auditLog[0][TestConstants::DATA_MASKED]);
    }

    public function testMaskValueWithCallback(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $callback = fn(mixed $val): string => 'callback_result';

        $processor = new ContextProcessor(
            [],
            ['path' => $callback],
            null,
            $regexProcessor
        );

        $result = $processor->maskValue('path', 'value', null);

        $this->assertSame('callback_result', $result[TestConstants::DATA_MASKED]);
        $this->assertFalse($result['remove']);
    }

    public function testMaskValueWithStringConfig(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor([], [], null, $regexProcessor);

        $result = $processor->maskValue('path', 'value', 'replacement');

        $this->assertSame('replacement', $result[TestConstants::DATA_MASKED]);
        $this->assertFalse($result['remove']);
    }

    public function testMaskValueWithUnknownFieldMaskConfigType(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor([], [], null, $regexProcessor);

        // Create a config with an unknown type by using reflection
        $reflection = new \ReflectionClass(FieldMaskConfig::class);
        $config = $reflection->newInstanceWithoutConstructor();
        $typeProp = $reflection->getProperty('type');
        $typeProp->setValue($config, 'unknown_type');

        $result = $processor->maskValue('path', 'value', $config);

        $this->assertSame('unknown_type', $result[TestConstants::DATA_MASKED]);
        $this->assertFalse($result['remove']);
    }

    #[DoesNotPerformAssertions]
    public function testLogAuditDoesNothingWhenNoLogger(): void
    {
        // Void validator: passing means not throwing. Declared explicitly rather than
        // faked with a vacuous assertion; rejection is covered by the matching negative tests.
        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor([], [], null, $regexProcessor);

        // Should not throw
        $processor->logAudit('path', 'original', TestConstants::DATA_MASKED);
    }

    public function testLogAuditDoesNothingWhenValuesUnchanged(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $processor = new ContextProcessor([], [], $auditLogger, $regexProcessor);

        $processor->logAudit('path', 'same', 'same');
        $this->assertCount(0, $auditLog);
    }

    public function testProcessCustomCallbacksDoesNotLogWhenValueUnchanged(): void
    {
        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $regexProcessor = fn(string $val): string => $val;
        $callback = fn(mixed $val): mixed => $val; // Returns same value

        $processor = new ContextProcessor(
            [],
            ['field' => $callback],
            $auditLogger,
            $regexProcessor
        );

        $accessor = new DotArrayAccessor(['field' => 'value']);
        $processor->processCustomCallbacks($accessor);

        // Should not log when value unchanged
        $this->assertCount(0, $auditLog);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function fieldPatternProvider(): array
    {
        return [
            'every match' => ['card 1234 and 5678', 'card NUM and NUM'],
            'array' => [['a' => 12, 'b' => 'x'], '{"a":NUM,"b":"x"}'],
            'integer' => [1234, 'NUM'],
            'malformed UTF-8 is replaced as a whole' => ["1234 \xC3\x28", 'NUM'],
        ];
    }

    /**
     * The pattern of the field applies, and not the general patterns.
     */
    #[DataProvider('fieldPatternProvider')]
    public function testFieldPatternDecidesTheResult(mixed $value, string $expected): void
    {
        $processor = new ContextProcessor(
            ['card' => FieldMaskConfig::regexMask('/\d+/u', 'NUM')],
            [],
            null,
            static fn(string $val): string => 'general patterns'
        );
        $accessor = new DotArrayAccessor(['card' => $value]);

        $processor->maskFieldPaths($accessor);

        $this->assertSame($expected, $accessor->get('card'));
    }

    public function testAFieldPatternThatFailsIsAudited(): void
    {
        $paths = [];
        $processor = new ContextProcessor(
            ['card' => FieldMaskConfig::regexMask('/\d+/u', 'NUM')],
            [],
            static function (string $path) use (&$paths): void {
                $paths[] = $path;
            },
            static fn(string $val): string => $val
        );

        $processor->maskFieldPaths(new DotArrayAccessor(['card' => "1234 \xC3\x28"]));

        $this->assertSame(['card_regex_mask_error', 'card'], $paths);
    }

    /**
     * An exception from application code can quote credentials, on both ways to a callback.
     */
    public function testCallbackErrorsAreSanitizedBeforeTheyAreAudited(): void
    {
        $audit = [];
        $failing = static fn(): never => throw new GdprProcessorException('db password=hunter2');
        $processor = new ContextProcessor(
            [],
            ['field' => $failing],
            static function (string $path, mixed $original, mixed $masked) use (&$audit): void {
                $audit[] = [$path, $masked];
            },
            static fn(string $val): string => $val
        );

        $processor->processCustomCallbacks(new DotArrayAccessor(['field' => 'value']));
        $processor->maskValue('field', 'value', null);

        $entry = ['field_callback_error', 'Callback failed: db password=***'];
        $this->assertSame([$entry, $entry], $audit);
    }

    /**
     * Each rule copied the whole context: 100 rules and 10,000 keys took 82 ms.
     */
    public function testTheCostOfARuleDoesNotDependOnTheSizeOfTheContext(): void
    {
        $rules = [];
        $context = array_fill_keys(range(1000, 101000), 1);
        for ($i = 0; $i < 200; $i++) {
            $rules["field$i"] = FieldMaskConfig::replace('[X]');
            $context["field$i"] = 'x';
        }

        $accessor = new DotArrayAccessor($context);
        $processor = new ContextProcessor($rules, [], null, strval(...));

        $start = microtime(true);
        $this->assertCount(200, $processor->maskFieldPaths($accessor));
        // Took more than a second with a copy per rule
        $this->assertLessThan(0.5, microtime(true) - $start);
        $this->assertSame('[X]', $accessor->get('field199'));
    }

    /**
     * A list with malformed text has no JSON form. The rule then masks an empty text.
     */
    public function testAListThatCannotBeEncodedIsNotReturned(): void
    {
        $processor = new ContextProcessor([], [], null, static fn(string $val): string => $val);
        $rule = FieldMaskConfig::regexMask(TestConstants::PATTERN_DIGITS, MaskConstants::MASK_CC);

        $this->assertSame(
            [TestConstants::DATA_MASKED => '', 'remove' => false],
            $processor->maskValue('cards', ["1234 \xC3\x28"], $rule)
        );
    }
}

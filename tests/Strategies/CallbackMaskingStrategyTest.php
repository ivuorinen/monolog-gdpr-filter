<?php

declare(strict_types=1);

namespace Tests\Strategies;

use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\Exceptions\GdprProcessorException;
use Ivuorinen\MonologGdprFilter\Strategies\CallbackMaskingStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestHelpers;

/**
 * Tests for CallbackMaskingStrategy.
 *
 * @api
 */
final class CallbackMaskingStrategyTest extends TestCase
{
    use TestHelpers;

    public function testBasicConstruction(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_EMAIL, $callback);

        $this->assertSame(TestConstants::FIELD_USER_EMAIL, $strategy->getFieldPath());
        $this->assertTrue($strategy->isExactMatch());
        $this->assertSame(50, $strategy->getPriority());
    }

    public function testMaskWithSimpleCallback(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_EMAIL, $callback);
        $record = $this->createLogRecord();

        $result = $strategy->mask(
            TestConstants::EMAIL_JOHN,
            TestConstants::FIELD_USER_EMAIL,
            $record
        );

        $this->assertSame(TestConstants::MASK_MASKED_BRACKETS, $result);
    }

    public function testMaskWithTransformingCallback(): void
    {
        $callback = fn(mixed $value): string => strtoupper((string) $value);
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_NAME, $callback);
        $record = $this->createLogRecord();

        $result = $strategy->mask('john', TestConstants::FIELD_USER_NAME, $record);

        $this->assertSame('JOHN', $result);
    }

    public function testMaskThrowsOnCallbackException(): void
    {
        $callback = function (): never {
            throw new GdprProcessorException('Callback failed');
        };
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_DATA, $callback);
        $record = $this->createLogRecord();

        $this->expectException(MaskingOperationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Callback threw exception');

        $strategy->mask('value', TestConstants::FIELD_USER_DATA, $record);
    }

    public function testShouldApplyWithExactMatch(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(
            TestConstants::FIELD_USER_EMAIL,
            $callback,
            exactMatch: true
        );
        $record = $this->createLogRecord();

        $this->assertTrue(
            $strategy->shouldApply('value', TestConstants::FIELD_USER_EMAIL, $record)
        );
        $this->assertFalse(
            $strategy->shouldApply('value', TestConstants::FIELD_USER_NAME, $record)
        );
        $this->assertFalse($strategy->shouldApply('value', 'user.email.work', $record));
    }

    public function testShouldApplyWithWildcardMatch(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(
            TestConstants::PATH_USER_WILDCARD,
            $callback,
            exactMatch: false
        );
        $record = $this->createLogRecord();

        $this->assertTrue(
            $strategy->shouldApply('value', TestConstants::FIELD_USER_EMAIL, $record)
        );
        $this->assertTrue($strategy->shouldApply('value', TestConstants::FIELD_USER_NAME, $record));
        $this->assertFalse($strategy->shouldApply('value', 'admin.email', $record));
    }

    public function testGetName(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_EMAIL, $callback);

        $name = $strategy->getName();

        $this->assertStringContainsString('Callback Masking', $name);
        $this->assertStringContainsString(TestConstants::FIELD_USER_EMAIL, $name);
    }

    public function testValidate(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_EMAIL, $callback);

        $this->assertTrue($strategy->validate());
    }

    public function testGetConfiguration(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(
            TestConstants::FIELD_USER_EMAIL,
            $callback,
            75,
            false
        );

        $config = $strategy->getConfiguration();

        $this->assertArrayHasKey('field_path', $config);
        $this->assertArrayHasKey('exact_match', $config);
        $this->assertArrayHasKey('priority', $config);
        $this->assertSame(TestConstants::FIELD_USER_EMAIL, $config['field_path']);
        $this->assertFalse($config['exact_match']);
        $this->assertSame(75, $config['priority']);
    }

    public function testForPathsFactoryMethod(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $paths = [TestConstants::FIELD_USER_EMAIL, 'admin.email', 'contact.email'];

        $strategies = CallbackMaskingStrategy::forPaths($paths, $callback);

        $this->assertCount(3, $strategies);

        foreach ($strategies as $index => $strategy) {
            $this->assertInstanceOf(CallbackMaskingStrategy::class, $strategy);
            $this->assertSame($paths[$index], $strategy->getFieldPath());
        }
    }

    public function testConstantFactoryMethod(): void
    {
        $strategy = CallbackMaskingStrategy::constant(
            TestConstants::FIELD_USER_SSN,
            TestConstants::MASK_SSN_PATTERN
        );
        $record = $this->createLogRecord();

        $result = $strategy->mask(TestConstants::SSN_US, TestConstants::FIELD_USER_SSN, $record);

        $this->assertSame(TestConstants::MASK_SSN_PATTERN, $result);
    }

    public function testHashFactoryMethod(): void
    {
        $strategy = CallbackMaskingStrategy::hash(TestConstants::FIELD_USER_PASSWORD, 'sha256', 8);
        $record = $this->createLogRecord();

        $result = $strategy->mask('secret123', TestConstants::FIELD_USER_PASSWORD, $record);

        $this->assertIsString($result);
        $this->assertSame(11, strlen($result));
        $this->assertStringEndsWith('...', $result);
    }

    public function testHashWithNoTruncation(): void
    {
        $strategy = CallbackMaskingStrategy::hash(TestConstants::FIELD_USER_PASSWORD, 'sha512', 0);
        $record = $this->createLogRecord();

        $result = $strategy->mask('test', TestConstants::FIELD_USER_PASSWORD, $record);

        $this->assertSame(hash('sha512', 'test'), $result);
    }

    public function testPartialFactoryMethod(): void
    {
        $strategy = CallbackMaskingStrategy::partial(TestConstants::FIELD_USER_EMAIL, 2, 4);
        $record = $this->createLogRecord();

        $result = $strategy->mask(
            TestConstants::EMAIL_JOHN,
            TestConstants::FIELD_USER_EMAIL,
            $record
        );

        $this->assertStringStartsWith('jo', $result);
        $this->assertStringEndsWith('.com', $result);
        $this->assertStringContainsString(MaskConstants::MASK_GENERIC, $result);
    }

    public function testPartialWithShortString(): void
    {
        $strategy = CallbackMaskingStrategy::partial('user.code', 2, 2);
        $record = $this->createLogRecord();

        $result = $strategy->mask('abc', 'user.code', $record);

        $this->assertSame(MaskConstants::MASK_GENERIC, $result);
    }

    public function testPartialWithCustomMaskChar(): void
    {
        $strategy = CallbackMaskingStrategy::partial('user.card', 4, 4, '#');
        $record = $this->createLogRecord();

        $result = $strategy->mask('1234567890123456', 'user.card', $record);

        $this->assertStringStartsWith('1234', $result);
        $this->assertStringEndsWith('3456', $result);
        $this->assertStringContainsString('########', $result);
    }

    public function testCallbackReceivesOriginalValue(): void
    {
        $receivedValue = null;
        $callback = function (mixed $value) use (&$receivedValue): string {
            $receivedValue = $value;
            return TestConstants::MASK_MASKED_BRACKETS;
        };

        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_DATA, $callback);
        $record = $this->createLogRecord();

        $strategy->mask(['key' => 'value'], TestConstants::FIELD_USER_DATA, $record);

        $this->assertSame($receivedValue, ['key' => 'value']);
    }

    public function testCallbackCanReturnNonString(): void
    {
        $callback = /**
         * @return array{masked: true}
         */
        fn(mixed $value): array => [TestConstants::DATA_MASKED => true];
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_DATA, $callback);
        $record = $this->createLogRecord();

        $result = $strategy->mask(['key' => 'value'], TestConstants::FIELD_USER_DATA, $record);

        $this->assertSame([TestConstants::DATA_MASKED => true], $result);
    }

    public function testCustomPriority(): void
    {
        $callback = fn(mixed $value): string => TestConstants::MASK_MASKED_BRACKETS;
        $strategy = new CallbackMaskingStrategy(TestConstants::FIELD_USER_EMAIL, $callback, 100);

        $this->assertSame(100, $strategy->getPriority());
    }

    /**
     * @return array<string, array{int, int, string, string}>
     */
    public static function partialProvider(): array
    {
        return [
            'no visible end' => [4, 0, '1234567812345678', '1234************'],
            'no visible start' => [0, 4, '1234567812345678', '************5678'],
            'nothing visible' => [0, 0, 'secret', '******'],
            'multibyte' => [2, 1, 'Mäkinen', 'Mä****n'],
            'short multibyte' => [2, 2, 'äöå', MaskConstants::MASK_GENERIC],
        ];
    }

    #[DataProvider('partialProvider')]
    public function testPartialShowsOnlyTheRequestedCharacters(
        int $start,
        int $end,
        string $value,
        string $expected
    ): void {
        $strategy = CallbackMaskingStrategy::partial('field', $start, $end);

        $this->assertSame($expected, $strategy->mask($value, 'field', $this->createLogRecord()));
    }

    #[TestWith([-1, 2, 'visibleStart'])]
    #[TestWith([2, -1, 'visibleEnd'])]
    public function testPartialRejectsNegativeCounts(int $start, int $end, string $name): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($name);

        CallbackMaskingStrategy::partial('field', $start, $end);
    }

    public function testHashWithAKeyCannotBeReproducedWithoutIt(): void
    {
        $record = $this->createLogRecord();
        $key = random_bytes(32);
        $plain = CallbackMaskingStrategy::hash('field', truncateLength: 0);
        $keyed = CallbackMaskingStrategy::hash('field', truncateLength: 0, key: $key);

        $this->assertSame(
            hash('sha256', TestConstants::SSN_US),
            $plain->mask(TestConstants::SSN_US, 'field', $record)
        );
        $this->assertSame(
            hash_hmac('sha256', TestConstants::SSN_US, $key),
            $keyed->mask(TestConstants::SSN_US, 'field', $record)
        );
    }

    public function testAStrategyWithoutAPathIsNotValid(): void
    {
        foreach (['' => false, '0' => false, 'field' => true] as $path => $isValid) {
            $strategy = CallbackMaskingStrategy::constant((string) $path, 'x');

            $this->assertSame($isValid, $strategy->validate());
        }
    }

    public function testValuesWithoutATextFormAreMaskedToo(): void
    {
        $record = $this->createLogRecord();
        $value = ['ssn' => TestConstants::SSN_US];

        $this->assertSame(
            hash('sha256', '{"ssn":"' . TestConstants::SSN_US . '"}'),
            CallbackMaskingStrategy::hash('field', truncateLength: 0)
                ->mask($value, 'field', $record)
        );
        $this->assertSame(
            '[O****T]',
            CallbackMaskingStrategy::partial('field')->mask($value, 'field', $record)
        );
    }
}

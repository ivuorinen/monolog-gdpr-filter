<?php

declare(strict_types=1);

namespace Tests\Strategies;

use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestException;
use Tests\TestHelpers;
use Monolog\LogRecord;
use Monolog\Level;
use Ivuorinen\MonologGdprFilter\Strategies\ConditionalMaskingStrategy;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\ConditionalRuleFactory;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ivuorinen\MonologGdprFilter\Strategies\RegexMaskingStrategy;

/**
 * Enhanced tests for ConditionalMaskingStrategy to improve coverage.
 */
final class ConditionalMaskingStrategyEnhancedTest extends TestCase
{
    use TestHelpers;

    public function testOrLogicWithMultipleConditions(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $conditions = [
            'is_error' => fn(LogRecord $record): bool => $record->level === Level::Error,
            'is_debug' => fn(LogRecord $record): bool => $record->level === Level::Debug,
        ];

        // OR logic - at least one condition must be true
        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, $conditions, false);

        $errorRecord = $this->createLogRecord('Test', [], Level::Error);
        $debugRecord = $this->createLogRecord('Test', [], Level::Debug);
        $infoRecord = $this->createLogRecord('Test', [], Level::Info);

        // Should apply when at least one condition is met
        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $errorRecord)
        );
        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $debugRecord)
        );

        // Should not apply when no conditions are met
        $this->assertFalse(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $infoRecord)
        );
    }

    public function testEmptyConditionsArray(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        // Empty conditions should always apply masking
        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, []);

        $logRecord = $this->createLogRecord();

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $logRecord)
        );
    }

    public function testConditionThrowingExceptionInAndLogic(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $conditions = [
            'always_true' =>
            /**
             * @return true
             */
            fn(LogRecord $record): bool => true,
            'throws_exception' =>
            /**
             * @param \Monolog\LogRecord $_record
             * @return never
             */
            function (LogRecord $_record): never {
                unset($_record); // Required by callback signature, not used
                throw new TestException('Condition failed');
            },
        ];

        // A condition that cannot answer counts as met, as in GdprProcessor
        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, $conditions, true);

        $logRecord = $this->createLogRecord();

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $logRecord)
        );
    }

    public function testConditionThrowingExceptionInOrLogic(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $conditions = [
            'throws_exception' =>
            /**
             * @param \Monolog\LogRecord $_record
             * @return never
             */
            function (LogRecord $_record): never {
                unset($_record); // Required by callback signature, not used
                throw new TestException('Condition failed');
            },
            'always_true' =>
            /**
             * @return true
             */
            fn(LogRecord $record): bool => true,
        ];

        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, $conditions, false);

        $logRecord = $this->createLogRecord();

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $logRecord)
        );
    }

    public function testGetWrappedStrategy(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);
        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, []);

        $this->assertSame($wrappedStrategy, $strategy->getWrappedStrategy());
    }

    public function testGetConditionNames(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $conditions = [
            'is_error' => fn(LogRecord $record): bool => $record->level === Level::Error,
            'has_context' => fn(LogRecord $record): bool => $record->context !== [],
        ];

        $strategy = new ConditionalMaskingStrategy($wrappedStrategy, $conditions);

        $names = $strategy->getConditionNames();
        $this->assertEquals(['is_error', 'has_context'], $names);
    }

    public function testFactoryForLevelWithMultipleLevels(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $strategy = ConditionalMaskingStrategy::forLevels(
            $wrappedStrategy,
            ['Error', 'Warning', 'Critical']
        );

        $errorRecord = $this->createLogRecord(TestConstants::MESSAGE_DEFAULT, [], Level::Error);
        $warningRecord = $this->createLogRecord(TestConstants::MESSAGE_DEFAULT, [], Level::Warning);
        $criticalRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            [],
            Level::Critical
        );
        $infoRecord = $this->createLogRecord(TestConstants::MESSAGE_DEFAULT, [], Level::Info);

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $errorRecord)
        );
        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $warningRecord)
        );
        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $criticalRecord)
        );
        $this->assertFalse(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $infoRecord)
        );
    }

    public function testFactoryForChannelWithMultipleChannels(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $strategy = ConditionalMaskingStrategy::forChannels(
            $wrappedStrategy,
            [TestConstants::CHANNEL_SECURITY, TestConstants::CHANNEL_AUDIT, 'admin']
        );

        $securityRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            [],
            Level::Info,
            TestConstants::CHANNEL_SECURITY
        );
        $auditRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            [],
            Level::Info,
            TestConstants::CHANNEL_AUDIT
        );
        $testRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            [],
            Level::Info,
            'test'
        );

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $securityRecord)
        );
        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $auditRecord)
        );
        $this->assertFalse(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $testRecord)
        );
    }

    public function testFactoryForContextKeyValue(): void
    {
        $wrappedStrategy = new RegexMaskingStrategy([
            TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED,
        ]);

        $strategy = ConditionalMaskingStrategy::forContext(
            $wrappedStrategy,
            ['env' => 'production', 'sensitive' => true]
        );

        $prodContext = ['env' => 'production', 'sensitive' => true];
        $prodRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            $prodContext
        );
        $devContext = ['env' => 'development', 'sensitive' => true];
        $devRecord = $this->createLogRecord(
            TestConstants::MESSAGE_DEFAULT,
            $devContext
        );
        $noContextRecord = $this->createLogRecord(TestConstants::MESSAGE_DEFAULT);

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $prodRecord)
        );
        $this->assertFalse(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $devRecord)
        );
        $this->assertFalse(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $noContextRecord)
        );
    }

    public function testAThrowingConditionIsEnoughForOrLogic(): void
    {
        $strategy = new ConditionalMaskingStrategy(
            new RegexMaskingStrategy([TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED]),
            [
                'false' => static fn(LogRecord $record): bool => $record->message === 'other',
                'broken' => static fn(): never => throw new TestException('Condition failed'),
            ],
            false
        );

        $this->assertTrue(
            $strategy->shouldApply('secret', TestConstants::FIELD_MESSAGE, $this->createLogRecord())
        );
    }

    /**
     * @return array<string, array{Level|string|int}>
     */
    public static function levelProvider(): array
    {
        return [
            'enum, as in the README' => [Level::Error],
            'name' => ['Error'],
            'upper case' => ['ERROR'],
            'lower case' => ['error'],
            'value' => [400],
        ];
    }

    /**
     * A level that never matches turns masking off, so every way to write it has to work.
     */
    #[DataProvider('levelProvider')]
    public function testEveryFormOfALevelMatches(Level|string|int $level): void
    {
        $strategy = ConditionalMaskingStrategy::forLevels(
            new RegexMaskingStrategy([TestConstants::PATTERN_SECRET => MaskConstants::MASK_MASKED]),
            [$level]
        );
        $rule = ConditionalRuleFactory::createLevelBasedRule([$level]);
        $error = $this->createLogRecord(level: Level::Error);
        $info = $this->createLogRecord(level: Level::Info);

        $this->assertTrue($strategy->shouldApply('secret', 'field', $error));
        $this->assertFalse($strategy->shouldApply('secret', 'field', $info));
        $this->assertTrue($rule($error));
        $this->assertFalse($rule($info));
    }

    public function testAnUnknownLevelIsRejectedWhenTheRuleIsCreated(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('Unknown log level');

        ConditionalRuleFactory::createLevelBasedRule(['Eror']);
    }
}

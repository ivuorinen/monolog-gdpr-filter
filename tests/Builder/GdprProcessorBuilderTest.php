<?php

declare(strict_types=1);

namespace Tests\Builder;

use Ivuorinen\MonologGdprFilter\ArrayAccessor\ArrayAccessorFactory;
use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;
use Ivuorinen\MonologGdprFilter\Builder\PluginAwareProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestHelpers;

#[CoversClass(GdprProcessorBuilder::class)]
final class GdprProcessorBuilderTest extends TestCase
{
    use TestHelpers;

    public function testCreateReturnsBuilder(): void
    {
        $builder = GdprProcessorBuilder::create();

        $this->assertInstanceOf(GdprProcessorBuilder::class, $builder);
    }

    public function testBuildReturnsGdprProcessor(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->build();

        $this->assertInstanceOf(GdprProcessor::class, $processor);
    }

    public function testWithDefaultPatterns(): void
    {
        $builder = GdprProcessorBuilder::create()->withDefaultPatterns();
        $patterns = $builder->getPatterns();

        $this->assertNotEmpty($patterns);
        $this->assertSame(DefaultPatterns::get(), $patterns);
    }

    public function testAddPattern(): void
    {
        $builder = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_DIGITS, TestConstants::MASK_DIGITS_BRACKETS);

        $this->assertArrayHasKey(TestConstants::PATTERN_DIGITS, $builder->getPatterns());
    }

    public function testAddPatterns(): void
    {
        $patterns = [
            TestConstants::PATTERN_DIGITS => TestConstants::MASK_DIGITS_BRACKETS,
            TestConstants::PATTERN_TEST => TestConstants::REPLACEMENT_TEST,
        ];

        $builder = GdprProcessorBuilder::create()->addPatterns($patterns);

        $this->assertSame($patterns, $builder->getPatterns());
    }

    public function testSetPatternsReplacesExisting(): void
    {
        $builder = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_DIGITS, TestConstants::MASK_DIGITS_BRACKETS)
            ->setPatterns([TestConstants::PATTERN_TEST => TestConstants::REPLACEMENT_TEST]);

        $patterns = $builder->getPatterns();

        $this->assertCount(1, $patterns);
        $this->assertArrayHasKey(TestConstants::PATTERN_TEST, $patterns);
        $this->assertArrayNotHasKey(TestConstants::PATTERN_DIGITS, $patterns);
    }

    public function testAddFieldPath(): void
    {
        $builder = GdprProcessorBuilder::create()
            ->addFieldPath(TestConstants::CONTEXT_EMAIL, FieldMaskConfig::replace(TestConstants::MASK_EMAIL_BRACKETS));

        $this->assertArrayHasKey(TestConstants::CONTEXT_EMAIL, $builder->getFieldPaths());
    }

    public function testAddFieldPaths(): void
    {
        $fieldPaths = [
            TestConstants::CONTEXT_EMAIL => FieldMaskConfig::replace(TestConstants::MASK_EMAIL_BRACKETS),
            TestConstants::CONTEXT_PASSWORD => FieldMaskConfig::remove(),
        ];

        $builder = GdprProcessorBuilder::create()->addFieldPaths($fieldPaths);

        $this->assertCount(2, $builder->getFieldPaths());
    }

    public function testAddCallback(): void
    {
        $callback = fn(mixed $val): string => strtoupper((string) $val);

        $processor = GdprProcessorBuilder::create()
            ->addCallback('name', $callback)
            ->build();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['name' => 'john']
        );

        $result = $processor($record);

        $this->assertSame('JOHN', $result->context['name']);
    }

    public function testWithAuditLogger(): void
    {
        $logs = [];
        $auditLogger = function (string $path, mixed $original, mixed $masked) use (&$logs): void {
            $logs[] = ['path' => $path, 'original' => $original, TestConstants::DATA_MASKED => $masked];
        };

        $processor = GdprProcessorBuilder::create()
            ->addFieldPath('field', FieldMaskConfig::replace(MaskConstants::MASK_BRACKETS))
            ->withAuditLogger($auditLogger)
            ->build();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['field' => 'value']
        );

        $processor($record);

        $this->assertCount(1, $logs);
    }

    public function testWithMaxDepth(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->withMaxDepth(50)
            ->build();

        // The processor should still work
        $result = $processor->regExpMessage(TestConstants::MESSAGE_TEST_LOWERCASE);

        $this->assertSame(MaskConstants::MASK_GENERIC . ' message', $result);
    }

    public function testAddDataTypeMask(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addDataTypeMask('integer', TestConstants::MASK_INT_BRACKETS)
            ->build();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['count' => 42]
        );

        $result = $processor($record);

        $this->assertSame(TestConstants::MASK_INT_BRACKETS, $result->context['count']);
    }

    public function testAddConditionalRule(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addConditionalRule('skip_debug', fn(LogRecord $r): bool => $r->level !== Level::Debug)
            ->build();

        $debugRecord = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Debug,
            message: TestConstants::MESSAGE_TEST_LOWERCASE,
            context: []
        );

        $infoRecord = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_TEST_LOWERCASE,
            context: []
        );

        // Debug should not be masked
        $this->assertSame(TestConstants::MESSAGE_TEST_LOWERCASE, $processor($debugRecord)->message);

        // Info should be masked
        $this->assertSame(MaskConstants::MASK_GENERIC . ' message', $processor($infoRecord)->message);
    }

    public function testWithArrayAccessorFactory(): void
    {
        $factory = ArrayAccessorFactory::default();

        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->withArrayAccessorFactory($factory)
            ->build();

        $this->assertInstanceOf(GdprProcessor::class, $processor);
    }

    public function testAddPlugin(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'test-plugin';
            }

            /**
             * @return string[]
             *
             * @psalm-return array{'/secret/': '[SECRET]'}
             */
            #[\Override]
            public function getPatterns(): array
            {
                return [TestConstants::PATTERN_SECRET => TestConstants::MASK_SECRET_BRACKETS];
            }
        };

        $builder = GdprProcessorBuilder::create()->addPlugin($plugin);

        $this->assertCount(1, $builder->getPlugins());
    }

    public function testAddPlugins(): void
    {
        $plugin1 = $this->namedPlugin('plugin1');

        $plugin2 = $this->namedPlugin('plugin2');

        $builder = GdprProcessorBuilder::create()->addPlugins([$plugin1, $plugin2]);

        $this->assertCount(2, $builder->getPlugins());
    }

    public function testBuildWithPluginsReturnsGdprProcessorWhenNoPlugins(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->buildWithPlugins();

        $this->assertInstanceOf(GdprProcessor::class, $processor);
        // When no plugins, it returns GdprProcessor directly, not PluginAwareProcessor
        $this->assertSame(GdprProcessor::class, $processor::class);
    }

    public function testBuildWithPluginsReturnsPluginAwareProcessor(): void
    {
        $plugin = $this->namedPlugin('test-plugin');

        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addPlugin($plugin)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);
    }

    public function testPluginPatternsAreApplied(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'secret-plugin';
            }

            /**
             * @return string[]
             *
             * @psalm-return array{'/secret/': '[SECRET]'}
             */
            #[\Override]
            public function getPatterns(): array
            {
                return [TestConstants::PATTERN_SECRET => TestConstants::MASK_SECRET_BRACKETS];
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin)
            ->build();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: 'This is secret data',
            context: []
        );

        $result = $processor($record);

        $this->assertSame('This is [SECRET] data', $result->message);
    }

    public function testPluginFieldPathsAreApplied(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'field-plugin';
            }

            /**
             * @return \Ivuorinen\MonologGdprFilter\FieldMaskConfig[]
             *
             * @psalm-return array{api_key: \Ivuorinen\MonologGdprFilter\FieldMaskConfig}
             */
            #[\Override]
            public function getFieldPaths(): array
            {
                return ['api_key' => FieldMaskConfig::replace('[API_KEY]')];
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin)
            ->build();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['api_key' => 'abc123']
        );

        $result = $processor($record);

        $this->assertSame('[API_KEY]', $result->context['api_key']);
    }

    public function testFluentChaining(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->withDefaultPatterns()
            ->addPattern('/custom/', '[CUSTOM]')
            ->addFieldPath('secret', FieldMaskConfig::remove())
            ->addCallback('name', fn(mixed $v): string => strtoupper((string) $v))
            ->withMaxDepth(50)
            ->addDataTypeMask('integer', TestConstants::MASK_INT_BRACKETS)
            ->build();

        $this->assertInstanceOf(GdprProcessor::class, $processor);
    }

    private function configuredPlugin(
        string $email,
        int $priority,
        ?FieldMaskConfig $rule = null
    ): AbstractMaskingPlugin {
        return new class ($email, $priority, $rule) extends AbstractMaskingPlugin {
            public function __construct(
                private readonly string $email,
                int $priority,
                private readonly ?FieldMaskConfig $rule
            ) {
                parent::__construct($priority);
            }

            #[\Override]
            public function getName(): string
            {
                return 'configured';
            }

            #[\Override]
            public function getPatterns(): array
            {
                return [TestConstants::PATTERN_TEST => $this->email];
            }

            #[\Override]
            public function getFieldPaths(): array
            {
                return [
                    TestConstants::CONTEXT_EMAIL => $this->rule
                        ?? FieldMaskConfig::replace($this->email),
                ];
            }
        };
    }

    /**
     * @return array<string, array{FieldMaskConfig|string, FieldMaskConfig, array<string, string>}>
     */
    public static function competingRuleProvider(): array
    {
        $remove = FieldMaskConfig::remove();
        $replace = FieldMaskConfig::replace('[PLUGIN]');
        $regex = FieldMaskConfig::regexMask('/^.*$/', '[REGEX]');

        return [
            'own removal' => [$remove, $replace, []],
            'own replacement' => [
                FieldMaskConfig::replace('[OWN]'),
                $regex,
                [TestConstants::CONTEXT_EMAIL => '[OWN]'],
            ],
            'own text' => ['[OWN]', $regex, [TestConstants::CONTEXT_EMAIL => '[OWN]']],
            'removal of the plugin' => [FieldMaskConfig::useProcessorPatterns(), $remove, []],
            'equal rules' => ['[OWN]', $replace, [TestConstants::CONTEXT_EMAIL => '[PLUGIN]']],
        ];
    }

    /**
     * Neither side can weaken a rule of the other.
     *
     * @param array<string, string> $expected
     */
    #[DataProvider('competingRuleProvider')]
    public function testTheStrongerFieldRuleWins(
        FieldMaskConfig|string $own,
        FieldMaskConfig $plugin,
        array $expected
    ): void {
        $builder = GdprProcessorBuilder::create()
            ->addFieldPath(TestConstants::CONTEXT_EMAIL, $own)
            ->addPlugin($this->configuredPlugin('[PLUGIN]', 10, $plugin));
        $record = $this->createLogRecord('x', [TestConstants::CONTEXT_EMAIL => 'Jane']);

        // The second build must not take the result of the first one for a rule
        $results = [$builder->build()($record)->context, $builder->build()($record)->context];

        $this->assertSame([$expected, $expected], $results);
    }

    public function testAPluginAddedAfterABuildTakesPart(): void
    {
        $builder = GdprProcessorBuilder::create()->addPlugin($this->configuredPlugin('[A]', 10));
        $builder->build();
        $processor = $builder->addPlugin($this->configuredPlugin('[B]', 20))->build();

        $this->assertSame('[B]', $processor($this->createLogRecord('test'))->message);
    }

    public function testThePluginThatRunsLastWinsOverOtherPlugins(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPlugin($this->configuredPlugin('[LATE]', 20))
            ->addPlugin($this->configuredPlugin('[EARLY]', 10))
            ->build();

        $this->assertSame('[LATE]', $processor($this->createLogRecord('test'))->message);
    }

    private function hookPlugin(): AbstractMaskingPlugin
    {
        return new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'hook-plugin';
            }

            #[\Override]
            public function postProcessMessage(string $message): string
            {
                return $message . '!';
            }
        };
    }

    #[IgnoreDeprecations]
    public function testBuildNamesPluginsWhoseHooksItCannotRun(): void
    {
        $this->expectUserDeprecationMessageMatches('/hook-plugin.*buildWithPlugins\(\)/');

        $processor = GdprProcessorBuilder::create()->addPlugin($this->hookPlugin())->build();

        $this->assertSame('test', $processor($this->createLogRecord('test'))->message);
    }

    public function testBuildWithPluginsRunsHooksWithoutANotice(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPlugin($this->hookPlugin())
            ->buildWithPlugins();

        $this->assertSame('test!', $processor($this->createLogRecord('test'))->message);
    }
}

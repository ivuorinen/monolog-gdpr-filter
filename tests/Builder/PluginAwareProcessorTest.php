<?php

declare(strict_types=1);

namespace Tests\Builder;

use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;
use Ivuorinen\MonologGdprFilter\Builder\PluginAwareProcessor;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestException;
use Tests\TestHelpers;

#[CoversClass(PluginAwareProcessor::class)]
final class PluginAwareProcessorTest extends TestCase
{
    use TestHelpers;

    private AbstractMaskingPlugin $testPlugin;

    #[\Override]
    protected function setUp(): void
    {
        $this->testPlugin = $this->namedPlugin('test-plugin');
    }

    public function testInvokeAppliesPreProcessing(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'uppercase-plugin';
            }

            #[\Override]
            public function preProcessMessage(string $message): string
            {
                return strtoupper($message);
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPattern('/TEST/', TestConstants::MASK_MASKED_BRACKETS)
            ->addPlugin($plugin)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: 'This is a test message',
            context: []
        );

        $result = $processor($record);

        // Message should be uppercased, then 'TEST' should be masked
        $this->assertStringContainsString(TestConstants::MASK_MASKED_BRACKETS, $result->message);
    }

    public function testInvokeAppliesPostProcessing(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'suffix-plugin';
            }

            /**
             * @return string
             */
            #[\Override]
            public function postProcessMessage(string $message): string
            {
                return $message . ' [processed]';
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addPlugin($plugin)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: 'test',
            context: []
        );

        $result = $processor($record);

        $this->assertStringEndsWith('[processed]', $result->message);
    }

    public function testInvokeAppliesPreProcessContext(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'add-field-plugin';
            }

            #[\Override]
            public function preProcessContext(array $context): array
            {
                $context['added_by_plugin'] = 'true';
                return $context;
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['original' => 'data']
        );

        $result = $processor($record);

        $this->assertArrayHasKey('added_by_plugin', $result->context);
    }

    public function testInvokeAppliesPostProcessContext(): void
    {
        $plugin = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'remove-field-plugin';
            }

            #[\Override]
            public function postProcessContext(array $context): array
            {
                unset($context['to_remove']);
                return $context;
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: ['to_remove' => 'value', 'keep' => 'data']
        );

        $result = $processor($record);

        $this->assertArrayNotHasKey('to_remove', $result->context);
        $this->assertArrayHasKey('keep', $result->context);
    }

    public function testPostProcessingRunsInReverseOrder(): void
    {
        // Test that post-processing happens by verifying the message is modified
        $plugin1 = new class extends AbstractMaskingPlugin {
            public function __construct()
            {
                parent::__construct(10);
            }

            #[\Override]
            public function getName(): string
            {
                return 'plugin1';
            }

            /**
             * @return string
             */
            #[\Override]
            public function postProcessMessage(string $message): string
            {
                return $message . '-plugin1';
            }
        };

        $plugin2 = new class extends AbstractMaskingPlugin {
            public function __construct()
            {
                parent::__construct(20);
            }

            #[\Override]
            public function getName(): string
            {
                return 'plugin2';
            }

            /**
             * @return string
             */
            #[\Override]
            public function postProcessMessage(string $message): string
            {
                return $message . '-plugin2';
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin1)
            ->addPlugin($plugin2)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: 'base',
            context: []
        );

        $result = $processor($record);

        // Post-processing runs in reverse priority order (higher priority last)
        // plugin2 (priority 20) runs first in post-processing, then plugin1 (priority 10)
        $this->assertSame('base-plugin2-plugin1', $result->message);
    }

    public function testGetProcessor(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addPlugin($this->testPlugin)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);
        $this->assertInstanceOf(GdprProcessor::class, $processor->getProcessor());
    }

    public function testGetPlugins(): void
    {
        $plugin1 = $this->namedPlugin('plugin1');

        $plugin2 = $this->namedPlugin('plugin2');

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin1)
            ->addPlugin($plugin2)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);
        $this->assertCount(2, $processor->getPlugins());
    }

    public function testRegExpMessageDelegates(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addPlugin($this->testPlugin)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);
        $this->assertSame(
            MaskConstants::MASK_GENERIC . ' message',
            $processor->regExpMessage(TestConstants::MESSAGE_TEST_LOWERCASE)
        );
    }

    public function testRecursiveMaskDelegates(): void
    {
        $processor = GdprProcessorBuilder::create()
            ->addPattern(TestConstants::PATTERN_TEST, MaskConstants::MASK_GENERIC)
            ->addPlugin($this->testPlugin)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);

        $result = $processor->recursiveMask(['key' => TestConstants::VALUE_TEST]);

        $this->assertSame(
            MaskConstants::MASK_GENERIC . TestConstants::VALUE_SUFFIX,
            $result['key']
        );
    }

    public function testSetAuditLoggerDelegates(): void
    {
        $logs = [];
        $auditLogger = function (string $path) use (&$logs): void {
            $logs[] = ['path' => $path];
        };

        $processor = GdprProcessorBuilder::create()
            ->addFieldPath(TestConstants::CONTEXT_EMAIL, MaskConstants::MASK_EMAIL)
            ->addPlugin($this->testPlugin)
            ->buildWithPlugins();

        $this->assertInstanceOf(PluginAwareProcessor::class, $processor);
        $processor->setAuditLogger($auditLogger);

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: TestConstants::MESSAGE_DEFAULT,
            context: [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST]
        );

        $processor($record);

        // Audit logger set via delegation must fire when field masking occurs
        $this->assertNotEmpty($logs);
        $this->assertSame(TestConstants::CONTEXT_EMAIL, $logs[0]['path']);
    }

    public function testMultiplePluginsProcessInPriorityOrder(): void
    {
        // Test that pre-processing runs in priority order (lower number first)
        $plugin1 = new class extends AbstractMaskingPlugin {
            public function __construct()
            {
                parent::__construct(20); // Lower priority (runs second)
            }

            #[\Override]
            public function getName(): string
            {
                return 'plugin1';
            }

            /**
             * @return string
             */
            #[\Override]
            public function preProcessMessage(string $message): string
            {
                return $message . '-plugin1';
            }
        };

        $plugin2 = new class extends AbstractMaskingPlugin {
            public function __construct()
            {
                parent::__construct(10); // Higher priority (runs first)
            }

            #[\Override]
            public function getName(): string
            {
                return 'plugin2';
            }

            /**
             * @return string
             */
            #[\Override]
            public function preProcessMessage(string $message): string
            {
                return $message . '-plugin2';
            }
        };

        $processor = GdprProcessorBuilder::create()
            ->addPlugin($plugin1)
            ->addPlugin($plugin2)
            ->buildWithPlugins();

        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: TestConstants::CHANNEL_TEST,
            level: Level::Info,
            message: 'base',
            context: []
        );

        $result = $processor($record);

        // plugin2 (priority 10) runs first in pre-processing, then plugin1 (priority 20)
        $this->assertSame('base-plugin2-plugin1', $result->message);
    }

    /**
     * A log call must not stop the application. What a failed hook would have hidden is unknown.
     * A plugin that is broken can fail to give its name as well.
     */
    public function testAFailingHookRedactsItsInputAndTheOtherHooksStillRun(): void
    {
        $broken = new class extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): never
            {
                throw new TestException('no name');
            }

            #[\Override]
            public function preProcessMessage(string $message): string
            {
                throw new TestException('secret ' . $message);
            }

            #[\Override]
            public function postProcessContext(array $context): array
            {
                throw new TestException('secret');
            }
        };
        $suffix = new class (200) extends AbstractMaskingPlugin {
            #[\Override]
            public function getName(): string
            {
                return 'suffix';
            }

            #[\Override]
            public function preProcessMessage(string $message): string
            {
                return $message . '!';
            }
        };
        $audit = [];

        $processor = GdprProcessorBuilder::create()
            ->withAuditLogger($this->createAuditLogger($audit))
            ->addPlugin($broken)
            ->addPlugin($suffix)
            ->buildWithPlugins();
        $result = $processor($this->createLogRecord('Jane', ['name' => 'Jane']));

        $this->assertSame(MaskConstants::MASK_REDACTED . '!', $result->message);
        $this->assertSame([MaskConstants::MASK_REDACTED], $result->context);
        $this->assertSame(
            [
                ['plugin_error', $broken::class, TestException::class],
                ['plugin_error', $broken::class, TestException::class],
            ],
            array_map(
                static fn(array $entry): array => [
                    $entry['path'],
                    $entry['original'],
                    $entry[TestConstants::DATA_MASKED],
                ],
                $audit
            )
        );
    }
}

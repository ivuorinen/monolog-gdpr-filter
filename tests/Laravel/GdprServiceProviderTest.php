<?php

declare(strict_types=1);

namespace Tests\Laravel;

use ArrayAccess;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Ivuorinen\MonologGdprFilter\Exceptions\ServiceRegistrationException;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Facades\Gdpr;
use Ivuorinen\MonologGdprFilter\Laravel\GdprServiceProvider;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Tests\TestConstants;

/**
 * The provider is judged by what a channel writes, not by which methods it calls.
 */
#[CoversClass(GdprServiceProvider::class)]
#[CoversClass(Gdpr::class)]
#[CoversClass(ServiceRegistrationException::class)]
final class GdprServiceProviderTest extends TestCase
{
    use ShippedConfig;

    #[\Override]
    protected function tearDown(): void
    {
        // Laravel keeps these in static state, which would leak into other tests
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Artisan::forgetBootstrappers();
        parent::tearDown();
    }

    /**
     * Register and boot the provider in an application whose config is already cached.
     *
     * The framework is not a development dependency, so the application is a stub in front of a
     * real container.
     *
     * @param array<string, mixed> $gdpr
     * @param list<string> $definedChannels
     */
    private function bootProvider(
        array $gdpr,
        SpyLogManager $log,
        array $definedChannels = [],
        bool $inConsole = false
    ): Container {
        $container = new Container();
        $container->instance('log', $log);
        $container->instance('config', new ArrayConfig([
            'gdpr' => $gdpr,
            'logging' => ['channels' => array_fill_keys($definedChannels, ['driver' => 'single'])],
        ]));
        Log::swap($log);

        $application = $this->createStubForIntersectionOfInterfaces([
            Application::class,
            CachesConfiguration::class,
            ArrayAccess::class,
        ]);
        $application->method('configurationIsCached')->willReturn(true);
        $application->method('configPath')->willReturnArgument(0);
        $application->method('runningInConsole')->willReturn($inConsole);
        $application->method('make')->willReturnCallback($container->make(...));
        $application->method('offsetGet')->willReturnCallback($container->make(...));
        $application->method('singleton')->willReturnCallback($container->singleton(...));
        $application->method('alias')->willReturnCallback($container->alias(...));

        $this->assertInstanceOf(Application::class, $application);
        $provider = new GdprServiceProvider($application);
        $provider->register();
        $provider->boot();
        Facade::setFacadeApplication($application);

        return $container;
    }

    private function processorOf(Container $container): GdprProcessor
    {
        $processor = $container->make('gdpr.processor');
        $this->assertInstanceOf(GdprProcessor::class, $processor);

        return $processor;
    }

    public function testShippedConfigMasksWithTheDefaultPatterns(): void
    {
        $container = $this->bootProvider($this->shippedConfig(), new SpyLogManager());

        $this->assertSame(
            'mail ' . MaskConstants::MASK_EMAIL,
            $this->processorOf($container)->regExpMessage('mail ' . TestConstants::EMAIL_TEST)
        );
    }

    public function testShippedConfigDoesNotRegisterItself(): void
    {
        $channel = new Logger('single', [new TestHandler()]);
        $log = new SpyLogManager(['single' => $channel]);
        $this->bootProvider($this->shippedConfig(), $log, ['single']);

        $this->assertSame([], $channel->getProcessors());
    }

    public function testAutoRegisterMasksWhatAChannelWrites(): void
    {
        $handler = new TestHandler();
        $channel = new Logger('single', [$handler]);
        $gdpr = $this->shippedConfig(['GDPR_AUTO_REGISTER' => 'true']);

        $this->bootProvider($gdpr, new SpyLogManager(['single' => $channel]), ['single']);
        $channel->info('mail ' . TestConstants::EMAIL_TEST);

        $this->assertSame('mail ' . MaskConstants::MASK_EMAIL, $handler->getRecords()[0]->message);
    }

    /**
     * A stack channel copies the processors of its members, so a second push would mask twice.
     */
    public function testAutoRegisterDoesNotAttachTheSameProcessorTwice(): void
    {
        $channel = new Logger('single', [new TestHandler()]);
        $gdpr = ['auto_register' => true, 'channels' => ['single', 'stack']];

        $this->bootProvider(
            $gdpr,
            new SpyLogManager(['single' => $channel, 'stack' => $channel]),
            ['single', 'stack']
        );

        $this->assertCount(1, $channel->getProcessors());
    }

    /**
     * Laravel adds its own processor to a channel first, which copies Context::add() to "extra".
     */
    public function testAutoRegisterMasksWhatEarlierProcessorsAdd(): void
    {
        $handler = new TestHandler();
        $addExtra = static fn(LogRecord $record): LogRecord => $record->with(
            extra: $record->extra + [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST]
        );
        $channel = new Logger('single', [$handler], [$addExtra]);

        $this->bootProvider(
            ['auto_register' => true, 'channels' => ['single']],
            new SpyLogManager(['single' => $channel]),
            ['single']
        );
        $channel->info('x');

        $this->assertSame(
            [TestConstants::CONTEXT_EMAIL => MaskConstants::MASK_EMAIL],
            $handler->getRecords()[0]->extra
        );
    }

    /**
     * A stack of two masked channels holds the processor twice before this provider sees it.
     */
    public function testAutoRegisterLeavesOneCopyInAStackAndKeepsTheOrderOfTheOthers(): void
    {
        $first = static fn(LogRecord $record): LogRecord => $record;
        $second = static fn(LogRecord $record): LogRecord => $record;
        $single = new Logger('single', [new TestHandler()]);
        $stack = new Logger('stack', [new TestHandler()], [$first, $second]);
        $log = new SpyLogManager(['single' => $single, 'stack' => $stack]);
        $gdpr = ['auto_register' => true, 'channels' => ['single', 'stack', 'stack']];

        $container = $this->bootProvider($gdpr, $log, ['single', 'stack']);

        $this->assertSame(
            [$first, $second, $this->processorOf($container)],
            $stack->getProcessors()
        );
    }

    public function testAnUnwritableDefaultLogDoesNotStopTheApplication(): void
    {
        $errorLog = (string) tempnam(sys_get_temp_dir(), 'gdpr');
        $previous = (string) ini_set('error_log', $errorLog);
        $log = new SpyLogManager(['single' => new RuntimeException('driver missing')]);
        $log->failure = new RuntimeException('Permission denied');

        try {
            $gdpr = ['auto_register' => true, 'channels' => ['single']];
            $this->bootProvider($gdpr, $log, ['single']);

            $this->assertStringContainsString(
                'GDPR masking is not active on a log channel',
                (string) file_get_contents($errorLog)
            );
        } finally {
            ini_set('error_log', $previous);
            unlink($errorLog);
        }
    }

    /**
     * Laravel logs an emergency when a channel is not defined, on every boot.
     */
    public function testAutoRegisterSkipsUndefinedChannels(): void
    {
        $channel = new Logger('single', [new TestHandler()]);
        $log = new SpyLogManager(['single' => $channel]);

        $gdpr = ['auto_register' => true, 'channels' => ['daily', 'single']];
        $this->bootProvider($gdpr, $log, ['single']);

        $this->assertSame([], $log->records);
        $this->assertCount(1, $channel->getProcessors());
    }

    public function testAFailedAttachIsReportedAsAnErrorAndTheNextChannelIsStillMasked(): void
    {
        $channel = new Logger('daily', [new TestHandler()]);
        $log = new SpyLogManager([
            'single' => new RuntimeException('driver missing'),
            'daily' => $channel,
        ]);

        $this->bootProvider(
            ['auto_register' => true, 'channels' => ['single', 'daily']],
            $log,
            ['single', 'daily']
        );

        $this->assertCount(1, $log->records);
        $this->assertSame('error', $log->records[0]['level']);
        $this->assertStringContainsString(
            "channel 'single': driver missing",
            $log->records[0][TestConstants::FIELD_MESSAGE]
        );
        $this->assertCount(1, $channel->getProcessors());
    }

    public function testAuditEntriesGoToTheConfiguredChannelWithoutTheOriginalValue(): void
    {
        $handler = new TestHandler();
        $container = $this->bootProvider(
            [
                'field_paths' => ['name' => '[NAME]'],
                'audit_logging' => ['enabled' => true, 'channel' => 'my-audit'],
            ],
            new SpyLogManager(['my-audit' => new Logger('my-audit', [$handler])])
        );

        $this->processorOf($container)->getOrchestrator()->processContext(['name' => 'Jane']);

        $this->assertCount(1, $handler->getRecords());
        $this->assertSame('name', $handler->getRecords()[0]->context['path']);
        $this->assertStringNotContainsString(
            'Jane',
            serialize($handler->getRecords()[0]->toArray())
        );
    }

    /**
     * A driver of another package can return any PSR-3 logger, which has no processors.
     */
    public function testAChannelThatIsNotMonologIsReportedOnce(): void
    {
        $log = new SpyLogManager(['custom' => new NullLogger()]);

        $this->bootProvider(
            ['auto_register' => true, 'channels' => ['custom']],
            $log,
            ['custom']
        );

        $this->assertCount(1, $log->records);
        $message = $log->records[0][TestConstants::FIELD_MESSAGE];
        $this->assertStringContainsString('The channel is not a Monolog logger', $message);
        $this->assertSame(1, substr_count($message, "channel 'custom'"));
    }

    public function testTheFacadeUsesTheRegisteredProcessor(): void
    {
        $this->bootProvider($this->shippedConfig(), new SpyLogManager());

        $this->assertSame(
            'mail ' . MaskConstants::MASK_EMAIL,
            Gdpr::regExpMessage('mail ' . TestConstants::EMAIL_TEST)
        );
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheCommandsAreOnlyAddedInTheConsole(bool $inConsole): void
    {
        $container = $this->bootProvider(
            $this->shippedConfig(),
            new SpyLogManager(),
            inConsole: $inConsole
        );
        $artisan = new Artisan($container, new Dispatcher($container), '1');

        $this->assertSame($inConsole, $artisan->has('gdpr:debug'));
        $this->assertSame($inConsole, $artisan->has('gdpr:test-pattern'));
    }
}

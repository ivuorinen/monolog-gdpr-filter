<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use ArrayObject;
use DateTimeImmutable;
use Ivuorinen\MonologGdprFilter\ContextProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\JsonMasker;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\RecursiveProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestException;
use Tests\TestHelpers;

/**
 * Cases in which the pipeline passed data on without masking it, or stopped working.
 */
#[CoversClass(GdprProcessor::class)]
#[CoversClass(MaskingOrchestrator::class)]
#[CoversClass(RecursiveProcessor::class)]
#[CoversClass(ContextProcessor::class)]
#[CoversClass(JsonMasker::class)]
final class MaskingPipelineRegressionTest extends TestCase
{
    use TestHelpers;

    /**
     * Run a callback with PCRE limits low enough to make a harmless pattern fail.
     *
     * The callback has to create the processor itself. A pattern that was compiled before keeps
     * using JIT, which ignores the lower limit.
     */
    private function withLowBacktrackLimit(callable $callback): mixed
    {
        $jit = (string) ini_set('pcre.jit', '0');
        $limit = (string) ini_set('pcre.backtrack_limit', '200');

        try {
            return $callback();
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testASubjectThatPcreGivesUpOnIsRedacted(): void
    {
        $audit = [];
        $subject = 'id-' . str_repeat('secret ', 80) . 'number 123456789';

        $masked = $this->withLowBacktrackLimit(function () use (&$audit, $subject): string {
            $processor = new GdprProcessor(
                ['/id-.*secret.*-\d+/' => Mask::MASK_MASKED],
                auditLogger: function (string $path) use (&$audit): void {
                    $audit[] = $path;
                }
            );

            return $processor->maskMessage($subject);
        });

        $this->assertSame(Mask::MASK_REDACTED, $masked);
        $this->assertSame(['preg_replace_error'], $audit);
    }

    /**
     * Only the orchestrator accepts such a pattern. It never worked, so it hides nothing.
     */
    public function testAPatternThatDoesNotCompileIsReportedAndTheOthersStillApply(): void
    {
        $audit = [];
        $orchestrator = new MaskingOrchestrator(
            [self::INVALID_REGEX => '[X]', TestConstants::PATTERN_EMAIL_FULL => Mask::MASK_EMAIL],
            auditLogger: function (string $path) use (&$audit): void {
                $audit[] = $path;
            }
        );
        set_error_handler(static fn(): bool => true);

        try {
            $masked = $orchestrator->applyPatterns('mail ' . TestConstants::EMAIL_TEST);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('mail ' . Mask::MASK_EMAIL, $masked);
        $this->assertSame(['preg_replace_error'], $audit);
    }

    public function testExtraDataFromOtherProcessorsIsMasked(): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());
        $record = $this->createLogRecord(extra: [
            'ip' => TestConstants::IP_ADDRESS,
            'web' => ['referrer' => 'https://app.test/?mail=' . TestConstants::EMAIL_TEST],
            'line' => 42,
        ]);

        $this->assertSame(
            [
                'ip' => '***IPv4***',
                'web' => ['referrer' => 'https://app.test/?mail=' . Mask::MASK_EMAIL],
                'line' => 42,
            ],
            $processor($record)->extra
        );
    }

    /**
     * An unrelated field rule must not change how the rest of the context is masked.
     *
     * @return array<string, array{array<string, FieldMaskConfig|string>}>
     */
    public static function unrelatedRuleProvider(): array
    {
        return ['no field rule' => [[]], 'an unrelated field rule' => [['id' => '[ID]']]];
    }

    /**
     * @param array<string, FieldMaskConfig|string> $fieldPaths
     */
    #[DataProvider('unrelatedRuleProvider')]
    public function testTypeMasksAndDepthLimitDoNotDependOnFieldRules(array $fieldPaths): void
    {
        $audit = [];
        $processor = new GdprProcessor(
            patterns: DefaultPatterns::get(),
            fieldPaths: $fieldPaths,
            auditLogger: function (string $path) use (&$audit): void {
                $audit[] = $path;
            },
            maxDepth: 2,
            dataTypeMasks: ['integer' => '0']
        );

        $context = [
            'count' => 5,
            'mail' => TestConstants::EMAIL_TEST,
            'a' => ['b' => ['c' => TestConstants::EMAIL_TEST]],
        ];

        $this->assertSame(
            ['count' => 0, 'mail' => Mask::MASK_EMAIL, 'a' => ['b' => [Mask::MASK_REDACTED]]],
            $processor($this->createLogRecord(context: $context))->context
        );
        $this->assertSame(['count', 'max_depth_reached'], $audit);
    }

    /**
     * @param array<string, FieldMaskConfig|string> $fieldPaths
     */
    #[DataProvider('unrelatedRuleProvider')]
    public function testArrayMaskDoesNotDependOnFieldRules(array $fieldPaths): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            $fieldPaths,
            dataTypeMasks: ['array' => Mask::MASK_ARRAY]
        );

        $this->assertSame(
            ['list' => [Mask::MASK_ARRAY]],
            $orchestrator->processContext(['list' => ['a' => 1]])
        );
    }

    public function testArrayMaskKeepsAFieldThatARuleHandled(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            ['user.profile.name' => '[NAME]'],
            dataTypeMasks: ['array' => Mask::MASK_ARRAY]
        );

        $this->assertSame(
            ['user' => ['profile' => ['name' => '[NAME]', 'tags' => [Mask::MASK_ARRAY]]]],
            $orchestrator->processContext([
                'user' => ['profile' => ['name' => 'Jane', 'tags' => ['x']]],
            ])
        );
    }

    public function testAFailingCallbackUsesTheReplacementOfTheFieldRule(): void
    {
        $failing = static fn(): never => throw new TestException('broken');
        $orchestrator = new MaskingOrchestrator(
            DefaultPatterns::get(),
            ['name' => FieldMaskConfig::replace('[NAME]'), 'code' => FieldMaskConfig::remove()],
            ['name' => $failing, 'code' => $failing, 'mail' => $failing]
        );

        $this->assertSame(
            ['name' => '[NAME]', 'code' => Mask::MASK_REDACTED, 'mail' => Mask::MASK_REDACTED],
            $orchestrator->processContext([
                'name' => 'Jane',
                'code' => 'abc',
                'mail' => TestConstants::EMAIL_TEST,
            ])
        );
    }

    public function testAReplacedAuditLoggerReceivesNothingMore(): void
    {
        $old = [];
        $new = [];
        $processor = new GdprProcessor(
            DefaultPatterns::get(),
            auditLogger: function (string $path) use (&$old): void {
                $old[] = $path;
            },
            dataTypeMasks: ['integer' => '0']
        );
        $record = $this->createLogRecord(
            '{"mail": "' . TestConstants::EMAIL_TEST . '"}',
            ['count' => 5]
        );

        $processor->setAuditLogger(function (string $path) use (&$new): void {
            $new[] = $path;
        });
        $processor($record);
        $processor->setAuditLogger(null);
        $processor($record);

        $this->assertSame([], $old);
        $this->assertSame(['json_masked', 'count'], $new);
    }

    /**
     * The message of the exception may quote the value, so only its class is reported.
     */
    public function testAFailingAuditLoggerDoesNotStopMasking(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gdpr');
        $setting = (string) ini_set('error_log', $file);
        $rule = static fn(): never => throw new TestException('rule');

        try {
            $processor = new GdprProcessor(
                DefaultPatterns::get(),
                ['name' => '[NAME]'],
                auditLogger: static function (string $path, mixed $original): never {
                    throw new TestException('sink down while writing ' . $original);
                },
                conditionalRules: ['broken' => $rule]
            );
            $context = $processor($this->createLogRecord(context: ['name' => 'Jane']))->context;
            $reported = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $setting);
            unlink($file);
        }

        $this->assertSame(['name' => '[NAME]'], $context);
        $this->assertSame(
            2,
            substr_count($reported, 'GDPR audit logger failed: ' . TestException::class)
        );
        $this->assertStringNotContainsString('Jane', $reported);
    }

    /**
     * @return array<string, array{FieldMaskConfig|string|null, array<string, mixed>}>
     */
    public static function flatKeyRuleProvider(): array
    {
        $masked = [TestConstants::FIELD_USER_PASSWORD => '[P]'];

        return [
            'replace' => [FieldMaskConfig::replace('[P]'), $masked],
            'string' => ['[P]', $masked],
            'regex' => [FieldMaskConfig::regexMask('/\w+/', '[P]'), $masked],
            'remove' => [FieldMaskConfig::remove(), []],
            'callback' => [null, $masked],
        ];
    }

    /**
     * ECS and OpenTelemetry contexts use keys like this. The mask went to a second, nested key.
     *
     * @param array<string, mixed> $expected
     */
    #[DataProvider('flatKeyRuleProvider')]
    public function testRulesMaskAFlatDottedKeyInPlace(
        FieldMaskConfig|string|null $rule,
        array $expected
    ): void {
        $field = TestConstants::FIELD_USER_PASSWORD;
        $processor = new GdprProcessor(
            [],
            $rule === null ? [] : [$field => $rule],
            $rule === null ? [$field => static fn(): string => '[P]'] : []
        );

        $record = $this->createLogRecord(context: [$field => 'hunter2']);
        $this->assertSame($expected, $processor($record)->context);
    }

    /**
     * The compact form went through the whole masker again, which doubled the work per level:
     * 8 KB took 7 seconds at level 11.
     */
    public function testJsonStringsInsideJsonStringsTakeLinearTime(): void
    {
        $text = str_repeat('ordinary text ', 100);
        for ($level = 0; $level < 14; $level++) {
            $text = '[ ' . json_encode($text, JSON_THROW_ON_ERROR) . ']';
        }

        $start = microtime(true);
        $masked = $this->createProcessor(DefaultPatterns::get())->regExpMessage($text);

        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertSame($text, $masked);
    }

    /**
     * A pattern with a key needs the compact form of the JSON. A float would change the number.
     */
    public function testAPatternWithAKeyKeepsTheDigitsOfALargeNumber(): void
    {
        $processor = $this->createProcessor(['/"(pin)":"[^"]*"/' => '"$1":"#"']);

        $this->assertSame(
            '{"id":12345678901234567890,"pin":"#","none":{}}',
            $processor->regExpMessage('{"id": 12345678901234567890, "pin": "1234", "none": {}}')
        );
    }

    /**
     * JSON is recognised as a whole or inside other text, and both have to give the same result.
     *
     * @return array<string, array{string, string}>
     */
    public static function jsonPositionProvider(): array
    {
        return [
            'object' => ['{"n": 5}', '{"n":0}'],
            'list' => ['[5, "a"]', '[0,"a"]'],
            'escaped quote before a bracket' => ['{"a": "q\"[", "n": 5}', '{"a":"q\"[","n":0}'],
        ];
    }

    #[DataProvider('jsonPositionProvider')]
    public function testJsonIsMaskedTheSameWayAnywhereInText(string $json, string $expected): void
    {
        $processor = $this->createProcessor([], dataTypeMasks: ['integer' => '0']);

        foreach (['', ' ', "\n", 'x ', ' x', '] '] as $around) {
            $this->assertSame($expected . $around, $processor->regExpMessage($json . $around));
            $this->assertSame($around . $expected, $processor->regExpMessage($around . $json));
        }
    }

    /**
     * Without arguments in the trace, an exception says nothing about the data it was thrown for.
     */
    public function testArgumentsAreRemovedFromExceptionsWithAHarmlessMessage(): void
    {
        $ignore = (string) ini_set('zend.exception_ignore_args', '0');
        $length = (string) ini_set('zend.exception_string_param_max_len', '15');

        try {
            $login = static fn(string $password): TestException => new TestException('No login');
            $exception = new TestException('Outer', 0, $login('hunter2'));
            $this->assertStringContainsString('hunter2', (string) $exception);

            $record = $this->createLogRecord('x', ['exception' => $exception]);
            $masked = $this->createProcessor(DefaultPatterns::get())($record)->context['exception'];
            $this->assertInstanceOf(TestException::class, $masked);
            $this->assertStringContainsString('No login', (string) $masked);
            $this->assertStringNotContainsString('hunter2', (string) $masked);
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
            ini_set('zend.exception_string_param_max_len', $length);
        }

        $this->assertSame('Outer', $masked->getMessage());
        $this->assertSame($exception->getLine(), $masked->getLine());
        $this->assertSame([], array_column($masked->getPrevious()?->getTrace() ?? [], 'args'));
    }

    /**
     * Only the last pattern knows a long key of capitals and digits.
     */
    public function testAKeyOfCapitalsAndDigitsIsMasked(): void
    {
        $this->assertSame(
            Mask::MASK_APIKEY,
            $this->createProcessor(DefaultPatterns::get())->maskMessage('ZXCV7TYUI9PLKJH2GFDSQ')
        );
    }

    /**
     * An entry that was masked before it is logged, as the Laravel middleware does.
     */
    public function testValuesThatAreMaskedAlreadyAreNotMaskedAgain(): void
    {
        $handler = new TestHandler();
        $hash = static fn(mixed $value): string => 'h(' . $value . ')';
        $audit = [];
        $processor = new GdprProcessor(
            DefaultPatterns::get(),
            [TestConstants::FIELD_USER_NAME => FieldMaskConfig::replace('[NAME]')],
            ['id' => $hash],
            function (string $path) use (&$audit): void {
                $audit[] = $path;
            }
        );
        $logger = new Logger('test', [$handler], [$processor]);
        $masked = $processor->getOrchestrator()->processContext(['id' => '7', 'url' => '/a']);

        // Laravel adds the context that the application shares between entries
        $processor->logMasked($masked, static function (array $context) use ($logger): void {
            $logger->info(TestConstants::EMAIL_TEST, ['user' => ['name' => 'Jane']] + $context);
            $logger->info('changed', ['id' => '8'] + $context);
        });
        $logger->info('later', $masked);

        $this->assertSame(
            [
                [Mask::MASK_EMAIL, ['user' => ['name' => '[NAME]'], 'id' => 'h(7)', 'url' => '/a']],
                ['changed', ['id' => 'h(8)', 'url' => '/a']],
                ['later', ['id' => 'h(h(7))', 'url' => '/a']],
            ],
            array_map(
                static fn(LogRecord $record): array => [$record->message, $record->context],
                $handler->getRecords()
            )
        );
        $this->assertSame(['id', TestConstants::FIELD_USER_NAME, 'id', 'id'], $audit);
    }

    /**
     * Only the same value under the same key was masked before.
     */
    public function testAValueThatIsOnlySimilarIsMaskedAsUsual(): void
    {
        $processor = $this->createProcessor(DefaultPatterns::get());
        $context = [];

        $processor->logMasked(
            ['removed' => null, 'changed' => true],
            function () use ($processor, &$context): void {
                $entry = ['changed' => TestConstants::EMAIL_TEST];
                $context = $processor($this->createLogRecord('x', $entry))->context;
            }
        );

        $this->assertSame(['changed' => Mask::MASK_EMAIL], $context);
    }

    /**
     * A pseudonym can look like the real number of somebody else. Another entry can be written
     * before the masked one, for example by a processor that runs first.
     */
    public function testAnEqualValueOfAnotherEntryIsMaskedAsUsual(): void
    {
        $next = static fn(mixed $value): string => (string) ((int) $value + 1);
        $processor = $this->createProcessor([], [], ['id' => $next]);
        $masked = $processor->getOrchestrator()->processContext(['id' => '7', 'url' => '/a']);
        $log = fn(array $context): array =>
            $processor($this->createLogRecord('x', $context))->context;
        $contexts = [];

        $processor->logMasked(
            $masked,
            static function (array $context) use ($processor, $log, &$contexts): void {
                $contexts['other'] = $log(['id' => '8', 'url' => '/a']);
                $processor->logMasked(['id' => '8'], static function () use ($log, &$contexts): void {
                    $contexts['nested'] = $log(['id' => '8']);
                });
                $contexts['intended'] = $log($context);
                $contexts['with shared data'] = $log(array_merge(['app' => 'shop'], $context));
                $processor->logMasked(
                    $context,
                    static function (array $same) use ($log, &$contexts): void {
                        $contexts['passed on'] = $log($same);
                    }
                );
                $contexts['rebuilt'] = $log(array_map(strval(...), $context));
                $context['id'] = '20';
                $contexts['overwritten'] = $log($context);
            }
        );

        $this->assertSame(['id' => '8', 'url' => '/a'], $masked);
        $this->assertEquals(
            [
                'other' => ['id' => '9', 'url' => '/a'],
                'nested' => ['id' => '9'],
                'intended' => $masked,
                'with shared data' => ['app' => 'shop'] + $masked,
                'passed on' => $masked,
                'rebuilt' => ['id' => '9', 'url' => '/a'],
                'overwritten' => ['id' => '21', 'url' => '/a'],
            ],
            $contexts
        );
    }

    /**
     * Items that are masked again came first, and a list was then written as a JSON object.
     */
    public function testLogMaskedKeepsTheOrderOfTheItems(): void
    {
        $processor = $this->createProcessor(
            DefaultPatterns::get(),
            ['removed' => FieldMaskConfig::remove()]
        );
        $email = TestConstants::EMAIL_TEST;
        $date = new DateTimeImmutable();
        $contexts = [];

        foreach ([['a', &$email, 'b', $date], ['x' => 'a', 'y' => $date, 'z' => 'b']] as $masked) {
            $processor->logMasked(
                $masked,
                function (array $context) use ($processor, &$contexts): void {
                    $record = $this->createLogRecord('x', $context + ['removed' => 'c']);
                    $contexts[] = $processor($record)->context;
                }
            );
        }

        $this->assertSame(
            [['a', Mask::MASK_EMAIL, 'b', $date], ['x' => 'a', 'y' => $date, 'z' => 'b']],
            $contexts
        );
        $this->assertSame(TestConstants::EMAIL_TEST, $email);
    }

    /**
     * The object stays the same instance when somebody writes to it on the way to the channel.
     */
    public function testAnObjectThatChangesAfterItWasMaskedIsMaskedAgain(): void
    {
        $processor = $this->createProcessor(DefaultPatterns::get());
        $user = new ArrayObject();
        $masked = $processor->getOrchestrator()->processContext(['user' => $user, 'list' => [$user]]);
        $context = [];

        $processor->logMasked($masked, function (array $entry) use ($processor, &$context): void {
            $entry['user'][TestConstants::CONTEXT_EMAIL] = TestConstants::EMAIL_TEST;
            $context = $processor($this->createLogRecord('x', $entry))->context;
        });

        $email = [TestConstants::CONTEXT_EMAIL => Mask::MASK_EMAIL];
        $this->assertSame(['user' => $email, 'list' => [$email]], $context);
    }

    /**
     * A copy of an array shares its references, so the change reaches the copy too.
     */
    public function testAReferenceThatChangesAfterItWasMaskedIsMaskedAgain(): void
    {
        $processor = $this->createProcessor(DefaultPatterns::get());
        $value = Mask::MASK_EMAIL;
        $masked = ['top' => &$value, 'list' => [[&$value]]];
        $context = [];

        $processor->logMasked(
            $masked,
            function (array $entry) use ($processor, &$value, &$context): void {
                $value = TestConstants::EMAIL_TEST;
                $context = $processor($this->createLogRecord('x', $entry))->context;
            }
        );

        $this->assertSame(
            ['top' => Mask::MASK_EMAIL, 'list' => [[Mask::MASK_EMAIL]]],
            $context
        );
    }

    /**
     * The search for objects had no limit. PHP crashed on an array that contains itself, and on one
     * with 10,000 levels.
     */
    public function testLogMaskedTakesAnArrayOfAnyDepth(): void
    {
        $cyclic = ['id' => 1];
        $cyclic['self'] = &$cyclic;
        $deep = [TestConstants::EMAIL_TEST];
        for ($level = 0; $level < 20000; $level++) {
            $deep = [$deep];
        }

        $processor = new GdprProcessor(DefaultPatterns::get(), [], [], null, 3);
        $context = [];

        $processor->logMasked(
            ['cyclic' => $cyclic, 'deep' => $deep],
            function (array $entry) use ($processor, &$context): void {
                $context = $processor($this->createLogRecord('x', $entry))->context;
            }
        );

        $cut = [Mask::MASK_REDACTED];
        $this->assertSame(
            ['cyclic' => ['id' => 1, 'self' => ['id' => 1, 'self' => $cut]], 'deep' => [[$cut]]],
            $context
        );
    }

    /**
     * An array as deep as the limit allows is a result of the processor, so it is not masked again.
     */
    public function testAnArrayAtTheDepthLimitIsNotMaskedAgain(): void
    {
        $calls = 0;
        $processor = new GdprProcessor(
            [],
            [],
            ['a.b' => function (mixed $value) use (&$calls): string {
                $calls++;

                return 'h(' . json_encode($value, JSON_THROW_ON_ERROR) . ')';
            }],
            null,
            2
        );
        $masked = $processor->getOrchestrator()->processContext(['a' => ['b' => 1, 'c' => [[2]]]]);
        $context = [];

        $processor->logMasked($masked, function (array $entry) use ($processor, &$context): void {
            $context = $processor($this->createLogRecord('x', $entry))->context;
        });

        $this->assertSame(['a' => ['b' => 'h(1)', 'c' => [Mask::MASK_REDACTED]]], $masked);
        $this->assertSame($masked, $context);
        $this->assertSame(1, $calls);
    }
}

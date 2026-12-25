<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\RecursiveProcessor;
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
}

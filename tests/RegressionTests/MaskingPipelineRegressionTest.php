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
use RuntimeException;
use Tests\TestConstants;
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
        $rule = static fn(): never => throw new RuntimeException('rule');

        try {
            $processor = new GdprProcessor(
                DefaultPatterns::get(),
                ['name' => '[NAME]'],
                auditLogger: static function (string $path, mixed $original): never {
                    throw new RuntimeException('sink down while writing ' . $original);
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
        $this->assertSame(2, substr_count($reported, 'GDPR audit logger failed: RuntimeException'));
        $this->assertStringNotContainsString('Jane', $reported);
    }
}

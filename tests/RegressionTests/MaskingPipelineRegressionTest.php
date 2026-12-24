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

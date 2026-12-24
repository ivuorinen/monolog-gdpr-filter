<?php

declare(strict_types=1);

namespace Tests\Laravel\Commands;

use Illuminate\Console\Command;
use Ivuorinen\MonologGdprFilter\Exceptions\CommandExecutionException;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Commands\GdprDebugCommand;
use Ivuorinen\MonologGdprFilter\Laravel\Commands\GdprTestPatternCommand;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Laravel\ArrayConfig;
use Tests\Laravel\ConsoleContainer;
use Tests\TestConstants;

/**
 * Both commands are diagnostic tools, so a wrong or missing answer is the defect to catch.
 */
#[CoversClass(GdprDebugCommand::class)]
#[CoversClass(GdprTestPatternCommand::class)]
final class GdprCommandsTest extends TestCase
{
    /**
     * @param array<string, mixed> $gdpr
     */
    private function tester(Command $command, array $gdpr = []): CommandTester
    {
        $container = new ConsoleContainer();
        $container->instance('config', new ArrayConfig(['gdpr' => $gdpr]));
        $container->instance(
            'gdpr.processor',
            new GdprProcessor(GdprProcessor::getDefaultPatterns())
        );
        $command->setLaravel($container);

        return new CommandTester($command);
    }

    private function testPattern(
        string $pattern,
        string $subject,
        bool $validate = false
    ): CommandTester {
        $tester = $this->tester(new GdprTestPatternCommand());
        $tester->execute([
            'pattern' => $pattern,
            'replacement' => MaskConstants::MASK_MASKED,
            'test-string' => $subject,
            '--validate' => $validate,
        ]);

        return $tester;
    }

    public function testShowPatternsListsTheDefaultsWhenNoneAreConfigured(): void
    {
        foreach ([[], ['patterns' => null], ['patterns' => []]] as $gdpr) {
            $tester = $this->tester(new GdprDebugCommand(), $gdpr);

            $this->assertSame(0, $tester->execute(['--show-patterns' => true]));
            $this->assertStringContainsString('using defaults', $tester->getDisplay());
            $this->assertStringContainsString(
                'Total patterns: ' . count(GdprProcessor::getDefaultPatterns()),
                $tester->getDisplay()
            );
        }
    }

    public function testShowPatternsListsTheConfiguredPatterns(): void
    {
        $tester = $this->tester(new GdprDebugCommand(), [
            'patterns' => [TestConstants::PATTERN_SECRET => '[S]'],
        ]);
        $tester->execute(['--show-patterns' => true]);

        $this->assertStringContainsString(
            TestConstants::PATTERN_SECRET . ' => [S]',
            $tester->getDisplay()
        );
        $this->assertStringContainsString('Total patterns: 1', $tester->getDisplay());
    }

    public function testSummaryCountsTheDefaultsForAnEmptyList(): void
    {
        $tester = $this->tester(new GdprDebugCommand(), ['patterns' => []]);
        $tester->execute([]);

        $this->assertStringContainsString(
            'Patterns configured: ' . count(GdprProcessor::getDefaultPatterns()),
            $tester->getDisplay()
        );
    }

    public function testShowConfigReportsTheConfiguredValues(): void
    {
        $tester = $this->tester(new GdprDebugCommand(), [
            'auto_register' => false,
            'channels' => ['single', 'daily'],
            'max_depth' => 7,
            'audit_logging' => ['enabled' => true],
        ]);
        $tester->execute(['--show-config' => true]);

        $this->assertStringContainsString('Auto Register: No', $tester->getDisplay());
        $this->assertStringContainsString('Max Depth: 7', $tester->getDisplay());
        $this->assertStringContainsString('Audit Logging: Enabled', $tester->getDisplay());
        $this->assertStringContainsString('Channels: single, daily', $tester->getDisplay());
    }

    public function testSampleDataIsShownMasked(): void
    {
        $tester = $this->tester(new GdprDebugCommand());
        $tester->execute([
            '--test-data' => json_encode([
                TestConstants::FIELD_MESSAGE => 'mail ' . TestConstants::EMAIL_TEST,
                'context' => ['ssn' => TestConstants::SSN_US],
            ], JSON_THROW_ON_ERROR),
        ]);

        $output = $tester->getDisplay();
        $this->assertStringContainsString(
            'Processed Message: mail ' . MaskConstants::MASK_EMAIL,
            $output
        );
        $this->assertStringContainsString('"ssn": "' . MaskConstants::MASK_USSSN . '"', $output);
    }

    public function testSampleDataAcceptsANumberAsTheMessage(): void
    {
        $tester = $this->tester(new GdprDebugCommand());

        $data = json_encode([TestConstants::FIELD_MESSAGE => 123], JSON_THROW_ON_ERROR);

        $this->assertSame(0, $tester->execute(['--test-data' => $data]));
        $this->assertStringContainsString('Original Message: 123', $tester->getDisplay());
    }

    public function testSampleDataThatIsNotJsonIsRejected(): void
    {
        $tester = $this->tester(new GdprDebugCommand());

        $this->expectException(CommandExecutionException::class);
        $tester->execute(['--test-data' => '{not json']);
    }

    public function testAMatchShowsTheResultAndTheMatchedText(): void
    {
        $tester = $this->testPattern(TestConstants::PATTERN_SECRET, 'a secret here', true);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Pattern is valid and secure', $tester->getDisplay());
        $this->assertStringContainsString('Pattern matched!', $tester->getDisplay());
        $this->assertStringContainsString(
            'Result: a ' . MaskConstants::MASK_MASKED . ' here',
            $tester->getDisplay()
        );
        $this->assertStringContainsString('[0]: secret', $tester->getDisplay());
    }

    /**
     * The processor decodes and re-encodes JSON, which changes the text without any match.
     */
    /**
     * The processor decodes JSON first, so it finds values that the raw text does not show.
     */
    public function testAMatchInsideEscapedJsonIsReported(): void
    {
        $tester = $this->testPattern('/john/', '{"a":"\u006aohn"}');

        $this->assertStringContainsString('Pattern matched!', $tester->getDisplay());
        $this->assertStringContainsString(
            '{"a":"' . MaskConstants::MASK_MASKED . '"}',
            $tester->getDisplay()
        );
    }

    public function testReformattedJsonIsNotReportedAsAMatch(): void
    {
        $tester = $this->testPattern('/zzz/', '{ "a" : 1.0 }');

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('No match found', $tester->getDisplay());
        $this->assertStringNotContainsString('Pattern matched!', $tester->getDisplay());
    }

    public function testAnInvalidPatternIsReportedInsteadOfThrown(): void
    {
        foreach ([false, true] as $validate) {
            $tester = $this->testPattern('/[/', 'text', $validate);

            $this->assertSame(1, $tester->getStatusCode());
            $this->assertStringContainsString('failed: ', $tester->getDisplay());
        }
    }

    public function testAnEmptyPatternIsRejected(): void
    {
        $tester = $this->testPattern('', 'text');

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Pattern cannot be empty', $tester->getDisplay());
    }
}

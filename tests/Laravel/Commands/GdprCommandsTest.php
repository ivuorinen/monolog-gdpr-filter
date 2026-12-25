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
use PHPUnit\Framework\Attributes\TestWith;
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
#[CoversClass(CommandExecutionException::class)]
final class GdprCommandsTest extends TestCase
{
    /**
     * @param array<string, mixed> $gdpr
     */
    private function tester(
        Command $command,
        array $gdpr = [],
        bool $isRegistered = true
    ): CommandTester {
        $container = new ConsoleContainer();
        $container->instance('config', new ArrayConfig(['gdpr' => $gdpr]));
        if ($isRegistered) {
            $container->instance(
                'gdpr.processor',
                new GdprProcessor(GdprProcessor::getDefaultPatterns())
            );
        }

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

    public function testShowConfigReportsTheDefaults(): void
    {
        $tester = $this->tester(new GdprDebugCommand());
        $tester->execute(['--show-config' => true]);

        $this->assertStringContainsString('Auto Register: Yes', $tester->getDisplay());
        $this->assertStringContainsString('Max Depth: 100', $tester->getDisplay());
        $this->assertStringContainsString('Audit Logging: Disabled', $tester->getDisplay());
        $this->assertStringContainsString('Channels: None', $tester->getDisplay());
    }

    public function testTheSummaryReportsAMissingProcessor(): void
    {
        $tester = $this->tester(new GdprDebugCommand(), isRegistered: false);

        $this->expectException(CommandExecutionException::class);
        $this->expectExceptionMessageIsOrContains('GDPR processor is not properly configured');
        $tester->execute([]);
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

    /**
     * @param array<string, mixed> $data
     */
    #[TestWith([['context' => 5]])]
    #[TestWith([[TestConstants::FIELD_MESSAGE => ['a list']]])]
    public function testSampleDataThatIsNoLogRecordIsRejected(array $data): void
    {
        $tester = $this->tester(new GdprDebugCommand());

        $this->expectException(CommandExecutionException::class);
        $this->expectExceptionMessageIsOrContains("operation 'data processing'");
        $tester->execute(['--test-data' => json_encode($data, JSON_THROW_ON_ERROR)]);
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

    /**
     * The processor decodes and re-encodes JSON, which changes the text without any match.
     */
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

    public function testAnEmptyTestStringIsRejected(): void
    {
        $tester = $this->testPattern(TestConstants::PATTERN_SECRET, '');

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Test string cannot be empty', $tester->getDisplay());
    }

    /**
     * The processor repairs malformed text, but the command cannot show what matched in it.
     */
    public function testTextThatThePatternCannotReadIsReported(): void
    {
        $tester = $this->testPattern('/a/u', "a \xC3\x28");

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('pattern matching', $tester->getDisplay());
        $this->assertStringContainsString('Malformed UTF-8', $tester->getDisplay());
    }

    /**
     * Artisan::call() passes the values on as they are.
     */
    public function testArgumentsFromCodeMayBeLists(): void
    {
        $tester = $this->tester(new GdprTestPatternCommand());
        $tester->execute([
            'pattern' => [TestConstants::PATTERN_SECRET],
            'replacement' => [MaskConstants::MASK_MASKED],
            'test-string' => ['a secret'],
            '--validate' => '1',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Pattern is valid and secure', $tester->getDisplay());
        $this->assertStringContainsString(
            'Result: a ' . MaskConstants::MASK_MASKED,
            $tester->getDisplay()
        );
    }
}

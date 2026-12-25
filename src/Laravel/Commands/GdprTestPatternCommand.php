<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Laravel\Commands;

use Illuminate\Console\Command;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Exceptions\CommandExecutionException;
use Ivuorinen\MonologGdprFilter\Exceptions\GdprProcessorException;

/**
 * Artisan command for testing GDPR regex patterns.
 *
 * This command allows developers to test regex patterns against sample data
 * to ensure they work correctly before deploying to production.
 *
 * @api
 * @psalm-suppress PropertyNotSetInConstructor
 */
class GdprTestPatternCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'gdpr:test-pattern
                           {pattern : The regex pattern to test}
                           {replacement : The replacement text}
                           {test-string : The string to test against}
                           {--validate : Validate the pattern for security}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test GDPR regex patterns against sample data';

    /**
     * Execute the console command.
     *
     * @psalm-return 0|1
     */
    public function handle(): int
    {
        $args = $this->extractAndNormalizeArguments();
        $pattern = $args[0];
        $replacement = $args[1];
        $testString = $args[2];
        $validate = $args[3];

        $this->displayTestHeader($pattern, $replacement, $testString);

        if ($validate && !$this->validatePattern($pattern, $replacement)) {
            return 1;
        }

        return $this->executePatternTest($pattern, $replacement, $testString);
    }

    /**
     * Extract and normalize command arguments.
     *
     * @return array{string, string, string, bool}
     */
    private function extractAndNormalizeArguments(): array
    {
        $pattern = $this->argument('pattern');
        $replacement = $this->argument('replacement');
        $testString = $this->argument('test-string');
        $validate = $this->option('validate');

        $pattern = is_array($pattern) ? $pattern[0] : $pattern;
        $replacement = is_array($replacement) ? $replacement[0] : $replacement;
        $testString = is_array($testString) ? $testString[0] : $testString;
        $validate = is_bool($validate) ? $validate : (bool) $validate;

        return [
            (string) ($pattern ?? ''),
            (string) ($replacement ?? ''),
            (string) ($testString ?? ''),
            $validate,
        ];
    }

    /**
     * Display the test header with pattern information.
     */
    private function displayTestHeader(
        string $pattern,
        string $replacement,
        string $testString
    ): void {
        $this->info('Testing GDPR Pattern');
        $this->line('====================');
        $this->line('Pattern: ' . $pattern);
        $this->line('Replacement: ' . $replacement);
        $this->line('Test String: ' . $testString);
        $this->line('');
    }

    /**
     * Validate the pattern if requested.
     */
    private function validatePattern(string $pattern, string $replacement): bool
    {
        $this->info('Validating pattern...');
        try {
            GdprProcessor::validatePatternsArray([$pattern => $replacement]);
            $this->line('<info>✓</info> Pattern is valid and secure');
        } catch (GdprProcessorException $e) {
            $this->error('✗ Pattern validation failed: ' . $e->getMessage());
            return false;
        }

        $this->line('');
        return true;
    }

    /**
     * Execute the pattern test.
     *
     * Every exception of this library is reported as a failed test. An invalid pattern is an
     * expected input here, and a stack trace would hide the reason from the person testing it.
     *
     * @return 0|1
     */
    private function executePatternTest(
        string $pattern,
        string $replacement,
        string $testString
    ): int {
        $this->info('Testing pattern match...');

        try {
            $this->validateInputs($pattern, $testString);

            $processor = new GdprProcessor([$pattern => $replacement]);
            $result = $processor->regExpMessage($testString);

            $matches = $this->findMatches($pattern, $testString);
            // The processor decodes JSON and can find a value that the raw text only has escaped
            $this->displayTestResult($result, $matches !== [] || $result !== $testString);
            $this->showMatchDetails($matches);
        } catch (GdprProcessorException $exception) {
            $this->error('✗ Pattern test failed: ' . $exception->getMessage());
            return 1;
        }

        return 0;
    }

    /**
     * Validate inputs are not empty.
     *
     * @phpstan-assert non-empty-string $pattern
     * @psalm-assert non-empty-string $pattern
     */
    private function validateInputs(string $pattern, string $testString): void
    {
        if ($pattern === '' || $pattern === '0') {
            throw CommandExecutionException::forInvalidInput(
                'gdpr:test-pattern',
                'pattern',
                $pattern,
                'Pattern cannot be empty'
            );
        }

        if ($testString === '' || $testString === '0') {
            throw CommandExecutionException::forInvalidInput(
                'gdpr:test-pattern',
                'test-string',
                $testString,
                'Test string cannot be empty'
            );
        }
    }

    /**
     * Match the pattern against the test string.
     *
     * Comparing the result with the input is not enough for a verdict: a replacement can be equal
     * to the text that it replaces.
     *
     * @param non-empty-string $pattern
     * @return array<string>
     * @throws CommandExecutionException When PCRE cannot evaluate the pattern
     */
    private function findMatches(string $pattern, string $testString): array
    {
        $matches = [];
        if (preg_match($pattern, $testString, $matches) === false) {
            throw CommandExecutionException::forOperation(
                'gdpr:test-pattern',
                'pattern matching',
                preg_last_error_msg()
            );
        }

        return $matches;
    }

    /**
     * Display the test result.
     */
    private function displayTestResult(string $result, bool $matched): void
    {
        if (!$matched) {
            $this->line('<comment>-</comment> No match found - string unchanged');
        } else {
            $this->line('<info>✓</info> Pattern matched!');
            $this->line('Result: ' . $result);
        }
    }

    /**
     * Show detailed matching information.
     *
     * @param array<string> $matches
     */
    private function showMatchDetails(array $matches): void
    {
        if ($matches !== []) {
            $this->line('');
            $this->info('Match details:');
            foreach ($matches as $index => $match) {
                $this->line(sprintf('  [%s]: %s', $index, $match));
            }
        }
    }
}

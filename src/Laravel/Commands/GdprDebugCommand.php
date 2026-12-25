<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Laravel\Commands;

use Monolog\LogRecord;
use DateTimeImmutable;
use Monolog\Level;
use JsonException;
use Illuminate\Console\Command;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Exceptions\CommandExecutionException;

/**
 * Artisan command for debugging GDPR configuration and testing.
 *
 * This command provides information about the current GDPR configuration
 * and allows testing with sample log data.
 *
 * @api
 * @psalm-suppress PropertyNotSetInConstructor
 */
class GdprDebugCommand extends Command
{
    private const string COMMAND_NAME = 'gdpr:debug';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'gdpr:debug
                           {--test-data= : JSON string of sample data to test}
                           {--show-patterns : Show all configured patterns}
                           {--show-config : Show current configuration}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Debug GDPR configuration and test with sample data';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('GDPR Filter Debug Information');
        $this->line('=============================');

        $showConfig = (bool) $this->option('show-config');
        $showPatterns = (bool) $this->option('show-patterns');
        $testData = $this->option('test-data');
        $hasTestData = is_string($testData) && $testData !== '' && $testData !== '0';

        if ($showConfig) {
            $this->showConfiguration();
        }

        if ($showPatterns) {
            $this->showPatterns();
        }

        if ($hasTestData) {
            $this->testWithSampleData($testData);
        }

        if (!$showConfig && !$showPatterns && !$hasTestData) {
            $this->showSummary();
        }

        return 0;
    }

    /**
     * Show current GDPR configuration.
     */
    protected function showConfiguration(): void
    {
        $this->line('');
        $this->info('Current Configuration:');
        $this->line('----------------------');

        $config = $this->laravel->make('config')->get('gdpr', []);

        $this->line('Auto Register: ' . ($config['auto_register'] ?? true ? 'Yes' : 'No'));
        $this->line('Max Depth: ' . ($config['max_depth'] ?? 100));
        $this->line(
            'Audit Logging: '
            . (($config['audit_logging']['enabled'] ?? false) ? 'Enabled' : 'Disabled')
        );

        $channels = $config['channels'] ?? [];
        $this->line('Channels: ' . (empty($channels) ? 'None' : implode(', ', $channels)));

        $fieldPaths = $config['field_paths'] ?? [];
        $this->line('Field Paths: ' . count($fieldPaths) . ' configured');

        $customCallbacks = $config['custom_callbacks'] ?? [];
        $this->line('Custom Callbacks: ' . count($customCallbacks) . ' configured');
    }

    /**
     * Show all configured patterns.
     */
    protected function showPatterns(): void
    {
        $this->line('');
        $this->info('Configured Patterns:');
        $this->line('--------------------');

        $config = $this->laravel->make('config')->get('gdpr', []);
        /**
         * @var array<string, mixed> $patterns
         */
        $patterns = $config['patterns'] ?? [];

        if ($patterns === []) {
            $this->line('No patterns configured - using defaults');
            $patterns = GdprProcessor::getDefaultPatterns();
        }

        foreach ($patterns as $pattern => $replacement) {
            $this->line(sprintf('%s => %s', $pattern, $replacement));
        }

        $this->line('');
        $this->line('Total patterns: ' . count($patterns));
    }

    /**
     * Test GDPR processing with sample data.
     */
    protected function testWithSampleData(string $testData): void
    {
        $this->line('');
        $this->info('Testing with sample data:');
        $this->line('-------------------------');

        try {
            $data = json_decode($testData, true, 512, JSON_THROW_ON_ERROR);

            $processor = $this->laravel->make('gdpr.processor');

            $message = $data['message'] ?? 'Test message';

            // Test with a sample log record
            $logRecord = new LogRecord(
                datetime: new DateTimeImmutable(),
                channel: 'test',
                level: Level::Info,
                message: is_scalar($message) ? (string) $message : $message,
                context: $data['context'] ?? []
            );

            $result = $processor($logRecord);

            $this->line('Original Message: ' . $logRecord->message);
            $this->line('Processed Message: ' . $result->message);

            if ($logRecord->context !== []) {
                $this->line('');
                $this->line('Original Context:');
                $this->line((string)json_encode($logRecord->context, JSON_PRETTY_PRINT));

                $this->line('Processed Context:');
                $this->line((string)json_encode($result->context, JSON_PRETTY_PRINT));
            }
        } catch (JsonException $e) {
            throw CommandExecutionException::forJsonProcessing(
                self::COMMAND_NAME,
                $testData,
                $e->getMessage(),
                $e
            );
        } catch (\Throwable $e) {
            throw CommandExecutionException::forOperation(
                self::COMMAND_NAME,
                'data processing',
                $e->getMessage(),
                $e
            );
        }
    }

    /**
     * Show summary information.
     */
    protected function showSummary(): void
    {
        $this->line('');
        $this->info('Quick Summary:');
        $this->line('--------------');

        try {
            $this->laravel->make('gdpr.processor');
            $this->line('<info>✓</info> GDPR processor is registered and ready');

            $config = $this->laravel->make('config')->get('gdpr', []);
            // An empty list means "use the defaults", the same as in the service provider
            $patterns = ($config['patterns'] ?? []) ?: GdprProcessor::getDefaultPatterns();
            $this->line('Patterns configured: ' . count($patterns));
        } catch (\Throwable $exception) {
            throw CommandExecutionException::forOperation(
                self::COMMAND_NAME,
                'configuration check',
                'GDPR processor is not properly configured: ' . $exception->getMessage(),
                $exception
            );
        }

        $this->line('');
        $this->info('Available options:');
        $this->line('  --show-config    Show current configuration');
        $this->line('  --show-patterns  Show all regex patterns');
        $this->line('  --test-data      Test with JSON sample data');

        $this->line('');
        $this->info('Example usage:');
        $this->line('  php artisan gdpr:debug --show-config');
        $this->line(
            '  php artisan gdpr:debug --test-data=\'{"message":"Email: test@example.com"}\''
        );
    }
}

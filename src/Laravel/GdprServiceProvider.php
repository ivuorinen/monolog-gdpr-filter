<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Carbon;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Commands\GdprTestPatternCommand;
use Ivuorinen\MonologGdprFilter\Laravel\Commands\GdprDebugCommand;
use Ivuorinen\MonologGdprFilter\Exceptions\ServiceRegistrationException;
use Monolog\Logger;

/**
 * Laravel Service Provider for Monolog GDPR Filter.
 *
 * This service provider automatically registers the GDPR processor with Laravel's logging system
 * and provides configuration management and artisan commands.
 *
 * @api
 */
class GdprServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/gdpr.php', 'gdpr');

        $this->app->singleton('gdpr.processor', function (Container $app): GdprProcessor {
            $config = $app->make('config')->get('gdpr', []);

            // The shipped config documents an empty list as "use the defaults", so null alone
            // is not enough: an empty list would build a processor that masks nothing.
            $patterns = ($config['patterns'] ?? []) ?: GdprProcessor::getDefaultPatterns();
            $fieldPaths = $config['field_paths'] ?? [];
            $customCallbacks = $config['custom_callbacks'] ?? [];
            $maxDepth = (int) ($config['max_depth'] ?? 100);

            $auditLogger = null;
            if ($config['audit_logging']['enabled'] ?? false) {
                $auditChannel = $config['audit_logging']['channel'] ?? 'gdpr-audit';
                $auditLogger = function (
                    string $path,
                    mixed $original,
                    mixed $masked
                ) use ($auditChannel): void {
                    Log::channel($auditChannel)->info('GDPR Processing', [
                        'path' => $path,
                        'original_type' => gettype($original),
                        'was_masked' => $original !== $masked,
                        'timestamp' => Carbon::now()->toISOString(),
                    ]);
                };
            }

            return new GdprProcessor(
                $patterns,
                $fieldPaths,
                $customCallbacks,
                $auditLogger,
                $maxDepth
            );
        });

        $this->app->alias('gdpr.processor', GdprProcessor::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Publish configuration file
        $this->publishes([
            __DIR__ . '/../../config/gdpr.php' => $this->app->configPath('gdpr.php'),
        ], 'gdpr-config');

        // Register artisan commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                GdprTestPatternCommand::class,
                GdprDebugCommand::class,
            ]);
        }

        // Auto-register with Laravel's logging system if enabled
        if ($this->app->make('config')->get('gdpr.auto_register', true)) {
            $this->registerWithLogging();
        }
    }

    /**
     * Automatically register GDPR processor with Laravel's logging channels.
     *
     * Names without an entry in config/logging.php are skipped: the shipped list is a guess at
     * common channels, and asking Laravel for an undefined one logs an emergency on every boot.
     *
     * A channel that exists but cannot take the processor is reported as an error, because its
     * log entries are then written unmasked.
     */
    protected function registerWithLogging(): void
    {
        $config = $this->app->make('config');
        $logger = $this->app->make('log');
        $processor = $this->app->make('gdpr.processor');

        // Get channels to apply GDPR processing to
        $channels = $config->get('gdpr.channels', ['single', 'daily', 'stack']);
        $definedChannels = $config->get('logging.channels', []);

        foreach ($channels as $channelName) {
            if (!isset($definedChannels[$channelName])) {
                continue;
            }

            try {
                $this->attachProcessor($logger->channel($channelName), $processor, $channelName);
            } catch (\Throwable $e) {
                // Report the failure but continue with other channels
                $exception = $e instanceof ServiceRegistrationException
                    ? $e
                    : ServiceRegistrationException::forChannel($channelName, $e->getMessage(), $e);
                $this->reportFailure(
                    'GDPR masking is not active on a log channel: ' . $exception->getMessage()
                );
            }
        }
    }

    /**
     * Log an error, or use PHP's own error log when the default channel cannot be written either.
     *
     * This runs while the application starts, so an exception here would stop all of it.
     */
    private function reportFailure(string $message): void
    {
        try {
            Log::error($message);
        } catch (\Throwable) {
            error_log($message);
        }
    }

    /**
     * Put the processor last on the Monolog logger behind a channel.
     *
     * Laravel wraps Monolog and forwards pushProcessor() through __call(), so asking the wrapper
     * with method_exists() always answers no. The Monolog instance has to be unwrapped first.
     *
     * Monolog runs the processor that was pushed last first. Laravel pushes one that copies
     * Context::add() into "extra" when it creates a channel, so a processor that is only pushed
     * runs before it and leaves that data unmasked.
     *
     * A stack copies the processors of its member channels when it is created. The processor may
     * therefore be present already, and a second copy would mask and audit every entry twice.
     *
     * @throws ServiceRegistrationException When the channel is not backed by Monolog
     */
    private function attachProcessor(
        object $channel,
        GdprProcessor $processor,
        string $channelName
    ): void {
        $monolog = method_exists($channel, 'getLogger') ? $channel->getLogger() : $channel;

        if (!$monolog instanceof Logger) {
            throw ServiceRegistrationException::forChannel(
                $channelName,
                'The channel is not a Monolog logger'
            );
        }

        $others = [];
        while ($monolog->getProcessors() !== []) {
            $other = $monolog->popProcessor();
            if ($other !== $processor) {
                $others[] = $other;
            }
        }

        foreach ([$processor, ...array_reverse($others)] as $next) {
            $monolog->pushProcessor($next);
        }
    }
}

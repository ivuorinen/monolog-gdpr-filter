<?php

declare(strict_types=1);

namespace Tests\Laravel;

use Monolog\Logger;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Tests\TestConstants;

/**
 * Behaves like Laravel's log manager and records what is written to the default channel.
 *
 * Asking Laravel for an undefined channel does not throw. It logs an emergency and answers with
 * a fallback logger, which is why a wrong channel name went unnoticed.
 *
 * @api
 */
final class SpyLogManager extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<mixed>}>
     */
    public array $records = [];

    /**
     * Thrown for every entry of the default channel, as Laravel does when its file is read-only.
     */
    public ?\Throwable $failure = null;

    /**
     * @param array<string, LoggerInterface|\Throwable> $channels A Throwable stands for a broken
     *                                                            driver
     */
    public function __construct(
        private readonly array $channels = []
    ) {}

    public function channel(string $name): LogChannelWrapper|LoggerInterface
    {
        $channel = $this->channels[$name] ?? null;
        if ($channel instanceof \Throwable) {
            throw $channel;
        }

        if ($channel === null) {
            $this->emergency('Unable to create configured logger. Using emergency logger.');
        }

        if ($channel instanceof LoggerInterface && !$channel instanceof Logger) {
            return $channel;
        }

        return new LogChannelWrapper($channel ?? new Logger('laravel'));
    }

    /**
     * @param array<mixed> $context
     */
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        $this->records[] = [
            'level' => $level,
            TestConstants::FIELD_MESSAGE => (string) $message,
            'context' => $context,
        ];
    }
}

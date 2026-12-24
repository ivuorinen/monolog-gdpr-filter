<?php

declare(strict_types=1);

namespace Tests\Laravel;

use Monolog\Logger;

/**
 * Behaves like Illuminate\Log\Logger, which forwards to Monolog without declaring its methods.
 *
 * @api
 * @mixin Logger
 */
final class LogChannelWrapper
{
    public function __construct(
        private readonly Logger $logger
    ) {}

    public function getLogger(): Logger
    {
        return $this->logger;
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->logger->{$method}(...$arguments);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Laravel;

use RuntimeException;

/**
 * Gives tests the configuration that applications receive, instead of a copy of it.
 */
trait ShippedConfig
{
    /**
     * Read config/gdpr.php in a separate process with its own env().
     *
     * Illuminate's env() needs packages that are not installed here, and a copy of the array in
     * this test would keep passing when the shipped file changes.
     *
     * @param array<string, string> $environment
     * @return array<string, mixed>
     */
    private function shippedConfig(array $environment = []): array
    {
        $code = 'function env(string $key, mixed $default = null): mixed {'
            . ' return json_decode($GLOBALS["argv"][2], true)[$key] ?? $default; }'
            . ' echo json_encode(require $argv[1], JSON_THROW_ON_ERROR);';
        $process = proc_open(
            [
                PHP_BINARY,
                '-n',
                '-r',
                $code,
                '--',
                dirname(__DIR__, 2) . '/config/gdpr.php',
                // Not as real variables, because proc_open() drops those with an empty value
                json_encode($environment, JSON_THROW_ON_ERROR),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start PHP to read the shipped config');
        }

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        $config = json_decode($output, true);
        if (!is_array($config)) {
            throw new RuntimeException('Shipped config is not readable: ' . $output . $errors);
        }

        return $config;
    }
}

#!/usr/bin/env php
<?php

/**
 * Report values of MaskConstants and TestConstants that are written out instead of referenced.
 *
 * TestConstants is only checked in tests/. Exits with 1 when something is found.
 *
 * Usage: php check_for_constants.php [--verbose]
 */

declare(strict_types=1);

use Ivuorinen\MonologGdprFilter\MaskConstants;
use Tests\TestConstants;

require_once __DIR__ . '/vendor/autoload.php';

// Too generic to report anywhere
const GENERIC_VALUES = [
    '', 'test', 'value', 'field', 'path', 'key', 'data', 'name', 'id', 'type', 'error',
];

// Array keys and other identifiers in src/, where they are not test data
const SRC_VALUES = [
    'masked', 'original', 'remove', 'message', 'password', 'email', 'user_id', 'sensitive_data',
    'audit', 'security', 'application', 'Cannot be null or empty for REPLACE type', 'Test message',
];

const SOURCES = [
    'src' => [MaskConstants::class],
    'tests' => [MaskConstants::class, TestConstants::class],
];

$verbose = array_intersect(['--verbose', '-v'], $argv) !== [];
$found = 0;

foreach (SOURCES as $dir => $classes) {
    $quoted = [];
    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        foreach ($reflection->getConstants() as $name => $value) {
            if (
                is_string($value)
                && !in_array(strtolower($value), GENERIC_VALUES, true)
                && ($dir !== 'src' || !in_array($value, SRC_VALUES, true))
            ) {
                $quoted[$reflection->getShortName() . '::' . $name] = [
                    "'" . str_replace("'", "\\'", $value) . "'",
                    '"' . str_replace('"', '\\"', $value) . '"',
                ];
            }
        }
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__ . '/' . $dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        if (
            $file->getExtension() !== 'php'
            || in_array($file->getFilename(), ['MaskConstants.php', 'TestConstants.php'], true)
        ) {
            continue;
        }

        foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) as $index => $line) {
            if (preg_match('~^\s*(//|/?\*)~', $line) === 1) {
                continue; // A comment
            }

            foreach ($quoted as $constant => [$single, $double]) {
                if (
                    !str_contains($line, $constant)
                    && (str_contains($line, $single) || str_contains($line, $double))
                ) {
                    $path = substr($file->getPathname(), strlen(__DIR__) + 1);
                    echo $path, ':', $index + 1, ': use ', $constant, ' instead of ', $single, "\n";
                    echo $verbose ? '    ' . trim($line) . "\n" : '';
                    $found++;
                }
            }
        }
    }
}

echo $found === 0 ? "No hardcoded constant values found.\n" : "Hardcoded constant values: $found\n";
exit($found === 0 ? 0 : 1);

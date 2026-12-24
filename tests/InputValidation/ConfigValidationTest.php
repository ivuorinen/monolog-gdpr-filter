<?php

declare(strict_types=1);

namespace Tests\InputValidation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Laravel\ShippedConfig;
use Tests\TestConstants;

/**
 * Tests for the values in config/gdpr.php and how they follow the environment.
 *
 * @api
 */
#[CoversNothing]
class ConfigValidationTest extends TestCase
{
    use ShippedConfig;

    #[Test]
    public function configFileExists(): void
    {
        $configPath = __DIR__ . '/../../config/gdpr.php';
        $this->assertFileExists($configPath, 'GDPR configuration file should exist');
    }

    #[Test]
    public function configReturnsValidArray(): void
    {
        $config = $this->shippedConfig();

        $this->assertIsArray($config, 'Configuration should return an array');
        $this->assertNotEmpty($config, 'Configuration should not be empty');
    }

    #[Test]
    public function configHasRequiredKeys(): void
    {
        $config = $this->shippedConfig();

        $requiredKeys = [
            'auto_register',
            'channels',
            'patterns',
            'field_paths',
            'custom_callbacks',
            'max_depth',
            'audit_logging',
            'performance',
            'validation'
        ];

        foreach ($requiredKeys as $key) {
            $this->assertArrayHasKey($key, $config, sprintf("Configuration should have '%s' key", $key));
        }
    }

    #[Test]
    public function autoRegisterDefaultsToFalseForSecurity(): void
    {
        $config = $this->shippedConfig();

        $this->assertFalse($config['auto_register'], 'auto_register should default to false for security');
    }

    #[Test]
    public function autoRegisterValidatesBooleanValues(): void
    {
        $testCases = [
            'true' => true,
            '1' => true,
            'yes' => true,
            'on' => true,
            'false' => false,
            '0' => false,
            'no' => false,
            'off' => false,
            '' => false,
            'invalid' => false
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_AUTO_REGISTER' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['auto_register'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT, $envValue) . ($expectedResult ? 'true' : 'false')
            );
        }
    }

    #[Test]
    public function maxDepthHasValidBounds(): void
    {
        $testCases = [
            '-10' => 1,    // Below minimum, should be clamped to 1
            '0' => 1,      // Below minimum, should be clamped to 1
            '1' => 1,      // Valid minimum
            '100' => 100,  // Valid default
            '1000' => 1000, // Valid maximum
            '1500' => 1000, // Above maximum, should be clamped to 1000
            'invalid' => 1, // Invalid value, should be clamped to 1 (via int cast)
            '' => 1        // Empty value, should be clamped to 1
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_MAX_DEPTH' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['max_depth'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT_FULL, $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function auditLoggingEnabledValidatesBooleanValues(): void
    {
        $testCases = [
            'true' => true,
            '1' => true,
            'false' => false,
            '0' => false,
            'invalid' => false
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_AUDIT_ENABLED' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['audit_logging']['enabled'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT, $envValue) . ($expectedResult ? 'true' : 'false')
            );
        }
    }

    #[Test]
    public function auditLoggingChannelHandlesEmptyValues(): void
    {
        $testCases = [
            'custom-channel' => 'custom-channel',
            '  spaced  ' => 'spaced', // Should be trimmed
            '' => 'gdpr-audit',      // Empty should use default
            '   ' => 'gdpr-audit'    // Whitespace only should use default
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_AUDIT_CHANNEL' => $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['audit_logging']['channel'],
                sprintf("Environment value '%s' should result in '%s'", $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function performanceChunkSizeHasValidBounds(): void
    {
        $testCases = [
            '50' => 100,   // Below minimum, should be clamped to 100
            '100' => 100,  // Valid minimum
            '1000' => 1000, // Valid default
            '10000' => 10000, // Valid maximum
            '15000' => 10000, // Above maximum, should be clamped to 10000
            'invalid' => 100  // Invalid value, should be clamped to minimum
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_CHUNK_SIZE' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['performance']['chunk_size'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT_FULL, $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function performanceGcThresholdHasValidBounds(): void
    {
        $testCases = [
            '500' => 1000,   // Below minimum, should be clamped to 1000
            '1000' => 1000,  // Valid minimum
            '10000' => 10000, // Valid default
            '100000' => 100000, // Valid maximum
            '150000' => 100000, // Above maximum, should be clamped to 100000
            'invalid' => 1000   // Invalid value, should be clamped to minimum
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_GC_THRESHOLD' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['performance']['garbage_collection_threshold'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT_FULL, $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function validationSectionExists(): void
    {
        $config = $this->shippedConfig();

        $this->assertArrayHasKey('validation', $config, 'Configuration should have validation section');
        $this->assertIsArray($config['validation'], 'Validation section should be an array');
    }

    #[Test]
    public function validationSectionHasRequiredKeys(): void
    {
        $config = $this->shippedConfig();

        $validationKeys = [
            'max_pattern_length',
            'max_field_path_length',
            'allow_empty_patterns',
            'strict_regex_validation'
        ];

        foreach ($validationKeys as $key) {
            $this->assertArrayHasKey(
                $key,
                $config['validation'],
                sprintf("Validation section should have '%s' key", $key)
            );
        }
    }

    #[Test]
    public function validationMaxPatternLengthHasValidBounds(): void
    {
        $testCases = [
            '5' => 10,     // Below minimum, should be clamped to 10
            '10' => 10,    // Valid minimum
            '500' => 500,  // Valid default
            '1000' => 1000, // Valid maximum
            '1500' => 1000, // Above maximum, should be clamped to 1000
            'invalid' => 10 // Invalid value, should be clamped to minimum
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_MAX_PATTERN_LENGTH' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['validation']['max_pattern_length'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT_FULL, $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function validationMaxFieldPathLengthHasValidBounds(): void
    {
        $testCases = [
            '3' => 5,      // Below minimum, should be clamped to 5
            '5' => 5,      // Valid minimum
            '100' => 100,  // Valid default
            '500' => 500,  // Valid maximum
            '600' => 500,  // Above maximum, should be clamped to 500
            'invalid' => 5 // Invalid value, should be clamped to minimum
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_MAX_FIELD_PATH_LENGTH' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['validation']['max_field_path_length'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT_FULL, $envValue, $expectedResult)
            );
        }
    }

    #[Test]
    public function validationAllowEmptyPatternsValidatesBooleanValues(): void
    {
        $testCases = [
            'true' => true,
            '1' => true,
            'false' => false,
            '0' => false,
            'invalid' => false
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_ALLOW_EMPTY_PATTERNS' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['validation']['allow_empty_patterns'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT, $envValue) . ($expectedResult ? 'true' : 'false')
            );
        }
    }

    #[Test]
    public function validationStrictRegexValidationValidatesBooleanValues(): void
    {
        $testCases = [
            'true' => true,
            '1' => true,
            'false' => false,
            '0' => false,
            'invalid' => false
        ];

        foreach ($testCases as $envValue => $expectedResult) {
            $config = $this->shippedConfig(['GDPR_STRICT_REGEX_VALIDATION' => (string) $envValue]);

            $this->assertSame(
                $expectedResult,
                $config['validation']['strict_regex_validation'],
                sprintf(TestConstants::TEMPLATE_ENV_VALUE_RESULT, $envValue) . ($expectedResult ? 'true' : 'false')
            );
        }
    }

    #[Test]
    public function configDefaultsAreSecure(): void
    {
        $config = $this->shippedConfig();

        // Security-focused defaults
        $this->assertFalse($config['auto_register'], 'auto_register should default to false');
        $this->assertFalse(
            $config['audit_logging']['enabled'],
            'audit logging should default to false'
        );
        $this->assertFalse(
            $config['validation']['allow_empty_patterns'],
            'empty patterns should not be allowed by default'
        );
        $this->assertTrue(
            $config['validation']['strict_regex_validation'],
            'strict regex validation should be enabled by default'
        );
    }

    #[Test]
    public function configHandlesAllDataTypes(): void
    {
        $config = $this->shippedConfig();

        // Test data types
        $this->assertIsBool($config['auto_register']);
        $this->assertIsArray($config['channels']);
        $this->assertIsArray($config['patterns']);
        $this->assertIsArray($config['field_paths']);
        $this->assertIsArray($config['custom_callbacks']);
        $this->assertIsInt($config['max_depth']);
        $this->assertIsArray($config['audit_logging']);
        $this->assertIsBool($config['audit_logging']['enabled']);
        $this->assertIsString($config['audit_logging']['channel']);
        $this->assertIsArray($config['performance']);
        $this->assertIsInt($config['performance']['chunk_size']);
        $this->assertIsInt($config['performance']['garbage_collection_threshold']);
        $this->assertIsArray($config['validation']);
        $this->assertIsInt($config['validation']['max_pattern_length']);
        $this->assertIsInt($config['validation']['max_field_path_length']);
        $this->assertIsBool($config['validation']['allow_empty_patterns']);
        $this->assertIsBool($config['validation']['strict_regex_validation']);
    }

    #[Test]
    public function configBoundsAreReasonable(): void
    {
        $config = $this->shippedConfig();

        // Test reasonable bounds
        $this->assertGreaterThanOrEqual(1, $config['max_depth']);
        $this->assertLessThanOrEqual(1000, $config['max_depth']);

        $this->assertGreaterThanOrEqual(100, $config['performance']['chunk_size']);
        $this->assertLessThanOrEqual(10000, $config['performance']['chunk_size']);

        $this->assertGreaterThanOrEqual(1000, $config['performance']['garbage_collection_threshold']);
        $this->assertLessThanOrEqual(100000, $config['performance']['garbage_collection_threshold']);

        $this->assertGreaterThanOrEqual(10, $config['validation']['max_pattern_length']);
        $this->assertLessThanOrEqual(1000, $config['validation']['max_pattern_length']);

        $this->assertGreaterThanOrEqual(5, $config['validation']['max_field_path_length']);
        $this->assertLessThanOrEqual(500, $config['validation']['max_field_path_length']);
    }

    #[Test]
    public function configChannelsArrayIsValid(): void
    {
        $config = $this->shippedConfig();

        $this->assertIsArray($config['channels']);
        $this->assertNotEmpty($config['channels']);

        foreach ($config['channels'] as $channel) {
            $this->assertIsString($channel, 'Each channel should be a string');
            $this->assertNotEmpty($channel, 'Channel names should not be empty');
        }
    }

    #[Test]
    public function configEmptyArraysAreProperlyInitialized(): void
    {
        $config = $this->shippedConfig();

        // These should be empty arrays by default but properly initialized
        $this->assertIsArray($config['patterns']);
        $this->assertIsArray($config['field_paths']);
        $this->assertIsArray($config['custom_callbacks']);

        // They can be empty, that's fine
        $this->assertCount(0, $config['patterns']);
        $this->assertCount(0, $config['field_paths']);
        $this->assertCount(0, $config['custom_callbacks']);
    }
}

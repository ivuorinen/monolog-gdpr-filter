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
            'audit_logging'
        ];

        foreach ($requiredKeys as $key) {
            $this->assertArrayHasKey(
                $key,
                $config,
                sprintf("Configuration should have '%s' key", $key)
            );
        }
    }

    #[Test]
    public function autoRegisterDefaultsToFalseForSecurity(): void
    {
        $config = $this->shippedConfig();

        $this->assertFalse(
            $config['auto_register'],
            'auto_register should default to false for security'
        );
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
                sprintf(
                    TestConstants::TEMPLATE_ENV_VALUE_RESULT,
                    $envValue
                ) . ($expectedResult ? 'true' : 'false')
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
                sprintf(
                    TestConstants::TEMPLATE_ENV_VALUE_RESULT,
                    $envValue
                ) . ($expectedResult ? 'true' : 'false')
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
    public function configDefaultsAreSecure(): void
    {
        $config = $this->shippedConfig();

        // Security-focused defaults
        $this->assertFalse($config['auto_register'], 'auto_register should default to false');
        $this->assertFalse(
            $config['audit_logging']['enabled'],
            'audit logging should default to false'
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
    }

    #[Test]
    public function configBoundsAreReasonable(): void
    {
        $config = $this->shippedConfig();

        // Test reasonable bounds
        $this->assertGreaterThanOrEqual(1, $config['max_depth']);
        $this->assertLessThanOrEqual(1000, $config['max_depth']);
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

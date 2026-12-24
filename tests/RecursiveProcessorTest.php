<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\DataTypeMasker;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\RecursiveProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * @psalm-suppress InternalClass - Testing internal RecursiveProcessor class
 * @psalm-suppress InternalMethod - Testing internal methods
 */
#[CoversClass(RecursiveProcessor::class)]
final class RecursiveProcessorTest extends TestCase
{
    public function testRecursiveMaskWithString(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('secret', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->recursiveMask('This is secret data');

        $this->assertSame('This is *** data', $result);
    }

    public function testRecursiveMaskWithArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('secret', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->recursiveMask(['key' => 'secret value']);

        $this->assertSame(['key' => '*** value'], $result);
    }

    public function testProcessArrayDataWithMaxDepthReached(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);

        $auditLog = [];
        $auditLogger = function (string $path, mixed $original, mixed $masked) use (&$auditLog): void {
            $auditLog[] = ['path' => $path, 'original' => $original, TestConstants::DATA_MASKED => $masked];
        };

        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, $auditLogger, 2);

        $data = ['level1' => ['level2' => ['level3' => 'value']]];
        $result = $processor->processArrayData($data, 2);

        // Data nobody has checked must not be returned
        $this->assertSame([MaskConstants::MASK_REDACTED], $result);
        // Should log the depth limit
        $this->assertCount(1, $auditLog);
        $this->assertSame('max_depth_reached', $auditLog[0]['path']);
    }

    public function testProcessArrayDataWithEmptyArray(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processArrayData([], 0);

        $this->assertSame([], $result);
    }

    public function testProcessLargeArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('test', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        // Create an array with more than 1000 items
        $data = [];
        for ($i = 0; $i < 1500; $i++) {
            $data['key' . $i] = 'test value ' . $i;
        }

        $result = $processor->processLargeArray($data, 0, 1000);

        $this->assertCount(1500, $result);
        $this->assertSame('*** value 0', $result['key0']);
        $this->assertSame('*** value 1499', $result['key1499']);
    }

    public function testProcessLargeArrayKeepsEveryItem(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $data = [];
        for ($i = 0; $i < 11000; $i++) {
            $data['key' . $i] = 'value' . $i;
        }

        $result = $processor->processLargeArray($data, 0, 1000);

        $this->assertCount(11000, $result);
    }

    public function testProcessStandardArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('secret', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $data = ['field1' => TestConstants::MESSAGE_SECRET_DATA, 'field2' => TestConstants::DATA_PUBLIC];
        $result = $processor->processStandardArray($data, 0);

        $this->assertSame('*** data', $result['field1']);
        $this->assertSame(TestConstants::DATA_PUBLIC, $result['field2']);
    }

    public function testProcessValueWithString(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('test', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processValue(TestConstants::MESSAGE_TEST_STRING, 0);

        $this->assertSame('*** string', $result);
    }

    public function testProcessValueWithArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('secret', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processValue(['nested' => 'secret value'], 0);

        $this->assertIsArray($result);
        $this->assertSame('*** value', $result['nested']);
    }

    public function testProcessValueWithOtherType(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker(['integer' => MaskConstants::MASK_INT]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processValue(42, 0);

        $this->assertSame(MaskConstants::MASK_INT, $result);
    }

    public function testProcessStringValueWithRegexMatch(): void
    {
        $regexProcessor = fn(string $val): string => str_replace(
            TestConstants::CONTEXT_PASSWORD,
            TestConstants::MASK_REDACTED_BRACKETS,
            $val
        );
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processStringValue('password: secret');

        $this->assertSame('[REDACTED]: secret', $result);
    }

    public function testProcessStringValueWithoutRegexMatch(): void
    {
        $regexProcessor = fn(string $val): string => $val; // No change
        $dataTypeMasker = new DataTypeMasker(['string' => MaskConstants::MASK_STRING]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processStringValue('normal text');

        // Should apply data type masking when regex doesn't match
        $this->assertSame(MaskConstants::MASK_STRING, $result);
    }

    public function testProcessArrayValueWithDataTypeMasking(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker(['array' => MaskConstants::MASK_ARRAY]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processArrayValue(['key' => 'value'], 0);

        // When data type masking is applied, it returns an array with the masked value
        $this->assertIsArray($result);
        $this->assertSame(MaskConstants::MASK_ARRAY, $result[0]);
    }

    public function testProcessArrayValueWithoutDataTypeMasking(): void
    {
        $regexProcessor = fn(string $val): string => str_replace('secret', MaskConstants::MASK_GENERIC, $val);
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->processArrayValue(['key' => TestConstants::MESSAGE_SECRET_DATA], 0);

        $this->assertIsArray($result);
        $this->assertSame('*** data', $result['key']);
    }

    public function testSetAuditLogger(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $auditLog = [];
        $auditLogger = function (string $path, mixed $original, mixed $masked) use (&$auditLog): void {
            $auditLog[] = ['path' => $path, 'original' => $original, TestConstants::DATA_MASKED => $masked];
        };

        $processor->setAuditLogger($auditLogger);

        // Trigger max depth to use audit logger
        $processor->processArrayData(['data'], 10);

        $this->assertCount(1, $auditLog);
    }

    public function testProcessArrayDataWithMaxDepthWithoutAuditLogger(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 2);

        $data = ['test'];
        $result = $processor->processArrayData($data, 2);

        $this->assertSame([MaskConstants::MASK_REDACTED], $result);
    }

    public function testProcessArrayDataChoosesLargeArrayPath(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        // Create array with more than 1000 items
        $data = array_fill(0, 1001, 'value');

        $result = $processor->processArrayData($data, 0);

        $this->assertCount(1001, $result);
    }

    public function testProcessArrayDataChoosesStandardArrayPath(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        // Create array with exactly 1000 items (not > 1000)
        $data = array_fill(0, 1000, 'value');

        $result = $processor->processArrayData($data, 0);

        $this->assertCount(1000, $result);
    }

    /**
     * Each level used to be visited twice when nothing changed, so 60 levels never finished.
     */
    public function testRecursiveArrayMaskVisitsEachLevelOnce(): void
    {
        $calls = 0;
        $data = ['text' => 'plain'];
        for ($level = 0; $level < 60; $level++) {
            $data = ['child' => $data];
        }

        $processor = new RecursiveProcessor(
            static function (string $value) use (&$calls): string {
                $calls++;

                return $value;
            },
            new DataTypeMasker(['array' => 'recursive']),
            null,
            100
        );

        $this->assertSame($data, $processor->processContext($data));
        $this->assertSame(1, $calls);
    }
}

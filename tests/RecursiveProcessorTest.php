<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\ArrayAccessor\DotArrayAccessor;
use Ivuorinen\MonologGdprFilter\DataTypeMasker;
use Ivuorinen\MonologGdprFilter\HandledFields;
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
        $regexProcessor = fn(string $val): string => str_replace(
            'secret',
            MaskConstants::MASK_GENERIC,
            $val
        );
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->recursiveMask('This is secret data');

        $this->assertSame('This is *** data', $result);
    }

    public function testRecursiveMaskWithArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace(
            'secret',
            MaskConstants::MASK_GENERIC,
            $val
        );
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->recursiveMask(['key' => 'secret value']);

        $this->assertSame(['key' => '*** value'], $result);
    }

    public function testMaxDepthReached(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);

        $auditLog = [];
        $auditLogger = function (
            string $path,
            mixed $original,
            mixed $masked
        ) use (&$auditLog): void {
            $auditLog[] = [
                'path' => $path,
                'original' => $original,
                TestConstants::DATA_MASKED => $masked,
            ];
        };

        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, $auditLogger, 2);

        $data = ['level1' => ['level2' => ['level3' => 'value']]];
        $result = $processor->recursiveMask($data, 2);

        // Data nobody has checked must not be returned
        $this->assertSame([MaskConstants::MASK_REDACTED], $result);
        // Should log the depth limit
        $this->assertCount(1, $auditLog);
        $this->assertSame('max_depth_reached', $auditLog[0]['path']);
    }

    public function testEmptyArray(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $result = $processor->recursiveMask([]);

        $this->assertSame([], $result);
    }

    public function testLargeArrayKeepsEveryItem(): void
    {
        $regexProcessor = fn(string $val): string => str_replace(
            'test',
            MaskConstants::MASK_GENERIC,
            $val
        );
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        // Create an array with more than 1000 items
        $data = [];
        for ($i = 0; $i < 1500; $i++) {
            $data['key' . $i] = 'test value ' . $i;
        }

        $result = $processor->recursiveMask($data);

        $this->assertIsArray($result);
        $this->assertCount(1500, $result);
        $this->assertSame('*** value 0', $result['key0']);
        $this->assertSame('*** value 1499', $result['key1499']);
    }

    public function testTypeMaskForAnItem(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker(['integer' => MaskConstants::MASK_INT]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $this->assertSame([MaskConstants::MASK_INT], $processor->recursiveMask([42]));
    }

    /**
     * An object would reach the formatter with its original values otherwise.
     */
    public function testAnObjectIsMaskedLikeAnArray(): void
    {
        $regexProcessor = fn(string $val): string => str_replace(
            'test',
            MaskConstants::MASK_GENERIC,
            $val
        );
        $processor = new RecursiveProcessor($regexProcessor, new DataTypeMasker([]), null, 10);

        $result = $processor->recursiveMask(['user' => (object) ['name' => 'a test']]);

        $this->assertStringContainsString('a ' . MaskConstants::MASK_GENERIC, serialize($result));
        $this->assertStringNotContainsString('a test', serialize($result));
    }

    public function testStringMaskAppliesWhenNoPatternMatches(): void
    {
        $regexProcessor = fn(string $val): string => $val; // No change
        $dataTypeMasker = new DataTypeMasker(['string' => MaskConstants::MASK_STRING]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $this->assertSame([MaskConstants::MASK_STRING], $processor->recursiveMask(['normal text']));
    }

    public function testArrayMaskReplacesANestedArray(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker(['array' => MaskConstants::MASK_ARRAY]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 10);

        $this->assertSame(
            ['list' => [MaskConstants::MASK_ARRAY]],
            $processor->recursiveMask(['list' => ['key' => 'value']])
        );
    }

    public function testMaxDepthWithoutAuditLogger(): void
    {
        $regexProcessor = fn(string $val): string => $val;
        $dataTypeMasker = new DataTypeMasker([]);
        $processor = new RecursiveProcessor($regexProcessor, $dataTypeMasker, null, 2);

        $data = ['test'];
        $result = $processor->recursiveMask($data, 2);

        $this->assertSame([MaskConstants::MASK_REDACTED], $result);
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

    /**
     * Each handled field copied the list of all others: 20,000 fields took 1.5 seconds.
     */
    public function testTheCostOfAHandledFieldDoesNotDependOnTheNumberOfOthers(): void
    {
        $fields = array_fill(0, 20000, 7);
        $places = [];
        foreach (array_keys($fields) as $key) {
            $places[] = [(string) $key];
            $places[] = ['user', (string) $key];
        }

        $processor = new RecursiveProcessor(
            strval(...),
            new DataTypeMasker(['integer' => '0']),
            null,
            100
        );
        $context = $fields + ['user' => $fields];
        $accessor = new DotArrayAccessor($context);

        // The time of this process only, because other programs can slow down the test
        $cpuTime = static function (): float {
            $usage = (array) getrusage();

            return (float) $usage['ru_utime.tv_sec'] + (float) $usage['ru_utime.tv_usec'] / 1e6;
        };

        $start = $cpuTime();
        $handled = HandledFields::from($context, $accessor, $places);
        $this->assertLessThan(0.75, $cpuTime() - $start);

        $this->assertSame(
            $context + ['other' => 0],
            $processor->processContext($context + ['other' => 7], $handled)
        );
    }
}

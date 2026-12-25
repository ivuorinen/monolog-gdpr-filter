<?php

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use Ivuorinen\MonologGdprFilter\DataTypeMasker;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DataTypeMasker::class)]
final class DataTypeMaskerEnhancedTest extends TestCase
{
    public function testApplyMaskingWithEmptyMasks(): void
    {
        $masker = new DataTypeMasker([]);

        $result = $masker->applyMasking(42);

        // Should return unchanged
        $this->assertSame(42, $result);
    }

    public function testApplyMaskingWithUnmappedType(): void
    {
        $masker = new DataTypeMasker(['integer' => MaskConstants::MASK_INT]);

        $result = $masker->applyMasking('string value');

        // Type not in masks, should return unchanged
        $this->assertSame('string value', $result);
    }

    public function testApplyMaskingNullWithPreserve(): void
    {
        $masker = new DataTypeMasker(['NULL' => 'preserve']);

        $result = $masker->applyMasking(null);

        $this->assertNull($result);
    }

    public function testApplyMaskingBooleanWithTrueMask(): void
    {
        $masker = new DataTypeMasker(['boolean' => 'true']);

        $result = $masker->applyMasking(false);

        $this->assertTrue($result);
    }

    public function testApplyMaskingBooleanWithFalseMask(): void
    {
        $masker = new DataTypeMasker(['boolean' => 'false']);

        $result = $masker->applyMasking(true);

        $this->assertFalse($result);
    }

    public function testApplyMaskingArrayWithRecursiveMask(): void
    {
        $recursiveCallback = (/**
         * @return string[]
         *
         * @psalm-return array<string>
         */
        fn(array $value): array => array_map(fn($v) => strtoupper((string) $v), $value));

        $masker = new DataTypeMasker(['array' => 'recursive']);

        $result = $masker->applyMasking(['test', 'data'], $recursiveCallback);

        $this->assertSame(['TEST', 'DATA'], $result);
    }

    public function testApplyMaskingIntegerWithNumericMask(): void
    {
        $masker = new DataTypeMasker(['integer' => '999']);

        $result = $masker->applyMasking(42);

        $this->assertSame(999, $result);
    }

    public function testApplyMaskingFloatWithNumericMask(): void
    {
        $masker = new DataTypeMasker(['double' => '3.14']);

        $result = $masker->applyMasking(1.5);

        $this->assertSame(3.14, $result);
    }

    public function testApplyMaskingObjectCreatesStandardObject(): void
    {
        $masker = new DataTypeMasker(['object' => MaskConstants::MASK_OBJECT]);

        $input = new \stdClass();
        $input->property = 'value';

        $result = $masker->applyMasking($input);

        $this->assertIsObject($result);
        $this->assertObjectHasProperty(TestConstants::DATA_MASKED, $result);
        $this->assertObjectHasProperty('original_class', $result);
        $this->assertSame(MaskConstants::MASK_OBJECT, $result->masked);
        $this->assertSame('stdClass', $result->original_class);
    }

    public function testGetDefaultMasksReturnsCorrectStructure(): void
    {
        $masks = DataTypeMasker::getDefaultMasks();

        $this->assertArrayHasKey('integer', $masks);
        $this->assertArrayHasKey('double', $masks);
        $this->assertArrayHasKey('string', $masks);
        $this->assertArrayHasKey('boolean', $masks);
        $this->assertArrayHasKey('NULL', $masks);
        $this->assertArrayHasKey('array', $masks);
        $this->assertArrayHasKey('object', $masks);
        $this->assertArrayHasKey('resource', $masks);
        $this->assertSame(MaskConstants::MASK_INT, $masks['integer']);
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;

/**
 * Handles data type-based masking of values.
 *
 * This class applies masking based on PHP data types
 * according to configured masking rules.
 */
final class DataTypeMasker
{
    /**
     * @param array<string,string> $dataTypeMasks Type-based masking: type => mask pattern
     */
    public function __construct(
        private readonly array $dataTypeMasks
    ) {}

    /**
     * Get default data type masking configuration.
     *
     * @return string[]
     *
     * @psalm-return array{
     *     integer: '***INT***',
     *     double: '***FLOAT***',
     *     string: '***STRING***',
     *     boolean: '***BOOL***',
     *     NULL: '***NULL***',
     *     array: '***ARRAY***',
     *     object: '***OBJECT***',
     *     resource: '***RESOURCE***'
     * }
     */
    public static function getDefaultMasks(): array
    {
        return [
            'integer' => Mask::MASK_INT,
            'double' => Mask::MASK_FLOAT,
            'string' => Mask::MASK_STRING,
            'boolean' => Mask::MASK_BOOL,
            'NULL' => Mask::MASK_NULL,
            'array' => Mask::MASK_ARRAY,
            'object' => Mask::MASK_OBJECT,
            'resource' => Mask::MASK_RESOURCE,
        ];
    }

    /**
     * Tell whether a mask is configured for the type of a value.
     */
    public function hasMaskFor(mixed $value): bool
    {
        return isset($this->dataTypeMasks[gettype($value)]);
    }

    /**
     * Apply data type-based masking to a value.
     *
     * @param mixed $value The value to mask.
     * @param (callable(array<mixed>|string, int=):(array<mixed>|string))|null $recursiveMaskCallback
     * @param int $currentDepth Depth of $value in the record, so the recursive array mask
     *                          cannot reset the caller's depth guard.
     * @return mixed The masked value.
     *
     * @psalm-param mixed $value The value to mask.
     */
    public function applyMasking(
        mixed $value,
        ?callable $recursiveMaskCallback = null,
        int $currentDepth = 0
    ): mixed {
        if ($this->dataTypeMasks === []) {
            return $value;
        }

        $type = gettype($value);

        if (!isset($this->dataTypeMasks[$type])) {
            return $value;
        }

        $mask = $this->dataTypeMasks[$type];

        // Special handling for different types
        return match ($type) {
            'integer' => is_numeric($mask) ? (int)$mask : $mask,
            'double' => is_numeric($mask) ? (float)$mask : $mask,
            'boolean' => $this->maskBoolean($mask, $value),
            'NULL' => $mask === 'preserve' ? null : $mask,
            'array' => $this->maskArray($mask, $value, $recursiveMaskCallback, $currentDepth),
            'object' => (object) ['masked' => $mask, 'original_class' => $value::class],
            default => $mask,
        };
    }

    /**
     * Mask a boolean value.
     */
    private function maskBoolean(string $mask, bool $value): bool|string
    {
        if ($mask === 'preserve') {
            return $value;
        }

        if ($mask === 'true') {
            return true;
        }

        if ($mask === 'false') {
            return false;
        }

        return $mask;
    }

    /**
     * Mask an array value.
     *
     * @param array<mixed> $value
     * @param (callable(array<mixed>|string, int=):(array<mixed>|string))|null $recursiveMaskCallback
     * @param int $currentDepth Depth of $value, so recursion continues from here rather
     *                          than restarting at 0 and bypassing the depth guard.
     * @return array<mixed>|string
     */
    private function maskArray(
        string $mask,
        array $value,
        ?callable $recursiveMaskCallback,
        int $currentDepth = 0
    ): array|string {
        // For arrays, we can return a masked indicator or process recursively
        if ($mask === 'recursive' && $recursiveMaskCallback !== null) {
            return $recursiveMaskCallback($value, $currentDepth + 1);
        }

        return [$mask];
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;

/**
 * Handles recursive processing operations for GDPR masking.
 *
 * This class extracts recursive data processing logic from GdprProcessor
 * to reduce the main class's method count and improve separation of concerns.
 *
 * It is the only traversal of log data. Field rules used to switch to a second one, which had no
 * depth limit and ignored the array mask.
 *
 * @internal This class is for internal use within the GDPR processor
 */
class RecursiveProcessor
{
    private readonly ObjectMasker $objectMasker;

    /**
     * @param \Closure(string):string $regexProcessor Function to process strings with regex
     * @param DataTypeMasker $dataTypeMasker Data type masker instance
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger callback
     * @param int $maxDepth Maximum recursion depth for nested structures
     * @param bool $typeMaskFirst Apply a string mask before the patterns in a context. This is
     *                            the order when field rules exist; see maskString()
     */
    public function __construct(
        private readonly \Closure $regexProcessor,
        private readonly DataTypeMasker $dataTypeMasker,
        private $auditLogger,
        private readonly int $maxDepth,
        private readonly bool $typeMaskFirst = false
    ) {
        $this->objectMasker = new ObjectMasker();
    }

    /**
     * Mask a whole context, leaving out the fields that a rule or callback already handled.
     *
     * @param array<mixed> $context
     * @param list<non-empty-list<string>> $handledPlaces The keys from the top level to each field
     *                                                    that must keep its current value
     * @param string $root Prefix for the paths in audit entries
     * @return array<mixed>
     */
    public function processContext(
        array $context,
        array $handledPlaces = [],
        string $root = ''
    ): array {
        $handled = [];
        foreach ($handledPlaces as $keys) {
            self::addPlace($handled, $keys);
        }

        return $this->maskItems($context, 0, $root, $handled);
    }

    /**
     * Add a handled field to the tree. When a parent is handled as a whole, it is included already.
     *
     * The tree is changed in place. A copy per field would take quadratic time.
     *
     * @param array<array-key, mixed> $handled
     * @param non-empty-list<string> $keys
     */
    private static function addPlace(array &$handled, array $keys): void
    {
        $key = array_shift($keys);

        if ($keys === []) {
            $handled[$key] = true;

            return;
        }

        $handled[$key] ??= [];

        if (is_array($handled[$key])) {
            self::addPlace($handled[$key], $keys);
        }
    }

    /**
     * Recursively mask all string values in an array using regex patterns with depth limiting.
     *
     * @param array<mixed>|string $data
     * @param int $currentDepth Current recursion depth
     * @return array<mixed>|string
     */
    public function recursiveMask(array|string $data, int $currentDepth = 0): array|string
    {
        if (is_string($data)) {
            return ($this->regexProcessor)($data);
        }

        return $this->maskItems($data, $currentDepth, null, []);
    }

    /**
     * Mask every item of an array.
     *
     * Data below the depth limit is replaced, not returned: nobody has looked at it, and Monolog
     * writes nine levels by default, so a low limit would print it in clear text.
     *
     * The result is a new array. An item of $data can be a reference, for example after a loop
     * with "foreach ($rows as &$row)", and writing to it would change the data of the caller.
     *
     * @param array<mixed> $data
     * @param string|null $path Null when the position in the record is unknown, as in JSON text
     * @param array<array-key, mixed> $handled Key => true for a handled field, or an array like
     *                                         this one for a parent of handled fields
     * @return array<mixed>
     */
    private function maskItems(array $data, int $depth, ?string $path, array $handled): array
    {
        if ($data === []) {
            return $data;
        }

        if ($depth >= $this->maxDepth) {
            $this->audit(
                'max_depth_reached',
                $depth,
                sprintf('Recursion depth limit (%d) reached', $this->maxDepth)
            );

            return [Mask::MASK_REDACTED];
        }

        $masked = [];
        foreach ($data as $key => $value) {
            $itemPath = match ($path) {
                null => null,
                '' => (string) $key,
                default => $path . '.' . $key,
            };

            $inner = $handled[$key] ?? [];
            $masked[$key] = is_array($inner)
                ? $this->maskValue($value, $depth, $itemPath, $inner)
                : $value;
        }

        return $masked;
    }

    /**
     * Mask one value according to its type.
     *
     * @param array<array-key, mixed> $handled The handled fields inside the value
     */
    private function maskValue(mixed $value, int $depth, ?string $path, array $handled): mixed
    {
        return match (true) {
            is_string($value) => $this->maskString($value, $path),
            is_array($value) => $this->maskArray($value, $depth, $path, $handled),
            is_object($value) && !$this->dataTypeMasker->hasMaskFor($value) =>
                $this->objectMasker->mask(
                    $value,
                    fn(string $text): string => $this->maskString($text, $path),
                    fn(array $items): array => $this->maskItems($items, $depth + 1, $path, $handled)
                ),
            default => $this->maskByType($value, $path),
        };
    }

    /**
     * Apply the patterns to a string, or the string mask when no pattern changed it.
     *
     * A pattern can hide a part of the text and leave the rest. When field rules exist, the string
     * mask has always replaced the whole text instead, so it goes first in that case.
     */
    private function maskString(string $value, ?string $path): string
    {
        if ($this->typeMaskFirst && $path !== null && $this->dataTypeMasker->hasMaskFor($value)) {
            return (string) $this->maskByType($value, $path);
        }

        $masked = ($this->regexProcessor)($value);

        return $masked === $value ? (string) $this->maskByType($value, $path) : $masked;
    }

    /**
     * Mask an array as a whole when an array mask is configured, and item by item otherwise.
     *
     * The configuration decides which one applies. Comparing the result with the input instead
     * made the "recursive" mask visit every unchanged level twice, doubling the work per level.
     *
     * An array with a handled field is never replaced as a whole.
     *
     * @param array<mixed> $value
     * @param array<array-key, mixed> $handled The handled fields inside the array
     * @return array<mixed>
     */
    private function maskArray(array $value, int $depth, ?string $path, array $handled): array
    {
        if ($handled !== [] || !$this->dataTypeMasker->hasMaskFor($value)) {
            return $this->maskItems($value, $depth + 1, $path, $handled);
        }

        $masked = $this->dataTypeMasker->applyMasking(
            $value,
            fn(array $items, int $nextDepth = 0): array =>
                $this->maskItems($items, $nextDepth, $path, []),
            $depth
        );

        return (array) $masked;
    }

    /**
     * Apply the mask for the type of a value and record the change if its position is known.
     */
    private function maskByType(mixed $value, ?string $path): mixed
    {
        $masked = $this->dataTypeMasker->applyMasking($value);

        if ($masked !== $value && $path !== null) {
            $this->audit($path, $value, $masked);
        }

        return $masked;
    }

    private function audit(string $path, mixed $original, mixed $masked): void
    {
        if ($this->auditLogger !== null) {
            ($this->auditLogger)($path, $original, $masked);
        }
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\ArrayAccessor\DotArrayAccessor;

/**
 * Tree of the fields that a field rule or a callback has handled, by their real keys.
 *
 * Each node stands for one field or for one of its parents.
 *
 * @internal This class is for internal use within the GDPR processor
 */
final class HandledFields
{
    /** @var array<array-key, self> */
    private array $inner = [];

    private bool $isFinal = false;

    private mixed $value = null;

    private bool $isKept = false;

    /**
     * @param array<array-key, mixed> $context The context before the rules changed it
     * @param DotArrayAccessor $result The context after that
     * @param list<non-empty-list<string>> $places The keys from the top level to each field
     */
    public static function from(array $context, DotArrayAccessor $result, array $places): self
    {
        $fields = new self();

        foreach ($places as $keys) {
            $fields->add($keys, self::levelOfObject($context, $keys), $result->read($keys));
        }

        return $fields;
    }

    /**
     * Get the node for a key, or null when no rule applies to that field or to a part of it.
     */
    public function at(int|string $key): ?self
    {
        return $this->inner[$key] ?? null;
    }

    /**
     * Tell whether the field has its final value.
     */
    public function isFinal(): bool
    {
        return $this->isFinal;
    }

    /**
     * Get the final value.
     *
     * An object can return another value each time it is read. That value was not checked.
     */
    public function value(): mixed
    {
        return $this->value;
    }

    /**
     * Tell whether the mask for arrays must not replace this parent.
     */
    public function isKept(): bool
    {
        return $this->isKept;
    }

    /**
     * A rule keeps the arrays around its field, so that the result is visible.
     *
     * This does not apply when the way leads through an object or a key with a dot. Rules did not
     * find such fields in earlier versions, so the arrays can hold values that only the mask for
     * arrays hides. Only the object itself is kept: it is an array by now, but the mask for arrays
     * never applied to it.
     *
     * @param non-empty-list<string> $keys
     */
    private function add(array $keys, ?int $levelOfObject, mixed $value): void
    {
        $node = $this;
        $isPlain = $levelOfObject === null && !str_contains(implode('', $keys), '.');

        foreach ($keys as $level => $key) {
            $node = $node->inner[$key] ??= new self();
            $node->isKept = $node->isKept || $isPlain || $level === $levelOfObject;
        }

        $node->isFinal = true;
        $node->value = $value;
    }

    /**
     * Find the first object on the way to a field. The field itself does not count.
     *
     * @param non-empty-list<string> $keys
     */
    private static function levelOfObject(mixed $data, array $keys): ?int
    {
        foreach (array_slice($keys, 0, -1) as $level => $key) {
            $data = is_array($data) ? $data[$key] ?? null : null;

            if (is_object($data)) {
                return $level;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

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

    private bool $isKept = false;

    /**
     * @param array<array-key, mixed> $context The context before the rules changed it
     * @param list<non-empty-list<string>> $places The keys from the top level to each field
     */
    public function __construct(array $context = [], array $places = [])
    {
        foreach ($places as $keys) {
            $this->add($keys, self::levelOfObject($context, $keys));
        }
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
    private function add(array $keys, ?int $levelOfObject): void
    {
        $node = $this;
        $isPlain = $levelOfObject === null && !str_contains(implode('', $keys), '.');

        foreach ($keys as $level => $key) {
            $node = $node->inner[$key] ??= new self();
            $node->isKept = $node->isKept || $isPlain || $level === $levelOfObject;
        }

        $node->isFinal = true;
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

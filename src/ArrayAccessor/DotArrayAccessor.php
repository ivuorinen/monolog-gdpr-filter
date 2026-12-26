<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\ArrayAccessor;

use Adbar\Dot;
use Closure;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use ReflectionReference;
use stdClass;
use Throwable;
use WeakMap;

/**
 * Dot-notation access to an array.
 *
 * A path can lead to several places, because keys can contain dots themselves: "a.b.c" is the
 * key "b.c" inside "a" as well as "c" inside "b" inside "a". Keys like these are usual in ECS and
 * OpenTelemetry data. Adbar\Dot knows them at the top level only, so paths are resolved here.
 *
 * @api
 */
final class DotArrayAccessor
{
    /**
     * @var array<array-key, mixed>
     */
    private array $data;

    /**
     * Content of the objects that were read. Several rules often lead into the same object, and
     * reading a model with its relations takes long.
     *
     * @var WeakMap<object, mixed>
     */
    private readonly WeakMap $contents;

    /**
     * Places of the objects that could not be read during a search.
     *
     * @var list<non-empty-list<string>>
     */
    private array $unreadable = [];

    /**
     * @param array<string, mixed> $data Initial data array
     * @param (Closure(object): mixed)|null $readObject Returns the content of an object, so that a
     *                                  path can lead into it. Without it, objects have no content.
     *                                  When it throws, the object is replaced by a redaction mark:
     *                                  nobody knows whether the path leads into it
     */
    public function __construct(
        array $data = [],
        private readonly ?Closure $readObject = null
    ) {
        $this->data = $data;
        $this->contents = new WeakMap();
    }

    /**
     * Create accessor from an existing array.
     *
     * @param array<string, mixed> $data Data array
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function has(string $path): bool
    {
        return $this->locate($path) !== [];
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $keys = $this->locate($path)[0] ?? null;

        return $keys === null ? $default : $this->read($keys);
    }

    /**
     * Set a value where get() finds it, or create the path from nested arrays.
     */
    public function set(string $path, mixed $value): void
    {
        $this->replace($this->locate($path)[0] ?? explode('.', $path), $value);
    }

    public function delete(string $path): void
    {
        $keys = $this->locate($path)[0] ?? null;

        if ($keys !== null) {
            $this->remove($keys);
        }
    }

    /**
     * Find every place that a path leads to, the one with the longest keys first.
     *
     * A rule has to be applied to all of them. Masking only the first one would leave the value
     * readable in the others.
     *
     * @return list<non-empty-list<string>> The keys from the top level to each place
     */
    public function locate(string $path): array
    {
        $found = $this->locateIn($this->data, explode('.', $path));

        foreach ($this->unreadable as $keys) {
            $this->replace($keys, Mask::MASK_REDACTED);
        }

        $this->unreadable = [];

        return $found;
    }

    /**
     * Read the value in a place that locate() returned.
     *
     * @param non-empty-list<string> $keys
     */
    public function read(array $keys): mixed
    {
        $value = $this->data;

        foreach ($keys as $key) {
            $value = $this->itemsOf($value)[$key] ?? null;
        }

        return $value;
    }

    /**
     * Replace the value in a place that locate() returned.
     *
     * An object on the way becomes an array with its content, except for stdClass.
     *
     * @param non-empty-list<string> $keys
     */
    public function replace(array $keys, mixed $value): void
    {
        $this->change(
            $this->data,
            $keys,
            static function (array &$items, int|string $key) use ($value): void {
                $items[$key] = $value;
            }
        );
    }

    /**
     * Remove the value in a place that locate() returned.
     *
     * @param non-empty-list<string> $keys
     */
    public function remove(array $keys): void
    {
        $this->change(
            $this->data,
            $keys,
            static function (array &$items, int|string $key): void {
                unset($items[$key]);
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        /** @var array<string, mixed> */
        return $this->data;
    }

    /**
     * Get a Dot instance for advanced operations. It works on the data of this accessor.
     *
     * @return Dot<array-key, mixed>
     */
    public function getDot(): Dot
    {
        $dot = new Dot();
        $dot->setReference($this->data);

        return $dot;
    }

    /**
     * @param non-empty-list<string> $segments
     * @param list<string> $parents The keys from the top level to $data
     * @return list<non-empty-list<string>>
     */
    private function locateIn(mixed $data, array $segments, array $parents = []): array
    {
        $items = $this->itemsOf($data);
        $found = [];

        for ($length = count($segments); $items !== [] && $length > 0; $length--) {
            $key = implode('.', array_slice($segments, 0, $length));
            $rest = array_slice($segments, $length);

            if (!array_key_exists($key, $items)) {
                continue;
            }

            $place = [...$parents, $key];

            try {
                $inner = $rest === [] ? [[]] : $this->locateIn($items[$key], $rest, $place);
            } catch (Throwable) {
                $this->unreadable[] = $place;
                continue;
            }

            foreach ($inner as $keys) {
                $found[] = [$key, ...$keys];
            }
        }

        return $found;
    }

    /**
     * Get the items of an array or an object. Every other value has none.
     *
     * @return array<array-key, mixed>
     */
    private function itemsOf(mixed $value): array
    {
        if (is_object($value) && $this->readObject instanceof Closure) {
            $value = $this->contents[$value] ??= ($this->readObject)($value);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Go down to a place and change it there, without a copy of the levels on the way.
     *
     * An item can be a reference to a variable of the application, for example after a loop with
     * "foreach ($rows as &$row)". Writing to it would remove a masked field there as well, so the
     * references of a level are dissolved before it is written to.
     *
     * @param array<array-key, mixed> $items
     * @param non-empty-list<string> $keys
     * @param Closure(array<array-key, mixed>&, array-key): void $change
     */
    private function change(array &$items, array $keys, Closure $change): void
    {
        // Reflection does not accept "0" for the integer key 0, unlike the array itself
        $key = array_key_first([array_shift($keys) => null]);

        if (
            array_key_exists($key, $items)
            && ReflectionReference::fromArrayElement($items, $key) instanceof ReflectionReference
        ) {
            $items = array_map(static fn(mixed $item): mixed => $item, $items);
        }

        if ($keys === []) {
            $change($items, $key);

            return;
        }

        $isPlainObject = ($items[$key] ?? null) instanceof stdClass;
        $inner = $this->itemsOf($items[$key] ?? null);
        // A second holder of the inner array would make PHP copy it on the first write
        $items[$key] = null;
        $this->change($inner, $keys, $change);
        $items[$key] = $isPlainObject ? (object) $inner : $inner;
    }
}

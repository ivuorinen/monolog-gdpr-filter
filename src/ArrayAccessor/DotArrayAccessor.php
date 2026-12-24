<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\ArrayAccessor;

use Adbar\Dot;
use Ivuorinen\MonologGdprFilter\Contracts\ArrayAccessorInterface;

/**
 * ArrayAccessor implementation using Adbar\Dot library.
 *
 * This class wraps the Adbar\Dot library to implement ArrayAccessorInterface,
 * allowing the library to be swapped without affecting consuming code.
 *
 * @api
 */
final class DotArrayAccessor implements ArrayAccessorInterface
{
    /** @var Dot<array-key, mixed> */
    private readonly Dot $dot;

    /**
     * @param array<string, mixed> $data Initial data array
     */
    public function __construct(array $data = [])
    {
        $this->dot = new Dot($data);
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

    #[\Override]
    public function has(string $path): bool
    {
        return $this->dot->has($path);
    }

    #[\Override]
    public function get(string $path, mixed $default = null): mixed
    {
        return $this->dot->get($path, $default);
    }

    /**
     * Set a value where get() finds it.
     *
     * Dot reads the literal key "user.password" but always writes to the key "password" inside
     * "user". The mask was then stored next to the value that it should have replaced. Flat keys
     * like this are usual in ECS and OpenTelemetry data.
     */
    #[\Override]
    public function set(string $path, mixed $value): void
    {
        $data = self::withoutReferences($this->dot->all(), explode('.', $path));
        $isFlat = array_key_exists($path, $data);

        if ($isFlat) {
            $data[$path] = $value;
        }

        $this->dot->setArray($data);

        if (!$isFlat) {
            $this->dot->set($path, $value);
        }
    }

    #[\Override]
    public function delete(string $path): void
    {
        $data = self::withoutReferences($this->dot->all(), explode('.', $path));
        $this->dot->setArray($data);
        $this->dot->delete($path);
    }

    /**
     * Copy the arrays along a path, so that a change does not reach data of the caller.
     *
     * An item can be a reference. Dot writes through it, and a removed field was then missing in
     * the application as well.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $segments
     * @return array<array-key, mixed>
     */
    private static function withoutReferences(array $data, array $segments): array
    {
        $copy = [];
        foreach ($data as $key => $value) {
            $copy[$key] = $value;
        }

        $segment = array_shift($segments);
        if ($segment !== null && is_array($copy[$segment] ?? null)) {
            $copy[$segment] = self::withoutReferences($copy[$segment], $segments);
        }

        return $copy;
    }

    #[\Override]
    public function all(): array
    {
        return $this->dot->all();
    }

    /**
     * Get the underlying Dot instance for advanced operations.
     *
     * @return Dot<array-key, mixed>
     */
    public function getDot(): Dot
    {
        return $this->dot;
    }
}

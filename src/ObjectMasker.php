<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Closure;
use DateTimeInterface;
use Error;
use Exception;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use JsonSerializable;
use __PHP_Incomplete_Class;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Masks objects in the form in which Monolog writes them.
 *
 * Formatters turn objects into text after all processors have run, so personal data inside an
 * object would otherwise skip masking. An object without anything to mask is returned as the same
 * instance, because other handlers may rely on its type.
 *
 * @internal This class is for internal use within the GDPR processor
 */
final class ObjectMasker
{
    /**
     * Encode what can be encoded. An object with one unusable property is still masked.
     */
    private const int JSON_FLAGS = JSON_PARTIAL_OUTPUT_ON_ERROR
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param Closure(string): string $maskString
     * @param Closure(array<mixed>): array<mixed> $maskArray
     */
    public function mask(object $object, Closure $maskString, Closure $maskArray): mixed
    {
        return match (true) {
            self::isKeptAsObject($object) => $object,
            $object instanceof Throwable => $this->maskThrowable($object, $maskString),
            default => $this->maskContent($object, $maskString, $maskArray),
        };
    }

    /**
     * Mask what a formatter would print, and keep the object when there is nothing to mask.
     *
     * @param Closure(string): string $maskString
     * @param Closure(array<mixed>): array<mixed> $maskArray
     */
    private function maskContent(object $object, Closure $maskString, Closure $maskArray): mixed
    {
        try {
            $plain = self::toPlainValue($object);
        } catch (Throwable) {
            // The content is unknown, so it cannot be declared harmless.
            return Mask::MASK_REDACTED;
        }

        $masked = match (true) {
            is_string($plain) => $maskString($plain),
            is_array($plain) => $maskArray($plain),
            default => $plain,
        };

        return match (true) {
            $masked === $plain => $object,
            // Some formatters print only the class name, and a copy would show every property
            $object instanceof __PHP_Incomplete_Class => Mask::MASK_REDACTED,
            $object instanceof stdClass => (object) $masked,
            default => $masked,
        };
    }

    /**
     * Get the items of an object to which a field rule can apply.
     *
     * An object that cannot be read has none. mask() then replaces it as a whole.
     *
     * @return array<array-key, mixed>
     */
    public static function itemsOf(object $object): array
    {
        if (self::isKeptAsObject($object) || $object instanceof Throwable) {
            return [];
        }

        try {
            $plain = self::toPlainValue($object);
        } catch (Throwable) {
            return [];
        }

        return is_array($plain) ? $plain : [];
    }

    /**
     * Dates and enums hold no free text, and formatters treat them specially.
     */
    private static function isKeptAsObject(object $object): bool
    {
        return $object instanceof DateTimeInterface || $object instanceof UnitEnum;
    }

    /**
     * Convert an object the way Monolog's formatters do: jsonSerialize(), __toString(), JSON.
     */
    private static function toPlainValue(object $object): mixed
    {
        if ($object instanceof Stringable && !$object instanceof JsonSerializable) {
            return (string) $object;
        }

        return json_decode((string) json_encode($object, self::JSON_FLAGS), true);
    }

    /**
     * Mask the message of an exception and of every previous exception.
     *
     * The result has the same class, since error trackers and formatters check for Throwable.
     * Arguments are removed from the trace, because getTraceAsString() prints them and error
     * trackers read them. An exception with arguments is therefore always copied. Its message can
     * be harmless, and PHP shortens arguments so much that no pattern finds them.
     * Properties that a subclass adds are copied unchanged. Monolog prints few of them, such as
     * the details of a SoapFault, and those are not masked.
     *
     * @param Closure(string): string $maskString
     */
    private function maskThrowable(Throwable $throwable, Closure $maskString): mixed
    {
        $message = $maskString($throwable->getMessage());
        $original = $throwable->getPrevious();
        $previous = $original instanceof Throwable
            ? $this->maskThrowable($original, $maskString)
            : null;
        $trace = $throwable->getTraceAsString();

        if (
            $message === $throwable->getMessage()
            && $previous === $original
            && $maskString($trace) === $trace
            && !self::hasArguments($throwable)
        ) {
            return $throwable;
        }

        try {
            return $this->copyThrowable(
                $throwable,
                $message,
                $previous instanceof Throwable ? $previous : null
            );
        } catch (Throwable) {
            return [
                'class' => $throwable::class,
                'message' => $message,
                'code' => $throwable->getCode(),
                'file' => $throwable->getFile() . ':' . $throwable->getLine(),
            ];
        }
    }

    /**
     * Check whether the trace holds arguments of a call.
     *
     * PHP lists the path of an included file as an argument, even when it records no others.
     */
    private static function hasArguments(Throwable $throwable): bool
    {
        $includes = ['include', 'include_once', 'require', 'require_once'];

        return array_any(
            $throwable->getTrace(),
            static fn(array $frame): bool => ($frame['args'] ?? []) !== []
                && !in_array($frame['function'], $includes, true)
        );
    }

    /**
     * Copy an exception with another message. PHP does not allow exceptions to be cloned.
     */
    private function copyThrowable(
        Throwable $throwable,
        string $message,
        ?Throwable $previous
    ): Throwable {
        $copy = (new ReflectionClass($throwable))->newInstanceWithoutConstructor();

        for (
            $class = new ReflectionClass($throwable);
            $class !== false;
            $class = $class->getParentClass()
        ) {
            foreach ($class->getProperties() as $property) {
                if (
                    $property->isStatic()
                    || $property->isVirtual()
                    || $property->class !== $class->getName()
                    || !$property->isInitialized($throwable)
                ) {
                    continue;
                }

                $property->setRawValue($copy, $property->getRawValue($throwable));
            }
        }

        $base = $throwable instanceof Exception ? Exception::class : Error::class;
        $replacements = [
            'message' => $message,
            'previous' => $previous,
            'trace' => array_map(
                static fn(array $frame): array => array_diff_key($frame, ['args' => true]),
                $throwable->getTrace()
            ),
        ];

        foreach ($replacements as $name => $value) {
            (new ReflectionProperty($base, $name))->setValue($copy, $value);
        }

        return $copy;
    }
}

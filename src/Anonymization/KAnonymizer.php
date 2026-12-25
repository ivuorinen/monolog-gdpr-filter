<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Anonymization;

/**
 * Generalizes attributes that identify a person in combination (quasi-identifiers).
 *
 * This is one step towards k-anonymity, not a guarantee of it. A dataset is k-anonymous when at
 * least k records share each combination of these attributes, and this class does not count
 * them. Check the group sizes of the result before you publish it.
 *
 * Common use cases:
 * - Age generalization (25 -> "20-29")
 * - Location generalization (specific address -> region)
 * - Date generalization (specific date -> month/year)
 *
 * @api
 */
final class KAnonymizer
{
    /**
     * Group for values that cannot be generalized, such as an age of "n/a".
     *
     * They used to become 0 or the current date, which looks like data but is wrong.
     */
    public const string UNKNOWN = 'unknown';

    /**
     * @var array<string,GeneralizationStrategy>
     */
    private array $strategies = [];

    /**
     * @var callable(string,mixed,mixed):void|null
     */
    private $auditLogger;

    /**
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger
     */
    public function __construct(?callable $auditLogger = null)
    {
        $this->auditLogger = $auditLogger;
    }

    /**
     * Register a generalization strategy for a field.
     */
    public function registerStrategy(string $field, GeneralizationStrategy $strategy): self
    {
        $this->strategies[$field] = $strategy;
        return $this;
    }

    /**
     * Register an age generalization strategy.
     *
     * @param int $rangeSize Size of age ranges (e.g., 10 for 20-29, 30-39)
     */
    public function registerAgeStrategy(string $field, int $rangeSize = 10): self
    {
        $this->strategies[$field] = new GeneralizationStrategy(
            static function (mixed $value) use ($rangeSize): string {
                return self::toRange($value, $rangeSize);
            },
            'age'
        );
        return $this;
    }

    /**
     * Register a date generalization strategy.
     *
     * A value without a full date becomes UNKNOWN. A year on its own stays as it is, because it is
     * already as general as the result can be.
     *
     * @param string $precision 'year', 'month', 'quarter'
     */
    public function registerDateStrategy(string $field, string $precision = 'month'): self
    {
        $this->strategies[$field] = new GeneralizationStrategy(
            static function (mixed $value) use ($precision): string {
                if (!$value instanceof \DateTimeInterface) {
                    $text = is_scalar($value) || $value instanceof \Stringable
                        ? trim((string) $value)
                        : '';

                    if (preg_match('/^(?:19|20)\d{2}$/D', $text) === 1) {
                        return $text;
                    }

                    if (!self::isFullDate($text)) {
                        return self::UNKNOWN;
                    }

                    $value = new \DateTimeImmutable($text);
                }

                return match ($precision) {
                    'year' => $value->format('Y'),
                    'quarter' => $value->format('Y') . '-Q'
                        . (int) ceil((int) $value->format('n') / 3),
                    default => $value->format('Y-m'),
                };
            },
            'date'
        );
        return $this;
    }

    /**
     * Register a location/ZIP code generalization strategy.
     *
     * A code that is not longer than the prefix is masked completely.
     *
     * @param int $prefixLength Number of characters to keep
     */
    public function registerLocationStrategy(string $field, int $prefixLength = 3): self
    {
        $this->strategies[$field] = new GeneralizationStrategy(
            static function (mixed $value) use ($prefixLength): string {
                $value = (string) $value;
                $length = mb_strlen($value, 'UTF-8');
                $kept = $length > $prefixLength ? $prefixLength : 0;

                return mb_substr($value, 0, $kept, 'UTF-8') . str_repeat('*', $length - $kept);
            },
            'location'
        );
        return $this;
    }

    /**
     * Register a numeric range generalization strategy.
     *
     * @param int $rangeSize Size of numeric ranges
     */
    public function registerNumericRangeStrategy(string $field, int $rangeSize = 10): self
    {
        $this->strategies[$field] = new GeneralizationStrategy(
            static function (mixed $value) use ($rangeSize): string {
                return self::toRange($value, $rangeSize);
            },
            'numeric_range'
        );
        return $this;
    }

    /**
     * Put a number into a range like "20-29".
     */
    private static function toRange(mixed $value, int $rangeSize): string
    {
        if (!is_numeric($value)) {
            return self::UNKNOWN;
        }

        $lowerBound = (int) floor((int) $value / $rangeSize) * $rangeSize;

        return sprintf('%d-%d', $lowerBound, $lowerBound + $rangeSize - 1);
    }

    /**
     * Check that a text names a year, a month and a day.
     *
     * PHP fills in whatever is missing from the current time. It also reads four digits as a clock
     * time, so the birth year "1950" became today at 19:50.
     */
    private static function isFullDate(string $text): bool
    {
        $parts = date_parse($text);

        return $parts['error_count'] === 0
            && $parts['year'] !== false
            && $parts['month'] !== false
            && $parts['day'] !== false;
    }

    /**
     * Register a custom generalization strategy.
     *
     * @param callable(mixed):string $generalizer
     */
    public function registerCustomStrategy(string $field, callable $generalizer): self
    {
        $this->strategies[$field] = new GeneralizationStrategy($generalizer, 'custom');
        return $this;
    }

    /**
     * Anonymize a single record.
     *
     * @param array<string,mixed> $record The record to anonymize
     * @return array<string,mixed> The anonymized record
     */
    public function anonymize(array $record): array
    {
        foreach ($this->strategies as $field => $strategy) {
            if (isset($record[$field])) {
                $original = $record[$field];
                $record[$field] = $strategy->generalize($original);

                if ($this->auditLogger !== null && $record[$field] !== $original) {
                    ($this->auditLogger)(
                        "k-anonymity.{$field}",
                        $original,
                        $record[$field]
                    );
                }
            }
        }

        return $record;
    }

    /**
     * Anonymize a batch of records.
     *
     * @param list<array<string,mixed>> $records
     * @return list<array<string,mixed>>
     */
    public function anonymizeBatch(array $records): array
    {
        return array_map($this->anonymize(...), $records);
    }

    /**
     * Get registered strategies.
     *
     * @return array<string,GeneralizationStrategy>
     */
    public function getStrategies(): array
    {
        return $this->strategies;
    }

    /**
     * Set the audit logger.
     *
     * @param callable(string,mixed,mixed):void|null $auditLogger
     */
    public function setAuditLogger(?callable $auditLogger): void
    {
        $this->auditLogger = $auditLogger;
    }

    /**
     * Create a pre-configured anonymizer for common GDPR scenarios.
     */
    public static function createGdprDefault(?callable $auditLogger = null): self
    {
        return new self($auditLogger)
            ->registerAgeStrategy('age')
            ->registerDateStrategy('birth_date', 'year')
            ->registerDateStrategy('created_at', 'month')
            ->registerLocationStrategy('zip_code', 3)
            ->registerLocationStrategy('postal_code', 3);
    }
}

<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;

/**
 * FieldMaskConfig: configuration for masking/removal per field path.
 *
 * @api
 */
final readonly class FieldMaskConfig
{
    public const string MASK_REGEX = 'mask_regex';

    public const string REMOVE = 'remove';

    public const string REPLACE = 'replace';

    public function __construct(
        public string $type,
        public ?string $replacement = null
    ) {}

    /**
     * Create a configuration for field removal.
     */
    public static function remove(): self
    {
        return new self(self::REMOVE);
    }

    /**
     * Create a configuration for static replacement.
     *
     * @param string $replacement The replacement value
     */
    public static function replace(string $replacement): self
    {
        return new self(self::REPLACE, $replacement);
    }

    /**
     * Create a configuration that uses the processor's global regex patterns.
     * This is a shorthand for indicating "apply regex masking from the processor".
     */
    public static function useProcessorPatterns(): self
    {
        return new self(self::MASK_REGEX);
    }

    /**
     * Create a configuration for regex-based masking.
     *
     * @param string $pattern The regex pattern
     * @param string $replacement The replacement string (default: '***MASKED***')
     *
     * @throws InvalidConfigurationException|InvalidRegexPatternException When pattern
     *                           is empty, invalid or prone to catastrophic backtracking,
     *                           or replacement is empty
     */
    public static function regexMask(string $pattern, string $replacement = Mask::MASK_MASKED): self
    {
        // Validate pattern is not empty
        if (trim($pattern) === '') {
            throw InvalidConfigurationException::emptyValue('regex pattern');
        }

        // Validate replacement is not empty
        if (trim($replacement) === '') {
            throw InvalidConfigurationException::emptyValue('replacement string');
        }

        // Validate regex pattern syntax
        if (!self::isValidRegexPattern($pattern)) {
            throw InvalidRegexPatternException::forPattern($pattern, 'Invalid regex pattern syntax');
        }

        PatternValidator::reportExponentialPattern($pattern);

        return new self(self::MASK_REGEX, $pattern . '::' . $replacement);
    }

    /**
     * Check if this configuration should remove the field.
     */
    public function shouldRemove(): bool
    {
        return $this->type === self::REMOVE;
    }

    /**
     * Check if this configuration has a regex pattern.
     */
    public function hasRegexPattern(): bool
    {
        return $this->type === self::MASK_REGEX;
    }

    /**
     * Get the regex pattern from a regex mask configuration.
     *
     * @return string|null The regex pattern or null if not a regex mask
     */
    public function getRegexPattern(): ?string
    {
        if ($this->type !== self::MASK_REGEX || $this->replacement === null) {
            return null;
        }

        return self::splitJoined($this->replacement)[0];
    }

    /**
     * Get the replacement value.
     *
     * @return string|null The replacement value
     */
    public function getReplacement(): ?string
    {
        if ($this->type === self::MASK_REGEX && $this->replacement !== null) {
            return self::splitJoined($this->replacement)[1] ?? Mask::MASK_MASKED;
        }

        return $this->replacement;
    }

    /**
     * Separate a joined "pattern::replacement" string.
     *
     * The public $replacement property holds the joined form, and both halves may contain "::"
     * themselves. The right separator is the first one with a complete pattern to its left:
     * earlier ones cut the pattern before its closing delimiter. When no separator qualifies,
     * the first one is used.
     *
     * @return array{0: string, 1?: string}
     */
    private static function splitJoined(string $joined): array
    {
        $offset = 0;
        while (($position = strpos($joined, '::', $offset)) !== false) {
            $pattern = substr($joined, 0, $position);
            if (self::isValidRegexPattern($pattern)) {
                return [$pattern, substr($joined, $position + 2)];
            }

            $offset = $position + 1;
        }

        /** @var array{0: string, 1?: string} $parts */
        $parts = explode('::', $joined, 2);

        return $parts;
    }

    /**
     * Restore an instance from var_export() output.
     *
     * Laravel's "config:cache" stores configuration this way. Without this method a config file
     * that holds a FieldMaskConfig can be cached, but the application then fails to start.
     *
     * @param array{type: string, replacement: string|null} $properties
     */
    public static function __set_state(array $properties): self
    {
        return new self($properties['type'], $properties['replacement']);
    }

    /**
     * Convert to array representation.
     *
     * @return (null|string)[]
     *
     * @psalm-return array{type: string, replacement: null|string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'replacement' => $this->replacement,
        ];
    }

    /**
     * Create from array representation.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidConfigurationException|InvalidRegexPatternException When data contains invalid values
     */
    public static function fromArray(array $data): self
    {
        $type = $data['type'] ?? self::REPLACE;
        $replacement = $data['replacement'] ?? null;

        // Validate type
        $validTypes = [self::MASK_REGEX, self::REMOVE, self::REPLACE];
        if (!in_array($type, $validTypes, true)) {
            $validList = implode(', ', $validTypes);
            throw InvalidConfigurationException::forParameter(
                'type',
                $type,
                sprintf("Must be one of: %s", $validList)
            );
        }

        // Validate replacement for REPLACE type - only when explicitly provided
        if (
            $type === self::REPLACE &&
            array_key_exists('replacement', $data) &&
            ($replacement === null || trim($replacement) === '')
        ) {
            throw InvalidConfigurationException::forParameter(
                'replacement',
                null,
                'Cannot be null or empty for REPLACE type'
            );
        }

        return new self($type, $replacement);
    }

    /**
     * Validate if a regex pattern is syntactically correct.
     *
     * @param string $pattern The regex pattern to validate
     * @return bool True if valid, false otherwise
     */
    private static function isValidRegexPattern(string $pattern): bool
    {
        // Suppress warnings for invalid patterns
        $previousErrorReporting = error_reporting(E_ERROR);

        try {
            // Test the pattern by attempting to use it
            /** @psalm-suppress ArgumentTypeCoercion - Pattern validated by caller */
            $result = @preg_match($pattern, '');

            // Check if preg_match succeeded (returns 0 or 1) or failed (returns false)
            $isValid = $result !== false;

            // Additional check for PREG errors
            if ($isValid && preg_last_error() !== PREG_NO_ERROR) {
                $isValid = false;
            }

            // Additional validation for effectively empty patterns
            // Check for patterns that are effectively empty (like '//' or '/\s*/')
            // Extract the pattern content between delimiters
            if ($isValid && preg_match('/^(.)(.*?)\1[gimuxXs]*$/', $pattern, $matches)) {
                $patternContent = $matches[2];
                // Reject patterns that are empty or only whitespace-based
                if ($patternContent === '' || trim($patternContent) === '' || $patternContent === '\s*') {
                    $isValid = false;
                }
            }

            return $isValid;
        } finally {
            // Restore previous error reporting level
            error_reporting($previousErrorReporting);
        }
    }
}

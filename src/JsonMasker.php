<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use JsonException;

/**
 * Handles JSON structure detection and masking within log messages.
 *
 * This class provides methods to find JSON structures in strings,
 * parse them, apply masking, and re-encode them.
 */
final class JsonMasker
{
    /**
     * Size of one entry in the result of findBalancedEnds().
     */
    private const int POSITION_BYTES = 4;

    /**
     * Marks the digits of an integer that is too large for PHP until the JSON is encoded.
     */
    private const string LARGE_INTEGER = "\0int:";

    /**
     * @param callable(array<mixed>|string, int):(array<mixed>|string) $recursiveMaskCallback
     * @param callable(string, mixed, mixed):void|null $auditLogger
     */
    public function __construct(
        private $recursiveMaskCallback,
        private $auditLogger = null
    ) {}

    /**
     * Find and process JSON structures in the message.
     */
    public function processMessage(string $message): string
    {
        if (strpbrk($message, '{[') === false) {
            return $message;
        }

        $ends = $this->findBalancedEnds($message, ['{' => '}', '[' => ']']);
        $result = '';
        $length = strlen($message);
        $position = 0;

        while ($position < $length) {
            $start = $position + strcspn($message, '{[', $position);
            $result .= substr($message, $position, $start - $position);
            $position = $start;

            $end = $start < $length ? $this->readPosition($ends, $start) : null;

            if ($end !== null) {
                $position = $end + 1;
                $candidate = substr($message, $start, $position - $start);
                $result .= $this->processCandidate($candidate);
            } elseif ($start < $length) {
                // An opening character without a counterpart is ordinary text
                $result .= $message[$start];
                $position++;
            }
        }

        return $result;
    }

    /**
     * Extract a balanced JSON structure starting from the given position.
     */
    public function extractBalancedStructure(string $message, int $startPos): ?string
    {
        $open = $message[$startPos];
        $close = $open === '{' ? '}' : ']';
        $end = $this->readPosition(
            $this->findBalancedEnds($message, [$open => $close]),
            $startPos
        );

        return $end === null ? null : substr($message, $startPos, $end - $startPos + 1);
    }

    /**
     * Find the closing position for every opening character.
     *
     * Each entry answers the question "where does a scan that starts here, outside a string,
     * return to level zero?". Scanning forward from every opening character answers it too, but
     * takes quadratic time when nothing closes: 8 KB of "[" kept a process busy for 17 seconds.
     *
     * Going backwards needs one pass. The three variables hold the first unmatched closing
     * position for a scan that starts at the current character, one per state the scan can be in.
     *
     * The result is a string with a 32-bit number for each character, to be read with
     * readPosition(). An array took 25 times the size of the message, which was enough to reach
     * the memory limit with a message of 6 MB. An opening character has the position of its
     * counterpart, a closing one the position at which a scan goes on after it.
     *
     * @param array<array-key, string> $pairs Opening character => closing character
     */
    private function findBalancedEnds(string $message, array $pairs): string
    {
        $positions = str_repeat("\0", strlen($message) * self::POSITION_BYTES);

        foreach ($pairs as $open => $close) {
            $outside = null;
            $inString = null;
            $escaped = null;

            for ($i = strlen($message) - 1; $i >= 0; $i--) {
                $char = $message[$i];
                $nextInString = $inString;

                if ($char === '"') {
                    $inString = $outside;
                    $outside = $nextInString;
                } elseif ($char === '\\') {
                    // Starts an escape inside a string and has no meaning outside
                    $inString = $escaped;
                } elseif ($char === $close) {
                    $this->writePosition($positions, $i, $outside);
                    $outside = $i;
                } elseif ($char === (string) $open && $outside !== null) {
                    $this->writePosition($positions, $i, $outside);
                    $outside = $this->readPosition($positions, $outside);
                }

                $escaped = $nextInString;
            }
        }

        return $positions;
    }

    /**
     * Read the position stored for a character. Zero stands for none: nothing closes at the start.
     */
    private function readPosition(string $positions, int $index): ?int
    {
        $bytes = substr($positions, $index * self::POSITION_BYTES, self::POSITION_BYTES);
        $position = (int) hexdec(bin2hex($bytes));

        return $position === 0 ? null : $position;
    }

    /**
     * Store a position byte by byte. Every function that replaces a part would copy the string.
     */
    private function writePosition(string &$positions, int $index, ?int $position): void
    {
        foreach (str_split(pack('N', $position ?? 0)) as $offset => $byte) {
            $positions[$index * self::POSITION_BYTES + $offset] = $byte;
        }
    }

    /**
     * Process a potential JSON candidate string.
     *
     * The candidate is returned as it was when there is nothing to mask. Encoding it again would
     * round large integers and turn 10.0 into 10.
     */
    public function processCandidate(string $potentialJson): string
    {
        try {
            // Try to parse as JSON
            $decoded = json_decode($potentialJson, true, 512, JSON_THROW_ON_ERROR);

            // If successfully decoded, apply masking and re-encode
            if ($decoded !== null) {
                $masked = ($this->recursiveMaskCallback)($decoded, 0);
                if ($masked === $decoded) {
                    return $this->maskCompactForm($potentialJson, $decoded);
                }

                $reEncoded = $this->encodePreservingEmptyObjects($masked, $potentialJson);

                if ($reEncoded === false) {
                    // Something had to be masked, so the original must not come back
                    $reEncoded = '"' . MaskConstants::MASK_REDACTED . '"';
                }

                // Log the operation if audit logger is available
                if ($this->auditLogger !== null && $reEncoded !== $potentialJson) {
                    ($this->auditLogger)('json_masked', $potentialJson, $reEncoded);
                }

                return $reEncoded;
            }
        } catch (JsonException) {
            // Not valid JSON, leave as-is to be processed by regular patterns
        }

        return $potentialJson;
    }

    /**
     * Look for matches that only show in the compact form of JSON without a masked value.
     *
     * Patterns that include a key are written for compact JSON. Spaces and escapes in the original
     * text hide a match, and a repeated key hides the earlier value from the decoded data. That
     * value cannot be checked, so only the last one is kept.
     *
     * @param array<mixed>|string $decoded
     */
    private function maskCompactForm(string $json, array|string $decoded): string
    {
        $compact = $this->encodePreservingEmptyObjects($decoded, $json);

        if ($compact === false || $compact === $json) {
            return $json;
        }

        $masked = ($this->recursiveMaskCallback)($compact, 0);

        if (
            !is_string($masked)
            || ($masked === $compact && $this->countKeys($json) === $this->countKeys($compact))
        ) {
            return $json;
        }

        if ($this->auditLogger !== null) {
            ($this->auditLogger)('json_masked', $json, $masked);
        }

        return $masked;
    }

    /**
     * Count the keys in JSON text. Outside of strings, a colon only follows a key.
     */
    private function countKeys(string $json): int
    {
        return substr_count(
            (string) preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $json),
            ':'
        );
    }

    /**
     * Encode JSON while preserving empty object structures from the original.
     *
     * @param array<mixed>|string $data The data to encode.
     * @param string $originalJson The original JSON string.
     *
     * @return false|string The encoded JSON string or false on failure.
     */
    public function encodePreservingEmptyObjects(array|string $data, string $originalJson): string|false
    {
        // Handle simple empty cases first
        if (in_array($data, ['', '0', []], true)) {
            if ($originalJson === '{}') {
                return '{}';
            }

            if ($originalJson === '[]') {
                return '[]';
            }
        }

        // json_decode(..., true) turned every JSON object into a PHP array, so an empty
        // object is indistinguishable from an empty array by the time we re-encode.
        // Walk the original structure to restore object identity where it was lost.
        $encoded = json_encode(
            $this->restoreObjectShape(
                $data,
                json_decode($originalJson, false, 512, JSON_BIGINT_AS_STRING)
            ),
            JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION
                | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($encoded === false) {
            return false;
        }

        // Without the quotes, or a pattern such as /"account":\d+/ would miss the number
        return preg_replace('/"\\\\u0000int:(-?\d+)"/', '$1', $encoded) ?? $encoded;
    }

    /**
     * Restore object-vs-array identity on the processed data using the original shape.
     *
     * Only the container type is taken from $original; every value comes from the
     * processed $data, so masking is never undone. The one exception is an integer that is too
     * large for PHP. It was decoded as a rounded float, and if that is still the value, its digits
     * are taken from $original.
     *
     * @param mixed $data Processed value.
     * @param mixed $original Same position in the originally decoded (object-preserving) JSON.
     */
    private function restoreObjectShape(mixed $data, mixed $original): mixed
    {
        if (!is_array($data)) {
            return is_float($data) && is_string($original) && $data === (float) $original
                ? self::LARGE_INTEGER . $original
                : $data;
        }

        if (is_object($original)) {
            $result = new \stdClass();
            foreach ($data as $key => $value) {
                $result->{(string) $key} = $this->restoreObjectShape(
                    $value,
                    $original->{(string) $key} ?? null
                );
            }

            return $result;
        }

        $result = [];
        foreach ($data as $key => $value) {
            $result[$key] = $this->restoreObjectShape(
                $value,
                is_array($original) ? ($original[$key] ?? null) : null
            );
        }

        return $result;
    }

    /**
     * Fix empty arrays that should be empty objects in the encoded JSON.
     */
    #[\Deprecated(message: <<<'TXT'
    Superseded by restoreObjectShape(), which compares structures instead
                 of rewriting the first N `[]` occurrences in the encoded output — that
                 blind replacement also corrupted `[]` appearing inside string values.
    TXT)]
    public function fixEmptyObjects(string $encoded, string $original): string
    {
        $originalEmptyObjects = substr_count($original, '{}');
        $encodedEmptyArrays = substr_count($encoded, '[]');

        if ($originalEmptyObjects > 0 && $encodedEmptyArrays >= $originalEmptyObjects) {
            for ($i = 0; $i < $originalEmptyObjects; $i++) {
                $encoded = preg_replace('/\[\]/', '{}', $encoded, 1) ?? $encoded;
            }
        }

        return $encoded;
    }
}

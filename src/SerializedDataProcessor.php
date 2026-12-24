<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

/**
 * Processes serialized data formats like print_r, var_export, and serialize output.
 *
 * Detects and masks sensitive data within:
 * - print_r() output: Array (key => value) format
 * - var_export() output: array('key' => 'value') format
 * - serialize() output: a:1:{s:3:"key";s:5:"value";}
 * - json_encode() output: {"key":"value"}
 *
 * @api
 */
final class SerializedDataProcessor
{
    /**
     * @var callable(string):string
     */
    private $stringMasker;

    /**
     * @var callable(string,mixed,mixed):void|null
     */
    private $auditLogger;

    /**
     * @param callable(string):string $stringMasker Function to mask strings
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger
     */
    public function __construct(
        callable $stringMasker,
        ?callable $auditLogger = null
    ) {
        $this->stringMasker = $stringMasker;
        $this->auditLogger = $auditLogger;
    }

    /**
     * Process a message that may contain serialized data.
     *
     * Automatically detects the format and applies masking. Text around the serialized data is not
     * masked; pass the message through GdprProcessor for that.
     *
     * @param string $message The message to process
     * @return string The processed message with masked data
     */
    public function process(string $message): string
    {
        if ($message === '') {
            return $message;
        }

        // Goes first, because it relies on string lengths that the other formats would change
        $message = $this->processSerializeOutput($message);
        $message = $this->processEmbeddedJson($message);
        $message = $this->processPrintROutput($message);

        return $this->processVarExportOutput($message);
    }

    /**
     * Process embedded JSON strings in the message.
     *
     * A recursive pattern did this before. It lost its way at a brace inside a string, and with
     * 10 KB of JSON it ran out of stack and returned an empty message.
     */
    private function processEmbeddedJson(string $message): string
    {
        $masker = new JsonMasker(
            fn(array|string $data): array|string => is_array($data)
                ? $this->maskArray($data, 'json')
                : $this->mask($data, 'json')
        );

        return $masker->processMessage($message);
    }

    /**
     * Process print_r output format.
     *
     * Example format:
     * Array
     * (
     *     [key] => value
     *     [name:protected] => value
     *     [nested] => Array
     *         (
     *             [inner] => data
     *         )
     * )
     *
     * Values have no end marker. A value is taken to reach to the next key, or to the line with
     * the closing parenthesis after the last key. A key can contain brackets, as in form data.
     */
    private function processPrintROutput(string $message): string
    {
        if (preg_match('/(?:Array|Object)\s*\(\s*\[/', $message) !== 1) {
            return $message;
        }

        $parts = preg_split(
            '/(\[(?:[^\[\]\n]|\[[^\[\]\n]{0,200}+\]){1,200}+\]\s*=>[ \t]*)/',
            $message,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        if ($parts === false) {
            return $this->redact('print_r', $message);
        }

        $last = count($parts) - 1;

        for ($i = 2; $i <= $last; $i += 2) {
            $text = $parts[$i];

            if ($i === $last && preg_match('/\n\s*\)/', $text, $end, PREG_OFFSET_CAPTURE) === 1) {
                $text = substr($text, 0, $end[0][1]);
            }

            $value = rtrim($text, " \t\r\n)");

            // The start of a nested structure. Text such as "john@example.com Object" is a value.
            $class = '[\w\\\\\x80-\xff]+(?:@anonymous\S*)?';
            if (preg_match("/^(?:Array|{$class} Object)\s*\($/D", $value) === 1) {
                continue;
            }

            $key = substr($parts[$i - 1], 1, (int) strrpos($parts[$i - 1], ']') - 1);
            $parts[$i] = $this->maskOpenEndedValue($value, 'print_r.' . $key)
                . substr($parts[$i], strlen($value));
        }

        return implode('', $parts);
    }

    /**
     * Mask a value that may run into the text after it, as in a dump that was cut off.
     *
     * A pattern for a whole value finds nothing then. The text up to the end of the line or the
     * next bracket is therefore tried alone first.
     */
    private function maskOpenEndedValue(string $value, string $path): string
    {
        $start = rtrim(substr($value, 0, strcspn($value, "\n[")));

        if ($start !== '' && $start !== $value) {
            $masked = $this->mask($start, $path);

            if ($masked !== $start) {
                return $masked . $this->mask(substr($value, strlen($start)), $path);
            }
        }

        return $this->mask($value, $path);
    }

    /**
     * Process var_export output format.
     *
     * Example format:
     * array (
     *   'key' => 'value',
     *   0 => 'it\'s',
     *   'nested' => array (
     *     'inner' => 'data',
     *   ),
     * )
     *
     * The key is only needed for the audit entry, and a long one is left out. Reading keys of any
     * length made every quote in an unfinished dump start a search up to the end of the text.
     */
    private function processVarExportOutput(string $message): string
    {
        if (preg_match('/array\s*\(/', $message) !== 1) {
            return $message;
        }

        $string = '\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"';
        $key = '\'(?:[^\'\\\\]|\\\\.){0,200}+\'|"(?:[^"\\\\]|\\\\.){0,200}+"';
        $number = '-?\d++(?:\.\d++)?';

        $result = preg_replace_callback(
            "/(?:({$key}|-?\d++)|(?<=['\"\d]))(\s*=>\s*)({$string}|{$number})/s",
            function (array $matches): string {
                [$all, $key, $arrow, $literal] = $matches;
                $quote = in_array($literal[0], ['"', "'"], true) ? $literal[0] : '';
                $value = $quote === ''
                    ? $literal
                    : strtr(substr($literal, 1, -1), ['\\\\' => '\\', '\\' . $quote => $quote]);
                $masked = $this->mask($value, 'var_export.' . trim($key, '"\''));

                if ($masked === $value) {
                    return $all;
                }

                $quote = $quote === '' ? "'" : $quote;

                return $key . $arrow . $quote . addcslashes($masked, '\\' . $quote) . $quote;
            },
            $message
        );

        return $result ?? $this->redact('var_export', $message);
    }

    /**
     * Process PHP serialize() output format.
     *
     * Example format: a:1:{s:3:"key";s:5:"value";}
     *
     * A string is read by its declared length, because it may contain any character, quotes
     * included. When the length is wrong, as in a dump that was edited, the string is read up to
     * the next end marker.
     */
    private function processSerializeOutput(string $message): string
    {
        $result = '';
        $position = 0;
        $token = '/s:(\d{1,10}):"|(?<=[{;])i:(-?\d+);/';

        while (preg_match($token, $message, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$head, $offset] = $match[0];
            $start = $offset + strlen($head);
            $result .= substr($message, $position, $offset - $position);

            if (isset($match[2])) {
                $value = $match[2][0];
                $position = $start;
            } else {
                $end = $start + (int) $match[1][0];
                if (substr($message, $end, 2) !== '";') {
                    $end = strpos($message, '";', $start);
                }

                if ($end === false) {
                    // Without an end marker there is no serialized string in the rest either
                    return $result . substr($message, $offset);
                }

                $value = substr($message, $start, $end - $start);
                $position = $end + 2;
            }

            $masked = $this->mask($this->processEmbeddedJson($value), 'serialize.string');
            $result .= $masked === $value
                ? substr($message, $offset, $position - $offset)
                : sprintf('s:%d:"%s";', strlen($masked), $masked);
        }

        return $result . substr($message, $position);
    }

    /**
     * Recursively mask the strings and numbers in an array.
     *
     * @param array<mixed> $data The data to mask
     * @param string $path Current path for audit logging
     * @return array<mixed> The masked data
     */
    private function maskArray(array $data, string $path): array
    {
        foreach ($data as $key => $value) {
            $itemPath = $path . '.' . $key;

            if (is_array($value)) {
                $data[$key] = $this->maskArray($value, $itemPath);
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $text = (string) $value;
                $masked = $this->mask($text, $itemPath);
                $data[$key] = $masked === $text ? $value : $masked;
            }
        }

        return $data;
    }

    /**
     * Mask one value and record the change.
     */
    private function mask(string $value, string $path): string
    {
        $masked = ($this->stringMasker)($value);

        if ($masked !== $value) {
            $this->logAudit($path, $value, $masked);
        }

        return $masked;
    }

    /**
     * Drop a message that PCRE could not process, because nobody knows what is in it.
     */
    private function redact(string $format, string $message): string
    {
        $this->logAudit($format . '_error', $message, MaskConstants::MASK_REDACTED);

        return MaskConstants::MASK_REDACTED;
    }

    /**
     * Log audit event if logger is configured.
     */
    private function logAudit(string $path, string $original, string $masked): void
    {
        if ($this->auditLogger !== null) {
            ($this->auditLogger)($path, $original, $masked);
        }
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
}

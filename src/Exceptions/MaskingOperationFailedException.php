<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Exceptions;

use Throwable;

/**
 * Exception thrown when a masking operation fails unexpectedly.
 *
 * This exception is thrown when:
 * - A regex replacement operation fails
 * - A field path masking operation encounters an error
 * - A custom callback masking function throws an exception
 * - Data type masking fails due to type conversion issues
 * - JSON masking fails due to malformed JSON structures
 *
 * @api
 */
class MaskingOperationFailedException extends GdprProcessorException
{
    /**
     * Create an exception for a failed regex masking operation.
     *
     * @param string $pattern The regex pattern that failed
     * @param string $input The input string being processed
     * @param string $reason The reason for the failure
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function regexMaskingFailed(
        string $pattern,
        string $input,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf("Regex masking failed for pattern '%s': %s", $pattern, $reason);

        return self::withContext($message, [
            'operation_type' => 'regex_masking',
            'pattern' => $pattern,
            'input_length' => strlen($input),
            'input_preview' => self::describeValue($input),
            'reason' => $reason,
        ], 0, $previous);
    }

    /**
     * Create an exception for a failed field path masking operation.
     *
     * @param string $fieldPath The field path that failed
     * @param mixed $value The value being masked
     * @param string $reason The reason for the failure
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function fieldPathMaskingFailed(
        string $fieldPath,
        mixed $value,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf("Field path masking failed for path '%s': %s", $fieldPath, $reason);

        return self::withContext($message, [
            'operation_type' => 'field_path_masking',
            'field_path' => $fieldPath,
            'value_type' => gettype($value),
            'value_preview' => self::describeValue($value),
            'reason' => $reason,
        ], 0, $previous);
    }

    /**
     * Create an exception for a failed custom callback masking operation.
     *
     * @param string $fieldPath The field path with the custom callback
     * @param mixed $value The value being processed
     * @param string $reason The reason for the failure
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function customCallbackFailed(
        string $fieldPath,
        mixed $value,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf("Custom callback masking failed for path '%s': %s", $fieldPath, $reason);

        return self::withContext($message, [
            'operation_type' => 'custom_callback',
            'field_path' => $fieldPath,
            'value_type' => gettype($value),
            'value_preview' => self::describeValue($value),
            'reason' => $reason,
        ], 0, $previous);
    }

    /**
     * Create an exception for a failed data type masking operation.
     *
     * @param string $dataType The data type being masked
     * @param mixed $value The value being masked
     * @param string $reason The reason for the failure
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function dataTypeMaskingFailed(
        string $dataType,
        mixed $value,
        string $reason,
        ?Throwable $previous = null
    ): static {
        $message = sprintf("Data type masking failed for type '%s': %s", $dataType, $reason);

        return self::withContext($message, [
            'operation_type' => 'data_type_masking',
            'expected_type' => $dataType,
            'actual_type' => gettype($value),
            'value_preview' => self::describeValue($value),
            'reason' => $reason,
        ], 0, $previous);
    }

    /**
     * Create an exception for a failed JSON masking operation.
     *
     * @param string $jsonString The JSON string that failed to be processed
     * @param string $reason The reason for the failure
     * @param int $jsonError Optional JSON error code
     * @param Throwable|null $previous Previous exception for chaining
     */
    public static function jsonMaskingFailed(
        string $jsonString,
        string $reason,
        int $jsonError = 0,
        ?Throwable $previous = null
    ): static {
        $message = 'JSON masking failed: ' . $reason;

        if ($jsonError !== 0) {
            $message .= sprintf(' (JSON Error: %s)', self::jsonErrorText($jsonError));
        }

        return self::withContext($message, [
            'operation_type' => 'json_masking',
            'json_preview' => self::describeValue($jsonString),
            'json_length' => strlen($jsonString),
            'reason' => $reason,
            'json_error' => $jsonError,
            'json_error_message' => $jsonError !== 0 ? self::jsonErrorText($jsonError) : null,
        ], 0, $previous);
    }

    /**
     * Get the text for a JSON error code.
     *
     * json_last_error_msg() describes the latest JSON call in the process. By the time an exception
     * is created, that is often a different one, and the text was "No error".
     */
    private static function jsonErrorText(int $code): string
    {
        return match ($code) {
            JSON_ERROR_DEPTH => 'Maximum stack depth exceeded',
            JSON_ERROR_STATE_MISMATCH => 'State mismatch (invalid or malformed JSON)',
            JSON_ERROR_CTRL_CHAR => 'Control character error, possibly incorrectly encoded',
            JSON_ERROR_SYNTAX => 'Syntax error',
            JSON_ERROR_UTF8 => 'Malformed UTF-8 characters, possibly incorrectly encoded',
            JSON_ERROR_RECURSION => 'Recursion detected',
            JSON_ERROR_INF_OR_NAN => 'Inf and NaN cannot be JSON encoded',
            JSON_ERROR_UNSUPPORTED_TYPE => 'Type is not supported',
            JSON_ERROR_INVALID_PROPERTY_NAME => 'The decoded property name is invalid',
            JSON_ERROR_UTF16 => 'Single unpaired high surrogate in Unicode escape',
            default => sprintf('Unknown error %d', $code),
        };
    }
}

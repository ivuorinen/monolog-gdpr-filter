<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\ArrayAccessor\DotArrayAccessor;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Throwable;

/**
 * Handles context field processing operations for GDPR masking.
 *
 * This class extracts field-level masking logic from GdprProcessor
 * to reduce the main class's method count and improve separation of concerns.
 *
 * @internal This class is for internal use within the GDPR processor
 */
class ContextProcessor
{
    /**
     * @param array<string,FieldMaskConfig|string> $fieldPaths Dot-notation path => FieldMaskConfig
     * @param array<string,callable(mixed):string> $customCallbacks Dot-notation path => callback
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger callback
     * @param \Closure(string):string $regexProcessor Masks a string with the patterns
     */
    public function __construct(
        private readonly array $fieldPaths,
        private readonly array $customCallbacks,
        private $auditLogger,
        private readonly \Closure $regexProcessor
    ) {
    }

    /**
     * Mask field paths in the context using the configured field masks.
     *
     * @param DotArrayAccessor $accessor
     * @return array<string, non-empty-list<non-empty-list<string>>> Path => the places it led to
     */
    public function maskFieldPaths(DotArrayAccessor $accessor): array
    {
        $processedFields = [];
        foreach ($this->fieldPaths as $path => $config) {
            foreach ($accessor->locate($path) as $keys) {
                $this->maskField($accessor, $path, $keys, $config);
                $processedFields[$path][] = $keys;
            }
        }

        return $processedFields;
    }

    /**
     * Apply a field rule to one place. Null is a result like any other and blanks the field.
     *
     * @param non-empty-list<string> $keys
     */
    private function maskField(
        DotArrayAccessor $accessor,
        string $path,
        array $keys,
        FieldMaskConfig|string $config
    ): void {
        $value = $accessor->read($keys);
        $action = $this->maskValue($path, $value, $config);

        if ($action['remove']) {
            $accessor->remove($keys);
            $this->logAudit($path, $value, null);
        } elseif ($action['masked'] !== $value) {
            $accessor->replace($keys, $action['masked']);
            $this->logAudit($path, $value, $this->auditText($action['masked']));
        }
    }

    /**
     * Process custom callbacks on context fields.
     *
     * @param DotArrayAccessor $accessor
     * @param array<string, mixed> $alreadyProcessed The result of maskFieldPaths(), which runs the
     *                                               callback itself for any path configured in
     *                                               both places.
     * @return array<string, non-empty-list<non-empty-list<string>>> Path => the places it led to
     */
    public function processCustomCallbacks(
        DotArrayAccessor $accessor,
        array $alreadyProcessed = []
    ): array {
        $processedFields = [];
        foreach ($this->customCallbacks as $path => $callback) {
            if (array_key_exists($path, $alreadyProcessed)) {
                continue;
            }

            foreach ($accessor->locate($path) as $keys) {
                $this->runCallback($accessor, $path, $keys, $callback);
                $processedFields[$path][] = $keys;
            }
        }

        return $processedFields;
    }

    /**
     * Run a callback for one place.
     *
     * A callback that fails must not stop the others. The field was meant to be masked, and the
     * patterns skip processed fields, so the value must not stay as it is.
     *
     * @param non-empty-list<string> $keys
     * @param callable(mixed): mixed $callback
     */
    private function runCallback(
        DotArrayAccessor $accessor,
        string $path,
        array $keys,
        callable $callback
    ): void {
        $value = $accessor->read($keys);

        try {
            $masked = $callback($value);
        } catch (Throwable $e) {
            $sanitized = SecuritySanitizer::sanitizeErrorMessage($e->getMessage());
            $accessor->replace($keys, Mask::MASK_REDACTED);
            $this->logAudit($path . '_callback_error', $value, 'Callback failed: ' . $sanitized);

            return;
        }

        if ($masked !== $value) {
            $accessor->replace($keys, $masked);
            $this->logAudit($path, $value, $this->auditText($masked));
        }
    }

    /**
     * Mask a single value according to config or callback.
     * Returns an array: ['masked' => value|null, 'remove' => bool]
     *
     * @psalm-return array{masked: null|string, remove: bool}
     * @psalm-param mixed $value
     *
     * @return (bool|null|string)[]
     */
    public function maskValue(
        string $path,
        mixed $value,
        FieldMaskConfig|string|null $config
    ): array {
        $result = ['masked' => null, 'remove' => false];
        if (array_key_exists($path, $this->customCallbacks)) {
            $callback = $this->customCallbacks[$path];

            try {
                $result['masked'] = $callback($value);
            } catch (Throwable $e) {
                // A throwing callback must not abort logging; mirror processCustomCallbacks.
                $sanitized = SecuritySanitizer::sanitizeErrorMessage($e->getMessage());
                $this->logAudit(
                    $path . '_callback_error',
                    $value,
                    'Callback failed: ' . $sanitized
                );
                $result['masked'] = $this->replacementFor($config) ?? Mask::MASK_REDACTED;
            }

            return $result;
        }

        if ($config instanceof FieldMaskConfig) {
            switch ($config->type) {
                case FieldMaskConfig::MASK_REGEX:
                    $result['masked'] = $this->applyRegexMask($path, $config, $value);
                    break;
                case FieldMaskConfig::REMOVE:
                    $result['masked'] = null;
                    $result['remove'] = true;
                    break;
                case FieldMaskConfig::REPLACE:
                    // The constructor accepts a rule without a replacement. Returning null here
                    // would leave the value unmasked while the path counts as processed.
                    $result['masked'] = $config->replacement ?? Mask::MASK_MASKED;
                    break;
                default:
                    // Return the type as string for unknown types
                    $result['masked'] = $config->type;
                    break;
            }
        } else {
            // Backward compatibility: treat string as replacement
            $result['masked'] = $config;
        }

        return $result;
    }

    /**
     * Get the fixed replacement of a field rule, if it has one.
     */
    private function replacementFor(FieldMaskConfig|string|null $config): ?string
    {
        if ($config instanceof FieldMaskConfig) {
            return $config->type === FieldMaskConfig::REPLACE ? $config->replacement : null;
        }

        return $config;
    }

    /**
     * Apply a MASK_REGEX config to a value.
     *
     * Honours a per-field pattern supplied via FieldMaskConfig::regexMask(); without
     * that the field would silently fall back to the processor-wide patterns and the
     * caller's custom pattern would be ignored. Arrays and objects are JSON-encoded
     * rather than cast, since (string) on an array yields the literal "Array".
     */
    private function applyRegexMask(string $path, FieldMaskConfig $config, mixed $value): string
    {
        $subject = match (true) {
            is_string($value) => $value,
            is_array($value), is_object($value) => $this->encodeForMasking($value),
            default => (string) $value,
        };

        $pattern = $config->getRegexPattern();
        if ($pattern === null || $pattern === '') {
            return ($this->regexProcessor)($subject);
        }

        $replacement = $config->getReplacement() ?? Mask::MASK_MASKED;
        $masked = preg_replace($pattern, $replacement, $subject);

        if ($masked === null) {
            // PCRE failed (bad UTF-8, backtrack limit, ...). This field was explicitly
            // configured for masking, so returning $subject would emit the raw value.
            // Fail closed by redacting it wholesale, and record why.
            $this->logAudit(
                $path . '_regex_mask_error',
                $value,
                'Masking failed, value redacted: ' . preg_last_error_msg()
            );

            return $replacement;
        }

        return $masked;
    }

    /**
     * JSON-encode a structured value so a regex can be applied to it.
     *
     * Returns an empty string when encoding fails (e.g. a resource or malformed UTF-8),
     * so the caller masks an empty value rather than leaking the original.
     */
    private function encodeForMasking(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * Write the result of a callback as text. Callbacks should return a string, but not all do.
     */
    private function auditText(mixed $masked): ?string
    {
        return $masked === null || is_string($masked) ? $masked : $this->encodeForMasking($masked);
    }

    /**
     * Audit logger helper.
     *
     * @param string      $path     Dot-notation path of the field
     * @param mixed       $original Original value before masking
     * @param null|string $masked   Masked value after processing, or null if removed
     */
    public function logAudit(string $path, mixed $original, string|null $masked): void
    {
        if (is_callable($this->auditLogger) && $original !== $masked) {
            // Only log if the value was actually changed
            call_user_func($this->auditLogger, $path, $original, $masked);
        }
    }
}

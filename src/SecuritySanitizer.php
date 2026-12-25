<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;

/**
 * Sanitizes error messages to prevent information disclosure.
 *
 * This class removes sensitive information from error messages
 * before they are logged to prevent security vulnerabilities.
 */
final class SecuritySanitizer
{
    /**
     * Regex for names of keys that are secret. The word "key" alone is too common to be masked.
     *
     * @internal
     */
    public const string KEY_NAMES = '(?:private|access|auth|encryption)[_-]?key';

    /**
     * Sanitize error messages to prevent information disclosure.
     *
     * @param string $message The original error message
     * @return string The sanitized error message
     */
    public static function sanitizeErrorMessage(string $message): string
    {
        // List of sensitive patterns to remove or mask
        $sensitivePatterns = [
            // Database credentials
            self::credentialPattern('password', '\S+') => 'password=***',
            self::credentialPattern('pwd', '\S+') => 'pwd=***',
            '/pass=\S+/i' => 'pass=***',

            // Database hosts and connection strings
            '/host=[\w\.-]+/i' => 'host=***',
            '/server=[\w\.-]+/i' => 'server=***',
            '/hostname=[\w\.-]+/i' => 'hostname=***',

            // User credentials
            '/user=\S+/i' => 'user=***',
            '/username=\S+/i' => 'username=***',
            '/uid=\S+/i' => 'uid=***',

            // API keys and tokens
            '/api[_-]?key[=:]\s*\S+/i' => 'api_key=***',
            '/token[=:]\s*\S+/i' => 'token=***',
            '/bearer\s+\S+/i' => 'bearer ***',
            '/sk_\w+/i' => 'sk_***',
            '/pk_\w+/i' => 'pk_***',

            // File paths (potential information disclosure)
            '/\/[\w\/\.-]*\/(config|secret|private|key)[\w\/\.-]*/i' => '/***/$1/***',
            '/[a-zA-Z]:\\\\[\w\\\\.-]*\\\\(config|secret|private|key)[\w\\\\.-]*/i' =>
                'C:\\***\\$1\\***',

            // Connection strings
            '/redis:\/\/[^@]*@[\w\.-]+:\d+/i' => 'redis://***:***@***:***',
            '/mysql:\/\/[^@]*@[\w\.-]+:\d+/i' => 'mysql://***:***@***:***',
            '/postgresql:\/\/[^@]*@[\w\.-]+:\d+/i' => 'postgresql://***:***@***:***',

            // JWT secrets and other secrets (enhanced to catch more patterns)
            '/secret[_-]?key[=:\s]+\S+/i' => 'secret_key=***',
            self::credentialPattern('secret[_-]?key', '\S+') => 'secret_key=***',
            self::credentialPattern('secret', '\S+') => 'secret=***',
            self::credentialPattern(self::KEY_NAMES, '\S+') => 'key=***',
            '/jwt[_-]?secret[=:\s]+\S+/i' => 'jwt_secret=***',
            '/\bsuper_secret_\w+/i' => Mask::MASK_SECRET,

            // Generic secret-like patterns (alphanumeric keys that look sensitive)
            '/\b[a-z_]*secret[a-z_]*[=:\s]+[\w\d_-]{10,}/i' => 'secret=***',
            '/\b[a-z_]*key[a-z_]*[=:\s]+[\w\d_-]{10,}/i' => 'key=***',

            // IP addresses in internal ranges (10.x.x.x, 172.16-31.x.x, 192.168.x.x)
            '/\b(?:10\.\d{1,3}\.\d{1,3}\.\d{1,3}|'
                . '172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3}|'
                . '192\.168\.\d{1,3}\.\d{1,3})\b/' => '***.***.***',
        ];

        $sanitized = self::scrubOrRedact($sensitivePatterns, $message);

        // Truncate very long messages to prevent log flooding
        if (strlen($sanitized) > 500) {
            return substr($sanitized, 0, 500) . '... (truncated for security)';
        }

        return $sanitized;
    }

    /**
     * Build a pattern that finds a named credential in the usual notations.
     *
     * Covers key=value, key: value, JSON, var_export() output and URL encoding. A quote after the
     * key used to hide the value, as in {"password":"hunter2"}.
     *
     * Text that follows a closing quote without a space belongs to the value. In SQL and CSV a
     * doubled quote looks like an empty string, and the secret would stay behind it.
     *
     * @internal
     * @param string $key Regex for the name of the credential
     * @param string $bareValue Regex for a value without quotes
     * @return non-empty-string
     */
    public static function credentialPattern(string $key, string $bareValue = '[^\s,;]+'): string
    {
        return '/' . $key . '(?:\\\\?["\'])?\s*(?:=>|[=:]|%3[AD])\s*'
            . '(?:(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\')++(?:' . $bareValue . ')?|'
            . $bareValue . ')/is';
    }

    /**
     * Apply every scrubbing pattern to a subject, failing closed on PCRE errors.
     *
     * A PCRE failure means the subject was NOT scrubbed. Returning the
     * partially-sanitised text would emit exactly what the failing pattern exists to
     * remove, so the whole subject is dropped instead.
     *
     * Shared by ErrorContext::sanitizeMessage() so the two cannot drift apart.
     *
     * @param array<non-empty-string, string> $patterns Pattern => replacement.
     */
    public static function scrubOrRedact(array $patterns, string $subject): string
    {
        $sanitized = $subject;

        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $sanitized);

            if ($result === null) {
                return Mask::MASK_REDACTED . ' (sanitization failed: '
                    . preg_last_error_msg() . ')';
            }

            $sanitized = $result;
        }

        return $sanitized;
    }

    /**
     * Prevent instantiation.
     */
    private function __construct()
    {}
}

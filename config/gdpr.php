<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Auto Registration
    |--------------------------------------------------------------------------
    |
    | Whether to automatically register the GDPR processor with Laravel's
    | logging system. If false, you'll need to manually register it.
    |
    */
    'auto_register' => filter_var(env('GDPR_AUTO_REGISTER', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Logging Channels
    |--------------------------------------------------------------------------
    |
    | Which logging channels should have GDPR processing applied.
    | Only used when auto_register is true.
    |
    */
    'channels' => [
        'single',
        'daily',
        'stack',
        // Add other channels as needed
    ],

    /*
    |--------------------------------------------------------------------------
    | GDPR Patterns
    |--------------------------------------------------------------------------
    |
    | Regex patterns for detecting and masking sensitive data.
    | Leave empty to use the default patterns, or add your own.
    |
    */
    'patterns' => [
        // Uncomment and customize as needed:
        // '/\bcustom-pattern\b/' => '***CUSTOM***',
    ],

    /*
    |--------------------------------------------------------------------------
    | Field Paths
    |--------------------------------------------------------------------------
    |
    | Dot-notation paths for field-specific masking/removal/replacement.
    | More efficient than regex patterns for known field locations.
    |
    */
    'field_paths' => [
        // Examples:
        // 'user.email' => \Ivuorinen\MonologGdprFilter\FieldMaskConfig::useProcessorPatterns(),
        // 'user.ssn' => \Ivuorinen\MonologGdprFilter\FieldMaskConfig::remove(),
        // 'payment.card' => \Ivuorinen\MonologGdprFilter\FieldMaskConfig::replace('[CARD]'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Callbacks
    |--------------------------------------------------------------------------
    |
    | Custom masking functions for specific field paths.
    | Most flexible but slowest option.
    |
    | Use a static method, not a closure: "php artisan config:cache" cannot
    | store closures and fails when this file contains one.
    |
    */
    'custom_callbacks' => [
        // Examples:
        // 'user.name' => [\App\Logging\Masks::class, 'name'],
        // 'metadata.ip' => [\App\Logging\Masks::class, 'ip'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Recursion Depth Limit
    |--------------------------------------------------------------------------
    |
    | Maximum depth for recursive processing of nested arrays.
    | Prevents stack overflow on deeply nested data structures.
    |
    */
    'max_depth' => max(1, min(1000, (int) env('GDPR_MAX_DEPTH', 100))),

    /*
    |--------------------------------------------------------------------------
    | Audit Logging
    |--------------------------------------------------------------------------
    |
    | Configuration for audit logging of GDPR processing actions.
    | Useful for compliance tracking and debugging.
    |
    */
    'audit_logging' => [
        'enabled' => filter_var(env('GDPR_AUDIT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'channel' => trim((string) env('GDPR_AUDIT_CHANNEL', 'gdpr-audit')) ?: 'gdpr-audit',
    ],

    /*
    |--------------------------------------------------------------------------
    | Error Response Logging
    |--------------------------------------------------------------------------
    |
    | Whether GdprLogMiddleware also logs the body of responses with a status
    | of 400 or higher. The body is masked before it is written.
    |
    */
    'log_error_responses' => filter_var(
        env('GDPR_LOG_ERROR_RESPONSES', false),
        FILTER_VALIDATE_BOOLEAN
    ),
];

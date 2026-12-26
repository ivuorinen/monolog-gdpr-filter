# Monolog GDPR Filter

A PHP library providing a Monolog processor for GDPR compliance.
Mask, remove, or replace sensitive data in logs using regex patterns, field-level configuration,
custom callbacks, and advanced features like streaming, rate limiting, and generalization.

> **Version:** this document describes the `main` branch. The release 1.0.0 contains only a small part
> of it and has leaks that are fixed on `main`. See [CHANGELOG.md](CHANGELOG.md).

## Features

### Core Masking

- **Regex-based masking** for patterns like SSNs, credit cards, emails, IPs, and more
- **Field-level masking** using dot-notation paths with flexible configuration
- **Custom callbacks** for advanced per-field masking logic
- **Data type masking** to mask values based on their PHP type
- **Serialized data support** for JSON, print_r, var_export, and serialize formats

### Enterprise Features

- **Fluent builder API** for readable processor configuration
- **Streaming processor** for memory-efficient large file processing
- **Rate-limited audit logging** to prevent log flooding
- **Plugin system** for extensible pre/post-processing hooks
- **Generalization** of ages, dates, numbers and locations in data sets
- **Conditional masking** based on log level, channel, or context

### Framework Integration

- **Monolog 3.x compatible** with ProcessorInterface implementation
- **Laravel integration** with service provider, middleware, and console commands
- **Audit logging** for compliance tracking and debugging

## Requirements

- PHP 8.4 or higher
- Monolog 3.x

## Installation

```bash
composer require ivuorinen/monolog-gdpr-filter
```

## Quick Start

```php
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

// Create processor with default GDPR patterns
$processor = new GdprProcessor(
    patterns: GdprProcessor::getDefaultPatterns(),
    fieldPaths: [
        'user.email' => FieldMaskConfig::remove(),
        'user.ssn' => FieldMaskConfig::replace('[REDACTED]'),
    ]
);

// Integrate with Monolog
$logger = new Logger('app');
$logger->pushHandler(new StreamHandler('app.log', Level::Warning));
$logger->pushProcessor($processor);

// Sensitive data is automatically masked
$logger->warning('User login', [
    'user' => [
        'email' => 'john@example.com',  // Will be removed
        'ssn' => '123-45-6789',         // Will be replaced with [REDACTED]
    ]
]);
```

## Core Concepts

### What Is Masked

The processor masks the message, the context and the `extra` data of a record.

| Data                               | Behaviour                                                                |
|------------------------------------|--------------------------------------------------------------------------|
| Strings, also inside nested arrays | All patterns apply                                                       |
| JSON inside a message              | Decoded, masked, encoded again; left as written when nothing is masked   |
| Exceptions                         | Replaced by a copy of the same class with a masked message, no arguments |
| Other objects                      | Masked in the form in which Monolog writes them; see the note below      |
| Dates and enums                    | Not changed                                                              |
| Integers, floats and booleans      | Not checked against patterns; use a field path, callback or type mask    |
| Array keys                         | Not masked; do not use personal data as a key                            |
| Data nested deeper than `maxDepth` | Replaced with `***REDACTED***`, because it was not checked               |
| A value that a pattern fails on    | Replaced with `***REDACTED***`, for example at the PCRE backtrack limit  |
| A field whose callback throws      | Replaced with the value of its replace rule, or with `***REDACTED***`    |

An object without anything to mask is passed on as it is, and Monolog reads it again when it writes the
record. `FingersCrossedHandler` and `BufferHandler` write later. If the object has other content by then,
personal data in it is **not** masked. Log `$user->toArray()` or single values with these handlers, and
for objects that return something else each time they are read.

Monolog runs the processor that was added last first. Add this processor **before** processors that
add data, such as `WebProcessor`, so that it runs after them:

```php
$logger->pushProcessor($gdprProcessor);
$logger->pushProcessor(new WebProcessor()); // Runs first, so its data is masked
```

### Regex Patterns

Define regex patterns to mask sensitive data in log messages and context values:

```php
$patterns = [
    '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => '***EMAIL***',
    '/\b\d{3}-\d{2}-\d{4}\b/' => '***SSN***',
    '/\b\d{4}[\s-]?\d{4}[\s-]?\d{4}[\s-]?\d{4}\b/' => '***CARD***',
];

$processor = new GdprProcessor(patterns: $patterns);
```

Use `GdprProcessor::getDefaultPatterns()` for a set of pre-configured patterns. The
[reference](#default-patterns-reference) lists what they detect and what they do not.

### Field Path Masking (FieldMaskConfig)

Configure masking for specific fields using dot-notation paths:

```php
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

$fieldPaths = [
    // Remove field entirely from logs
    'user.password' => FieldMaskConfig::remove(),

    // Replace with static value
    'payment.card_number' => FieldMaskConfig::replace('[CARD]'),

    // Apply processor's regex patterns to this field
    'user.bio' => FieldMaskConfig::useProcessorPatterns(),

    // Apply custom regex pattern
    'user.phone' => FieldMaskConfig::regexMask('/\d{3}-\d{4}/', '***-****'),
];
```

A field with its own `regexMask()` rule or callback does **not** get the patterns of the processor any
more. In the example above, an email address in `user.phone` stays readable. Use a rule of your own
only when it covers everything that the field can contain.

### Custom Callbacks

Provide custom masking functions for complex scenarios:

```php
$customCallbacks = [
    'user.name' => fn($value) => strtoupper(substr($value, 0, 1)) . '***',
    'user.id' => fn($value) => hash('sha256', (string) $value),
];

$processor = new GdprProcessor(
    patterns: [],
    fieldPaths: [],
    customCallbacks: $customCallbacks
);
```

## Basic Usage

### Direct GdprProcessor Usage

```php
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

$processor = new GdprProcessor(
    patterns: GdprProcessor::getDefaultPatterns(),
    fieldPaths: [
        'user.ssn' => FieldMaskConfig::remove(),
        'payment.card' => FieldMaskConfig::replace('[REDACTED]'),
        'contact.email' => FieldMaskConfig::useProcessorPatterns(),
    ],
    customCallbacks: [
        'user.name' => fn($v) => strtoupper($v),
    ],
    auditLogger: function($path, $original, $masked) {
        // Log masking operations for compliance
        error_log("Masked: $path");
    },
    maxDepth: 100,
);
```

### Using GdprProcessorBuilder (Recommended)

The builder provides a fluent, readable API:

```php
use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

$processor = GdprProcessorBuilder::create()
    ->withDefaultPatterns()
    ->addPattern('/custom-secret-\w+/', '[SECRET]')
    ->addFieldPath('user.email', FieldMaskConfig::remove())
    ->addFieldPath('user.ssn', FieldMaskConfig::replace('[SSN]'))
    ->addCallback('user.id', fn($v) => hash('sha256', (string) $v))
    ->withMaxDepth(50)
    ->withAuditLogger(function($path, $original, $masked) {
        // Audit logging
    })
    ->build();
```

## Advanced Features

### Conditional Masking

Apply masking only when specific conditions are met:

```php
use Ivuorinen\MonologGdprFilter\ConditionalRuleFactory;
use Monolog\Level;

$processor = new GdprProcessor(
    patterns: GdprProcessor::getDefaultPatterns(),
    conditionalRules: [
        // Only mask error-level logs
        // (Level::Error, 'error' and 400 are all accepted)
        'error_only' => ConditionalRuleFactory::createLevelBasedRule([Level::Error]),

        // Only mask specific channels
        'app_channel' => ConditionalRuleFactory::createChannelBasedRule(['app', 'security']),

        // Custom condition
        'has_user' => fn($record) => isset($record->context['user']),
    ]
);
```

**All** rules must be true. If one of them is false, the record is written without any masking. The
example above masks only errors in the channels `app` and `security` that have a `user`.

### Data Type Masking

Mask values based on their PHP type:

```php
use Ivuorinen\MonologGdprFilter\MaskConstants;

$processor = new GdprProcessor(
    patterns: [],
    dataTypeMasks: [
        'integer' => MaskConstants::MASK_INT,
        'double' => MaskConstants::MASK_FLOAT,
        'boolean' => MaskConstants::MASK_BOOL,
    ]
);
```

A field path or callback decides about its own field, so type masks do not apply to that field.

### Rate-Limited Audit Logging

Prevent audit log flooding in high-volume applications:

```php
use Ivuorinen\MonologGdprFilter\RateLimitedAuditLogger;

$baseLogger = function($path, $original, $masked) {
    // Your audit logging logic
};

// Create rate-limited wrapper (100 logs per minute)
$rateLimitedLogger = new RateLimitedAuditLogger($baseLogger, 100, 60);

$processor = new GdprProcessor(
    patterns: GdprProcessor::getDefaultPatterns(),
    auditLogger: $rateLimitedLogger
);

// Available rate limit profiles via factory
$strictLogger = RateLimitedAuditLogger::create($baseLogger, 'strict');   // 50/min
$defaultLogger = RateLimitedAuditLogger::create($baseLogger, 'default'); // 100/min
$relaxedLogger = RateLimitedAuditLogger::create($baseLogger, 'relaxed'); // 200/min
```

Each logger counts for itself, in the memory of the PHP process. Entries above the limit are dropped,
so do not use a limit where every entry is needed as evidence.

### Streaming Large Files

Process large log files with memory-efficient streaming:

```php
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\Streaming\StreamingProcessor;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;

$orchestrator = new MaskingOrchestrator(DefaultPatterns::get());
$streaming = new StreamingProcessor($orchestrator, chunkSize: 1000);

// Read the file line by line
$lineParser = fn(string $line) => ['message' => $line, 'context' => []];
$records = $streaming->processFile('large-app.log', $lineParser);

foreach ($records as $maskedRecord) {
    echo $maskedRecord['message'], "\n";
}
```

`processToFile()` masks records and writes them to a file. It takes records that are not masked yet:

```php
$lines = (function (string $path): Generator {
    foreach (new SplFileObject($path) as $line) {
        // The file object returns an empty string after the last line break
        if ($line !== '') {
            yield ['message' => rtrim((string) $line, "\r\n"), 'context' => []];
        }
    }
})('large-app.log');

$count = $streaming->processToFile($lines, 'masked-output.log', fn(array $record) => $record['message']);
```

An output file with content is overwritten only after all records have been processed, so the input
and the output may be the same file. Other fields of a record, such as `extra`, are masked and kept.
Field paths and callbacks apply to them too: a rule for `password` covers the context, `extra` and the
record itself.

## Laravel Integration

### Service Provider

The package contains a service provider for Laravel 12 and 13. Laravel finds it by itself. It
registers the processor, the `Gdpr` facade and the console commands, but it does not mask any channel
until you turn that on:

```bash
php artisan vendor:publish --tag=gdpr-config
```

```dotenv
GDPR_AUTO_REGISTER=true
```

List **every** channel that receives personal data in `config/gdpr.php`. Channels that are not in the
list are not masked:

```php
'channels' => ['single', 'daily', 'stack', 'slack'],
```

An empty `patterns` array means the default patterns. Fields and callbacks are configured in the same
file. If your application turns package discovery off, add
`Ivuorinen\MonologGdprFilter\Laravel\GdprServiceProvider::class` to `bootstrap/providers.php`.

### Tap Class

A tap class is the alternative to the service provider. Use one of the two, not both.

```php
// app/Logging/GdprTap.php
namespace App\Logging;

use Illuminate\Log\Logger; // Not Monolog\Logger: Laravel passes its own class
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

class GdprTap
{
    public function __invoke(Logger $logger): void
    {
        $processor = new GdprProcessor(
            patterns: GdprProcessor::getDefaultPatterns(),
            fieldPaths: [
                'user.email' => FieldMaskConfig::remove(),
                'payment.card' => FieldMaskConfig::replace('[CARD]'),
            ]
        );

        $logger->pushProcessor($processor);
    }
}
```

Reference in `config/logging.php`:

```php
'channels' => [
    'single' => [
        'driver' => 'single',
        'path' => storage_path('logs/laravel.log'),
        'level' => 'debug',
        'tap' => [App\Logging\GdprTap::class],
    ],
],
```

If a tap class throws, Laravel writes to its emergency log instead, which is not masked. Check the
output of each channel after you add one.

### Console Commands

The library provides Artisan commands for testing and debugging:

```bash
# Test a pattern against sample data
php artisan gdpr:test-pattern '/\b\d{3}-\d{2}-\d{4}\b/' '***SSN***' 'SSN: 123-45-6789'

# Debug current GDPR configuration
php artisan gdpr:debug
```

## Plugin System

Extend the processor with custom pre/post-processing hooks:

```php
use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;

class CustomPlugin extends AbstractMaskingPlugin
{
    public function getName(): string
    {
        return 'custom-plugin';
    }

    // Patterns and field paths of a plugin are added to those of the builder
    public function getPatterns(): array
    {
        return ['/CUST-\d+/' => '[CUSTOMER]'];
    }

    // Runs before masking
    public function preProcessMessage(string $message): string
    {
        return trim($message);
    }
}

$processor = GdprProcessorBuilder::create()
    ->withDefaultPatterns()
    ->addPlugin(new CustomPlugin(priority: 10)) // Lower = earlier execution
    ->buildWithPlugins();
```

Use `buildWithPlugins()`, not `build()`. `build()` uses the patterns and field paths of a plugin, but it
cannot run the hooks. See the [plugin guide](docs/plugin-development.md).

## Default Patterns Reference

`GdprProcessor::getDefaultPatterns()` detects:

| Category      | What is detected                                                                         |
|---------------|------------------------------------------------------------------------------------------|
| Personal IDs  | Finnish HETU, US SSN with hyphens, UK National Insurance, Canadian SIN in groups         |
| Passports     | `A` followed by 6 digits only                                                            |
| Financial     | Credit cards (Visa, Mastercard, Amex, Diners, 16 digits), IBAN of the registry countries |
| Bank accounts | UK sort code + account, Canadian transit + account                                       |
| Contact       | Email addresses, also with `%40`; phone numbers with `+` or `%2B` and country code       |
| Technical     | IPv4, IPv6, MAC addresses, Bearer tokens, `sk_live_`/`sk_test_` keys                     |
| API keys      | A whole value of 20 or more letters, digits, `-` and `_`                                 |
| Health        | US Medicare in the form 3-2-4, European Health Insurance Card (EHIC) in groups           |
| Dates         | `YYYY-MM-DD` and `DD/MM/YYYY` from 1900 to 2099, also with the time 00:00:00             |
| Vehicles      | 2-3 letters with 3-4 digits, in both orders                                              |

They do **not** detect names, postal addresses, phone numbers without a country code, or national
identifiers that are not in the table. Use field paths for those.

Every date in these forms is masked, birth date or not. A timestamp with another time, such as
`1980-05-12T14:30:00Z`, stays readable. Use a field path for birth dates that are stored with a time.

Patterns are boundary-anchored, so they match a sensitive value whether it is the whole
field value or embedded in a longer log message. For most of them, a letter or a digit directly next
to the value prevents the match, and an underscore does not. The one exception is the generic
API-key heuristic (`[A-Za-z0-9\-_]{20,}`), which stays whole-value anchored — unanchored
it would match ordinary long words in a message.

Patterns are applied in order, most specific first, so a value is masked under the right
label (a US SSN as `***USSSN***` rather than `***MEDICARE***`). Keep that ordering in
mind when supplying your own patterns.

## Standalone Components

Some subsystems ship as independent building blocks rather than as part of the
`GdprProcessor` pipeline. They are supported and tested, but `GdprProcessor` does not
call them — you wire them up yourself:

| Component                                             | Use it for                                               |
|-------------------------------------------------------|----------------------------------------------------------|
| `Strategies\StrategyManager` + `Strategies\*Strategy` | Path-scoped masking by priority, instead of the pipeline |
| `Streaming\StreamingProcessor`                        | Masking large log files without loading them into memory |
| `SerializedDataProcessor`                             | Masking inside serialized or encoded payloads            |
| `Anonymization\KAnonymizer`                           | Generalizing ages, dates, numbers and places in data     |
| `Audit\StructuredAuditLogger`                         | Passing the operation, duration and error to a logger    |

- `KAnonymizer` does not count groups, so its output is **not** k-anonymous by itself. Check that each
  combination of values occurs at least `k` times before you publish a data set.
- `SerializedDataProcessor` does not mask the text around the serialized data. Pass the message
  through `GdprProcessor` as well.
- `StructuredAuditLogger` passes a context array to your callback as a fourth argument.
- `CallbackMaskingStrategy::hash()` accepts a secret `key`. Without one, anybody can hash all possible
  identity codes and compare the results.

`GdprProcessor` and `StrategyManager` give the same output for strings, which
`tests/RegressionTests/MaskingPathParityTest.php` checks. They differ for numbers: the strategies also
apply patterns to integers and floats, while the processor needs a field path, callback or type mask.

## Performance Considerations

### Pattern Optimization

Order patterns from most specific to most general:

```php
// Recommended: specific patterns first
$patterns = [
    '/\b\d{3}-\d{2}-\d{4}\b/' => '***SSN***',     // Specific format
    '/\b\d+\b/' => '***NUMBER***',                // Generic fallback
];
```

### Memory-Efficient Processing

For large datasets:

- Use `StreamingProcessor` for file-based processing
- Keep `maxDepth` above the depth of your data; anything deeper is replaced with `***REDACTED***`
- Use rate-limited audit logging to prevent memory growth

### Pattern Caching

Each new processor validates its patterns again, and PHP caches the compiled patterns. Create the
processor once and reuse it.

## Troubleshooting

### Pattern Not Matching

```php
// Test pattern in isolation
$pattern = '/your-pattern/';
if (preg_match($pattern, $testString)) {
    echo 'Pattern matches';
}

// Validate pattern safety
try {
    GdprProcessor::validatePatternsArray([
        '/your-pattern/' => '***MASKED***'
    ]);
} catch (PatternValidationException $e) {
    echo 'Invalid pattern: ' . $e->getMessage();
}
```

### Performance Issues

- Reduce pattern count to essential patterns only
- Use field-specific masking instead of broad regex patterns
- Profile with audit logging to identify slow operations

### Audit Logger Issues

The audit logger receives an entry for field paths, callbacks, data type masks, JSON inside messages and
errors. It does **not** receive an entry when a pattern masks a plain string, because that happens for
most records. An exception from the audit logger does not stop masking. Its class name is written with
`error_log()`.

```php
// Safe audit logging (never log original sensitive data)
$auditLogger = function($path, $original, $masked) {
    error_log(sprintf(
        'GDPR Audit: %s - type=%s, masked=%s',
        $path,
        gettype($original),
        $original !== $masked ? 'yes' : 'no'
    ));
};
```

## Testing and Quality

```bash
# Run tests
composer test

# Run tests with coverage report
composer test:coverage

# Run all linters
composer lint

# Auto-fix code style issues
composer lint:fix
```

## Security

- All patterns are validated for safety before use to prevent regex injection attacks
- The library includes ReDoS (Regular Expression Denial of Service) protection
- Known dangerous patterns, such as `/(a+)+$/`, are rejected or reported with a deprecation notice

For security vulnerabilities, please see [SECURITY.md](SECURITY.md) for responsible disclosure guidelines.

## Legal Disclaimer

This library helps mask and filter sensitive data for GDPR compliance, but it is your responsibility
to ensure your application fully complies with all applicable legal requirements.
This tool is provided as-is without warranty.
Review your logging and data handling policies regularly with legal counsel.

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) for development setup and guidelines.

## License

This project is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.

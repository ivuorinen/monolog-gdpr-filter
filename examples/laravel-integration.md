# Laravel Integration Examples

This document provides comprehensive examples for integrating the Monolog GDPR Filter with Laravel applications.

## Installation and Setup

### 1. Install the Package

```bash
composer require ivuorinen/monolog-gdpr-filter
```

### 2. Service Provider and Facade

Laravel finds the service provider and the `Gdpr` facade by itself. If your application turns package
discovery off, add the provider to `bootstrap/providers.php`:

```php
return [
    // Other providers...
    Ivuorinen\MonologGdprFilter\Laravel\GdprServiceProvider::class,
];
```

### 3. Publish the Configuration

```bash
php artisan vendor:publish --tag=gdpr-config
```

No channel is masked until `auto_register` is true. Set `GDPR_AUTO_REGISTER=true` in `.env` and list
**every** channel that receives personal data under `channels`.

## Configuration Examples

### Basic Configuration (`config/gdpr.php`)

```php
<?php

use App\Logging\Masks;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;

return [
    'auto_register' => env('GDPR_AUTO_REGISTER', false),
    'channels' => ['single', 'daily', 'stack'],

    // Empty means the default patterns
    'patterns' => [],

    'field_paths' => [
        'user.email' => FieldMaskConfig::useProcessorPatterns(),
        'user.ssn' => FieldMaskConfig::remove(),
        'payment.card_number' => FieldMaskConfig::replace('[CARD]'),
        'request.password' => FieldMaskConfig::remove(),
    ],

    // Static methods, not closures: "php artisan config:cache" cannot store closures
    'custom_callbacks' => [
        'user.ip' => [Masks::class, 'ip'],
        'user.name' => [Masks::class, 'name'],
    ],

    'max_depth' => 100,

    'audit_logging' => [
        'enabled' => env('GDPR_AUDIT_ENABLED', false),
        'channel' => 'gdpr-audit',
    ],
];
```

```php
<?php
// app/Logging/Masks.php

namespace App\Logging;

final class Masks
{
    // A key is needed: anyone can hash all IPv4 addresses and compare the results
    public static function ip(mixed $value): string
    {
        return 'ip_' . substr(hash_hmac('sha256', (string) $value, (string) config('app.key')), 0, 16);
    }

    public static function name(mixed $value): string
    {
        return mb_substr((string) $value, 0, 1) . '***';
    }
}
```

### Your Own Patterns

Patterns in the configuration **replace** the default patterns. Include the defaults to keep them:

```php
<?php

use Ivuorinen\MonologGdprFilter\DefaultPatterns;

return [
    // ...
    'patterns' => [
        '/\binternal-id-\d+\b/' => '***INTERNAL***',
        '/\bcustomer-\d{6}\b/' => '***CUSTOMER***',
        ...DefaultPatterns::get(),
    ],
];
```

## Usage Examples

### 1. Using the Facade

```php
<?php

use Ivuorinen\MonologGdprFilter\Exceptions\PatternValidationException;
use Ivuorinen\MonologGdprFilter\Laravel\Facades\Gdpr;

// Mask a message directly
$maskedMessage = Gdpr::regExpMessage('Contact john.doe@example.com for details');
// Result: "Contact ***EMAIL*** for details"

// Get default patterns
$patterns = Gdpr::getDefaultPatterns();

// Test pattern validation
try {
    Gdpr::validatePatternsArray(['/\btest\b/' => '***TEST***']);
    echo "Pattern is valid!";
} catch (PatternValidationException $e) {
    echo "Pattern error: " . $e->getMessage();
}
```

### 2. Manual Integration with Specific Channels

```php
<?php

// In a service provider or middleware
use Illuminate\Support\Facades\Log;

$processor = app('gdpr.processor');

// Only for channels that are not listed in config/gdpr.php
Log::channel('api')->pushProcessor($processor);
Log::channel('audit')->pushProcessor($processor);
```

### 3. Custom Logging with GDPR Protection

```php
<?php

use Illuminate\Support\Facades\Log;

class UserService
{
    public function createUser(array $userData)
    {
        // Masked if the channel is listed in config/gdpr.php. Names and addresses match no
        // pattern: add field paths such as 'user_data.name' and 'user_data.password'.
        Log::info('Creating user', [
            'user_data' => $userData, // Contains email, phone, etc.
            'request_ip' => request()->ip(),
            'timestamp' => now(),
        ]);

        // User creation logic...
    }

    public function loginAttempt(string $email, bool $success)
    {
        Log::info('Login attempt', [
            'email' => $email, // Will be masked
            'success' => $success,
            'ip' => request()->ip(), // Will be hashed if configured
            'user_agent' => request()->userAgent(),
        ]);
    }
}
```

## Artisan Commands

### Test Regex Patterns

```bash
# Test a pattern against sample data
php artisan gdpr:test-pattern '/\b\d{3}-\d{2}-\d{4}\b/' '***SSN***' '123-45-6789'

# With validation
php artisan gdpr:test-pattern '/\b\d{16}\b/' '***CARD***' '4111111111111111' --validate
```

### Debug Configuration

```bash
# Show current configuration
php artisan gdpr:debug --show-config

# Show all patterns
php artisan gdpr:debug --show-patterns

# Test with sample data
php artisan gdpr:debug \
  --test-data='{
    "message":"Email: test@example.com", "context":{"user":{"email":"user@example.com"}}
  }'
```

## Middleware Integration

### HTTP Request/Response Logging

Register the middleware in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(\Ivuorinen\MonologGdprFilter\Laravel\Middleware\GdprLogMiddleware::class);
})
```

Or apply it to specific routes:

```php
use Ivuorinen\MonologGdprFilter\Laravel\Middleware\GdprLogMiddleware;

Route::middleware([GdprLogMiddleware::class])->group(function () {
    Route::post('/api/users', [UserController::class, 'store']);
    Route::put('/api/users/{id}', [UserController::class, 'update']);
});
```

The middleware masks its entries itself, whichever channel is used. Extend it if you need other data
in the log. A middleware of your own that logs `$request->headers->all()` or `$request->all()` writes
authorization headers and passwords, because no pattern knows what a password looks like.

## Testing

### Unit Testing with GDPR

```php
<?php

namespace Tests\Unit;

use Tests\TestCase;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Facades\Gdpr;

class GdprTest extends TestCase
{
    public function test_email_masking()
    {
        $result = Gdpr::regExpMessage('Contact john@example.com');
        $this->assertStringContainsString('***EMAIL***', $result);
    }

    public function test_custom_pattern()
    {
        $processor = new GdprProcessor([
            '/\bcustomer-\d+\b/' => '***CUSTOMER***'
        ]);

        $result = $processor->regExpMessage('Order for customer-12345');
        $this->assertEquals('Order for ***CUSTOMER***', $result);
    }
}
```

### Integration Testing

Check what a handler receives. A mocked `Log` facade sees the data before it is masked:

```php
<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

class GdprLoggingTest extends TestCase
{
    public function test_user_creation_is_masked(): void
    {
        $handler = new TestHandler();
        Log::channel('single')->getLogger()->setHandlers([$handler]);

        Log::channel('single')->info('Creating user', ['email' => 'john@example.com']);

        $this->assertSame('***EMAIL***', $handler->getRecords()[0]->context['email']);
    }
}
```

## Performance Considerations

### Optimize for Large Applications

Every pattern runs on every string. Define only the patterns that you need, and avoid broad ones:

```php
<?php

// config/gdpr.php
return [
    'patterns' => [
        '/\b[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}\b/' => '***EMAIL***',
        '/\b\d{3}-\d{2}-\d{4}\b/' => '***SSN***',
    ],
];
```

### Channel-Specific Configuration

```php
<?php

// Apply GDPR only to specific channels
'channels' => [
    'single',    // Local development
    'daily',     // Production file logs
    'database',  // Database logging
    // Channels that are not listed here write unmasked data
],
```

## Troubleshooting

### Common Issues

1. **GDPR not working**: Check if auto_register is true and channels are correctly configured
2. **Performance issues**: Reduce pattern count, use field_paths instead of regex
3. **Over-masking**: Make patterns more specific, put specific patterns first
4. **Large log files**: Use `StreamingProcessor`, which keeps one record in memory at a time

### Debug Steps

```bash
# Check configuration
php artisan gdpr:debug --show-config

# Test patterns
php artisan gdpr:test-pattern '/your-pattern/' '***MASKED***' 'test-string'

# View current patterns
php artisan gdpr:debug --show-patterns
```

## Best Practices

1. **Use field paths over regex** when you know the exact location of sensitive data
2. **Test patterns thoroughly** before deploying to production
3. **Monitor performance** with large datasets
4. **Use audit logging** for compliance requirements
5. **Regularly review patterns** to ensure they're not over-masking
6. **Consider data retention** policies for logged data

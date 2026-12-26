# Performance Tuning Guide

This guide covers optimization strategies for the Monolog GDPR Filter library in high-throughput environments.

## Table of Contents

- [Benchmarking Your Setup](#benchmarking-your-setup)
- [Pattern Optimization](#pattern-optimization)
- [Memory Management](#memory-management)
- [Reuse Processor Instances](#reuse-processor-instances)
- [Rate Limiting](#rate-limiting)
- [Streaming Large Logs](#streaming-large-logs)
- [Production Configuration](#production-configuration)

## Benchmarking Your Setup

Before optimizing, establish baseline metrics:

```php
<?php

use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Monolog\Level;
use Monolog\LogRecord;

$processor = new GdprProcessor(DefaultPatterns::get());

$record = new LogRecord(
    datetime: new DateTimeImmutable(),
    channel: 'app',
    level: Level::Info,
    message: 'User john@example.com logged in from 192.168.1.100',
    context: [
        'user' => ['email' => 'john@example.com', 'ssn' => '123-45-6789'],
        'ip' => '192.168.1.100',
    ]
);

// Benchmark
$iterations = 10000;
$start = microtime(true);

for ($i = 0; $i < $iterations; $i++) {
    $processor($record);
}

$elapsed = microtime(true) - $start;
$perSecond = $iterations / $elapsed;

printf("Processed %d records in %.4f seconds\n", $iterations, $elapsed);
printf("Throughput: %.0f records/second\n", $perSecond);
```

The result depends on the patterns, the size of the records and the machine. Compare your own numbers
before and after a change.

## Pattern Optimization

### 1. Order Patterns from Specific to General

All patterns run on every string, so their order does not change the speed. It does change the result:
a general pattern that runs first takes the match away from a specific one.

```php
<?php

use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;

$patterns = [
    '/\b\d{3}-\d{2}-\d{4}\b/' => MaskConstants::MASK_SSN,  // Specific
    '/\b\d+\b/' => MaskConstants::MASK_GENERIC,           // General
];

$processor = new GdprProcessor($patterns);
```

### 2. Use Specific Patterns Over Generic

Specific patterns are faster than broad ones:

```php
<?php

// Slow: Generic catch-all
$slowPattern = '/\b\d{3}[-.\s]?\d{3}[-.\s]?\d{4}\b/';

// Fast: Specific format
$fastPattern = '/\b\d{3}-\d{3}-\d{4}\b/';
```

### 3. Avoid Catastrophic Backtracking

```php
<?php

// Bad: Potential backtracking issues
$badPattern = '/.*@.*\..*/';

// Good: Bounded repetition
$goodPattern = '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/';
```

### 4. Use Non-Capturing Groups

```php
<?php

// Slower: Capturing groups
$slowPattern = '/(foo|bar|baz)/';

// Faster: Non-capturing groups
$fastPattern = '/(?:foo|bar|baz)/';
```

## Memory Management

### 1. Limit Recursion Depth

```php
<?php

use Ivuorinen\MonologGdprFilter\GdprProcessor;

// Default is 100, reduce for memory-constrained environments
$processor = new GdprProcessor(
    patterns: $patterns,
    maxDepth: 20  // Limit nested array processing
);
```

Data below the limit is replaced with `***REDACTED***`, because nobody has checked it. Choose a limit above
the depth of the data that you want to keep in the log.

### 2. Use Streaming for Large Logs

```php
<?php

use Ivuorinen\MonologGdprFilter\Streaming\StreamingProcessor;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;

$orchestrator = new MaskingOrchestrator($patterns);
$streaming = new StreamingProcessor(
    orchestrator: $orchestrator,
    chunkSize: 500  // One audit entry per 500 records
);

// Process large file with constant memory usage
$lineParser = fn(string $line): array => [
    'message' => $line,
    'context' => [],
];

foreach ($streaming->processFile('/var/log/large.log', $lineParser) as $record) {
    // Handle processed record
}
```

### 3. Disable Audit Logging in High-Volume Scenarios

```php
<?php

use Ivuorinen\MonologGdprFilter\GdprProcessor;

// No audit logger = less memory allocation
$processor = new GdprProcessor(
    patterns: $patterns,
    auditLogger: null
);
```

## Reuse Processor Instances

Each new processor validates its patterns again. PHP itself caches compiled patterns. Create the
processor once and reuse it:

```php
<?php

// Good: Singleton pattern
class ProcessorFactory
{
    private static ?GdprProcessor $instance = null;

    public static function getInstance(): GdprProcessor
    {
        if (self::$instance === null) {
            self::$instance = new GdprProcessor(DefaultPatterns::get());
        }
        return self::$instance;
    }
}
```

## Rate Limiting

### 1. Rate-Limited Audit Logging

Prevent audit log flooding:

```php
<?php

use Ivuorinen\MonologGdprFilter\RateLimitedAuditLogger;

$auditLogger = new RateLimitedAuditLogger(
    auditLogger: fn($path, $original, $masked) => error_log("Masked: $path"),
    maxRequestsPerMinute: 100,  // Max 100 events per minute
    windowSeconds: 60
);
```

### 2. Do Not Sample the Masking

Limit the audit entries, never the masking. A processor that returns some records without processing
them writes personal data to the log.

## Streaming Large Logs

### 1. Chunk Size

`StreamingProcessor` reads, masks and returns one record at a time, so the chunk size has no effect on
memory. It is the number of records in one entry of the audit logger. With a slow audit logger, a larger
chunk size saves time:

```php
<?php

use Ivuorinen\MonologGdprFilter\Streaming\StreamingProcessor;

// One 'streaming.processed' entry per 1000 records
$streaming = new StreamingProcessor($orchestrator, chunkSize: 1000, auditLogger: $auditLogger);
```

### 2. Parallel Processing

For multi-core systems, process chunks in parallel:

```php
<?php

// Using pcntl_fork for parallel processing
function processInParallel(array $files, StreamingProcessor $processor): void
{
    $pids = [];

    foreach ($files as $file) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            // Child process
            $lineParser = fn(string $line): array => ['message' => $line, 'context' => []];
            foreach ($processor->processFile($file, $lineParser) as $record) {
                // Process record
            }
            exit(0);
        }

        $pids[] = $pid;
    }

    // Wait for all children
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
}
```

## Production Configuration

### 1. Minimal Pattern Set

Only include patterns you actually need:

```php
<?php

use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\GdprProcessor;

// Instead of DefaultPatterns::get(), define only the specific patterns you need
$patterns = [
    '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/' => '***EMAIL***',
    '/\b\d{4}[\s-]?\d{4}[\s-]?\d{4}[\s-]?\d{4}\b/' => '***CARD***',
];

$processor = new GdprProcessor($patterns);
```

### 2. Disable Debug Features

```php
<?php

use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;

$processor = (new GdprProcessorBuilder())
    ->withDefaultPatterns()
    ->withMaxDepth(20)          // Deeper data becomes ***REDACTED***
    ->build();                   // No audit logger unless you add one
```

### 3. OPcache Configuration

Ensure OPcache is properly configured in `php.ini`:

```ini
opcache.enable=1
opcache.memory_consumption=256
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=10000
opcache.jit=1255
opcache.jit_buffer_size=128M
```

### 4. Preloading (PHP 8.4+)

Create a preload script:

```php
<?php
// preload.php

require_once __DIR__ . '/vendor/autoload.php';

// Preload core classes
$classes = [
    \Ivuorinen\MonologGdprFilter\GdprProcessor::class,
    \Ivuorinen\MonologGdprFilter\MaskingOrchestrator::class,
    \Ivuorinen\MonologGdprFilter\DefaultPatterns::class,
    \Ivuorinen\MonologGdprFilter\PatternValidator::class,
];

foreach ($classes as $class) {
    class_exists($class);
}
```

Configure in `php.ini`:

```ini
opcache.preload=/path/to/preload.php
opcache.preload_user=www-data
```

## Performance Checklist

- [ ] Benchmark baseline performance
- [ ] Order patterns from specific to general
- [ ] Use specific patterns over generic
- [ ] Limit recursion depth appropriately
- [ ] Use streaming for large log files
- [ ] Implement rate limiting for audit logs
- [ ] Enable OPcache with JIT
- [ ] Consider preloading in production
- [ ] Reuse processor instances (singleton)
- [ ] Disable unnecessary features in production

# Security Policy

## Table of Contents

- [Supported Versions](#supported-versions)
- [Security Features](#security-features)
- [Reporting Security Vulnerabilities](#reporting-security-vulnerabilities)
- [Security Best Practices](#security-best-practices)
- [Known Security Considerations](#known-security-considerations)
- [Security Measures Implemented](#security-measures-implemented)

## Supported Versions

Security fixes are made on the `main` branch and published with the next release.

| Version | Status                                                                | PHP      |
|---------|-----------------------------------------------------------------------|----------|
| `main`  | Receives security fixes                                               | PHP 8.4+ |
| 1.0.0   | The only release. Has leaks that are fixed on `main`, see `CHANGELOG` | PHP 8.2+ |

## Security Features

This library includes several built-in security features:

### 🛡️ Pattern Validation

- All regex patterns are validated when a processor is created
- `GdprProcessor::validatePatternsArray()` checks patterns without creating a processor

### 🛡️ ReDoS (Regular Expression Denial of Service) Protection

- `GdprProcessor` rejects known dangerous shapes, such as nested quantifiers
- Other shapes that can take exponential time, and all of them in `FieldMaskConfig::regexMask()`,
  trigger a deprecation notice. The next major version will reject them
- The check is a heuristic. It cannot prove that a pattern is safe, so test your own patterns
- A value on which PCRE gives up is replaced with `***REDACTED***`

### 🛡️ Failure Behaviour

- When a pattern, a callback or the depth limit prevents masking, the value is replaced
- An exception from the audit logger does not stop masking
- Exception messages describe a value by its type and size, not by its content

### 🛡️ Audit Trail

- An audit logger is a callback that you provide
- It receives the **original, unmasked value** as its second argument. Do not store that value

## Reporting Security Vulnerabilities

If you discover a security vulnerability, please follow these steps:

### 🚨 **DO NOT** create a public GitHub issue for security vulnerabilities

### ✅ **DO** report privately using one of these methods

1. **GitHub Security Advisories** (Preferred):
   - Go to the [Security tab](https://github.com/ivuorinen/monolog-gdpr-filter/security)
   - Click "Report a vulnerability"
   - Provide detailed information about the vulnerability

2. **Direct Email**:
   - Send to: [security@ivuorinen.com](mailto:security@ivuorinen.com)
   - Use subject: "SECURITY: Monolog GDPR Filter Vulnerability"
   - Include GPG encrypted message if possible

### 📝 What to Include in Your Report

Please provide as much information as possible:

- **Description**: Clear description of the vulnerability
- **Impact**: Potential impact and attack scenarios
- **Reproduction**: Step-by-step reproduction instructions
- **Environment**: PHP version, library version, OS details
- **Proof of Concept**: Code example demonstrating the issue
- **Suggested Fix**: If you have ideas for remediation

### 🕒 Response Timeline

- **Initial Response**: Within 48 hours
- **Vulnerability Assessment**: Within 1 week
- **Fix Development**: Depends on severity (1-4 weeks)
- **Release**: Security fixes are prioritized
- **Public Disclosure**: After fix is released and users have time to update

## Security Best Practices

### For Users of This Library

#### ✅ Pattern Validation

Always validate custom patterns before use:

```php
// Good: Validate custom patterns
try {
    GdprProcessor::validatePatternsArray($patterns);
    $processor = new GdprProcessor($patterns);
} catch (PatternValidationException $e) {
    // Handle invalid pattern
}
```

#### ✅ Secure Audit Logging

Be careful with audit logger implementation:

```php
// Good: Secure audit logger
$auditLogger = function (string $path, mixed $original, mixed $masked): void {
    // DON'T log the original sensitive data
    error_log("GDPR: Masked field '{$path}' - type: " . gettype($original));
};

// Bad: Insecure audit logger
$auditLogger = function (string $path, mixed $original, mixed $masked): void {
    // NEVER do this - logs sensitive data!
    error_log("GDPR: {$path} changed from {$original} to {$masked}");
};
```

#### ✅ Input Validation

Validate input when using custom callbacks:

```php
// Good: Validate callback input
$customCallback = function (mixed $value): string {
    if (!is_string($value)) {
        return '***INVALID***';
    }

    // Additional validation
    if (strlen($value) > 1000) {
        return '***TOOLONG***';
    }

    return preg_replace('/sensitive/', '***MASKED***', $value) ?? '***ERROR***';
};
```

#### ✅ Regular Updates

- Keep the library updated to get security fixes
- Monitor security advisories
- Review changelogs for security-related changes

### For Contributors

#### 🔒 Secure Development Practices

1. **Never commit sensitive data**:
   - No real credentials, tokens, or personal data in tests
   - Use placeholder data only
   - Review diffs before committing

2. **Validate all regex patterns**:

   ```php
   // Throws PatternValidationException
   GdprProcessor::validatePatternsArray([$pattern => $replacement]);
   ```

3. **Use proper error handling**:

   ```php
   // Good: null means that PCRE gave up, so the input must not be used
   $result = preg_replace($pattern, $replacement, $input) ?? MaskConstants::MASK_REDACTED;

   // Bad: returns the unmasked input
   $result = preg_replace($pattern, $replacement, $input) ?? $input;
   ```

## Known Security Considerations

### ⚠️ Performance Considerations

- Complex regex patterns may cause performance issues
- Large input strings should be validated for reasonable size
- Consider implementing timeouts for regex operations

### ⚠️ Pattern Conflicts

- Multiple patterns may interact unexpectedly
- Pattern order matters for security
- Test all patterns together, not just individually

### ⚠️ Audit Logging

- Audit loggers can inadvertently log sensitive data
- Implement audit loggers carefully
- Consider what data is actually needed for compliance

## Security Measures Implemented

### 🔒 Code-Level Security

1. **Input Validation**:
   - All regex patterns validated before use
   - Rejection or a deprecation notice for known ReDoS shapes
   - Strict typing in every file

2. **Error Handling**:
   - Values that cannot be masked are replaced
   - The `@` operator is used only where the result is checked

3. **Limits**:
   - Nesting depth, limited by `maxDepth`
   - The PCRE backtrack limit of PHP applies to every pattern

### 🔒 Development Security

1. **Static Analysis**:
   - PHPStan at level 6
   - Psalm at level 5
   - Security-focused linting rules

2. **Automated Testing**:
   - Comprehensive test suite
   - Security-specific test cases
   - Continuous integration with security checks

3. **Dependency Management**:
   - Regular dependency updates via Renovate
   - Security vulnerability scanning
   - Minimal dependency footprint

### 🔒 Release Security

1. **Secure Release Process**:
   - Automated builds and testing
   - Security review before major releases

2. **Version Management**:
   - Semantic versioning for security transparency
   - Clear documentation of security changes
   - Migration guides for security updates

## Contact

For security-related questions or concerns:

- **Security Issues**: Use GitHub Security Advisories or email <security@ivuorinen.com>
- **General Questions**: Create a GitHub issue without sensitive details
- **Documentation**: Refer to README.md and inline code documentation

## Acknowledgments

We appreciate responsible disclosure from security researchers and the community.
Contributors who report valid security vulnerabilities will be acknowledged
in release notes (unless they prefer to remain anonymous).

---

**Last Updated**: 2026-12-24

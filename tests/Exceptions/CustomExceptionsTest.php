<?php

declare(strict_types=1);

namespace Tests\Exceptions;

use Tests\TestConstants;
use Exception;
use PHPUnit\Framework\TestCase;
use Ivuorinen\MonologGdprFilter\Exceptions\GdprProcessorException;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidRegexPatternException;
use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use RuntimeException;

/**
 * Tests for custom GDPR processor exceptions.
 * @api
 */
class CustomExceptionsTest extends TestCase
{
    public function testGdprProcessorExceptionBasicUsage(): void
    {
        $exception = new GdprProcessorException(TestConstants::MESSAGE_DEFAULT, 123);

        $this->assertSame(TestConstants::MESSAGE_DEFAULT, $exception->getMessage());
        $this->assertSame(123, $exception->getCode());
    }

    public function testGdprProcessorExceptionWithContext(): void
    {
        $context = ['field' => TestConstants::CONTEXT_EMAIL, 'value' => TestConstants::EMAIL_TEST];
        $exception = GdprProcessorException::withContext(TestConstants::MESSAGE_BASE, $context);

        $this->assertStringContainsString(TestConstants::MESSAGE_BASE, $exception->getMessage());
        $this->assertStringContainsString(
            'field: "' . TestConstants::CONTEXT_EMAIL . '"',
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'value: "' . TestConstants::EMAIL_TEST . '"',
            $exception->getMessage()
        );
    }

    public function testGdprProcessorExceptionWithEmptyContext(): void
    {
        $exception = GdprProcessorException::withContext(TestConstants::MESSAGE_BASE, []);

        $this->assertSame(TestConstants::MESSAGE_BASE, $exception->getMessage());
    }

    public function testGdprProcessorExceptionNamesContextThatHasNoJsonForm(): void
    {
        $exception = GdprProcessorException::withContext(
            TestConstants::MESSAGE_BASE,
            ['value' => "\xC3\x28", 'line' => 3]
        );

        $this->assertSame(
            TestConstants::MESSAGE_BASE . ' [Context: value: [unserializable], line: 3]',
            $exception->getMessage()
        );
    }

    public function testInvalidRegexPatternExceptionForPattern(): void
    {
        $exception = InvalidRegexPatternException::forPattern(
            TestConstants::PATTERN_INVALID_UNCLOSED_BRACKET,
            'Unclosed bracket',
            PREG_INTERNAL_ERROR
        );

        $this->assertStringContainsString(
            "Invalid regex pattern '" . TestConstants::PATTERN_INVALID_UNCLOSED_BRACKET . "'",
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'Unclosed bracket',
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'PCRE Error: Internal PCRE error',
            $exception->getMessage()
        );
        $this->assertSame(
            PREG_INTERNAL_ERROR,
            $exception->getCode()
        );
    }

    public function testInvalidRegexPatternExceptionCompilationFailed(): void
    {
        $exception = InvalidRegexPatternException::compilationFailed(
            '/test[/',
            PREG_INTERNAL_ERROR
        );

        $this->assertStringContainsString(
            "Invalid regex pattern '/test[/'",
            $exception->getMessage()
        );
        $this->assertStringContainsString('Pattern compilation failed', $exception->getMessage());
        $this->assertSame(PREG_INTERNAL_ERROR, $exception->getCode());
    }

    public function testInvalidRegexPatternExceptionRedosVulnerable(): void
    {
        $exception = InvalidRegexPatternException::redosVulnerable(
            '/(a+)+$/',
            'Catastrophic backtracking'
        );

        $this->assertStringContainsString(
            "Invalid regex pattern '/(a+)+$/'",
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'Potential ReDoS vulnerability: Catastrophic backtracking',
            $exception->getMessage()
        );
    }

    public function testInvalidRegexPatternExceptionPcreErrorMessages(): void
    {
        $testCases = [
            PREG_INTERNAL_ERROR => 'Internal PCRE error',
            PREG_BACKTRACK_LIMIT_ERROR => 'Backtrack limit exceeded',
            PREG_RECURSION_LIMIT_ERROR => 'Recursion limit exceeded',
            PREG_BAD_UTF8_ERROR => 'Invalid UTF-8 data',
            PREG_BAD_UTF8_OFFSET_ERROR => 'Invalid UTF-8 offset',
            PREG_JIT_STACKLIMIT_ERROR => 'JIT stack limit exceeded',
            99999 => 'Unknown PCRE error (code: 99999)',
        ];

        foreach ($testCases as $errorCode => $expectedMessage) {
            $exception = InvalidRegexPatternException::forPattern(
                TestConstants::PATTERN_TEST,
                'Test',
                $errorCode
            );
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        // Test case where no error is provided (should not include PCRE error message)
        $noErrorException = InvalidRegexPatternException::forPattern(
            TestConstants::PATTERN_TEST,
            'Test',
            PREG_NO_ERROR
        );
        $this->assertStringNotContainsString('PCRE Error:', $noErrorException->getMessage());
    }

    public function testMaskingOperationFailedExceptionRegexMasking(): void
    {
        $exception = MaskingOperationFailedException::regexMaskingFailed(
            TestConstants::PATTERN_TEST,
            'input string',
            'PCRE error'
        );

        $this->assertStringContainsString(
            "Regex masking failed for pattern '" . TestConstants::PATTERN_TEST . "'",
            $exception->getMessage()
        );
        $this->assertStringContainsString('PCRE error', $exception->getMessage());
        $this->assertStringContainsString(
            'operation_type: "regex_masking"',
            $exception->getMessage()
        );
        $this->assertStringContainsString('input_length: 12', $exception->getMessage());
    }

    public function testMaskingOperationFailedExceptionFieldPathMasking(): void
    {
        $exception = MaskingOperationFailedException::fieldPathMaskingFailed(
            TestConstants::FIELD_USER_EMAIL,
            TestConstants::EMAIL_TEST,
            'Invalid configuration'
        );

        $expectedMsg = "Field path masking failed for path '"
            . TestConstants::FIELD_USER_EMAIL . "'";
        $this->assertStringContainsString($expectedMsg, $exception->getMessage());
        $this->assertStringContainsString('Invalid configuration', $exception->getMessage());
        $this->assertStringContainsString(
            'operation_type: "field_path_masking"',
            $exception->getMessage()
        );
        $this->assertStringContainsString('value_type: "string"', $exception->getMessage());
    }

    public function testMaskingOperationFailedExceptionCustomCallback(): void
    {
        $exception = MaskingOperationFailedException::customCallbackFailed(
            TestConstants::FIELD_USER_NAME,
            [TestConstants::NAME_FIRST, TestConstants::NAME_LAST],
            'Callback threw exception'
        );

        $this->assertStringContainsString(
            "Custom callback masking failed for path '" . TestConstants::FIELD_USER_NAME . "'",
            $exception->getMessage()
        );
        $this->assertStringContainsString('Callback threw exception', $exception->getMessage());
        $this->assertStringContainsString(
            'operation_type: "custom_callback"',
            $exception->getMessage()
        );
        $this->assertStringContainsString('value_type: "array"', $exception->getMessage());
    }

    public function testMaskingOperationFailedExceptionDataTypeMasking(): void
    {
        $exception = MaskingOperationFailedException::dataTypeMaskingFailed(
            'integer',
            'not an integer',
            'Type mismatch'
        );

        $this->assertStringContainsString(
            "Data type masking failed for type 'integer'",
            $exception->getMessage()
        );
        $this->assertStringContainsString('Type mismatch', $exception->getMessage());
        $this->assertStringContainsString('expected_type: "integer"', $exception->getMessage());
        $this->assertStringContainsString('actual_type: "string"', $exception->getMessage());
    }

    public function testMaskingOperationFailedExceptionJsonMasking(): void
    {
        $exception = MaskingOperationFailedException::jsonMaskingFailed(
            '{"invalid": json}',
            'Malformed JSON',
            JSON_ERROR_SYNTAX
        );

        $this->assertStringContainsString(
            'JSON masking failed: Malformed JSON',
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'operation_type: "json_masking"',
            $exception->getMessage()
        );
        $this->assertStringContainsString(
            'json_error: ' . JSON_ERROR_SYNTAX,
            $exception->getMessage()
        );
    }

    public function testMaskingOperationFailedExceptionValuePreview(): void
    {
        // The value is described, never quoted
        $longString = str_repeat('a', 150);
        $exception = MaskingOperationFailedException::fieldPathMaskingFailed(
            'test.field',
            $longString,
            'Test'
        );
        $this->assertStringContainsString('string (150 bytes)', $exception->getMessage());
        $this->assertStringNotContainsString('aaa', $exception->getMessage());

        $object = (object) ['property' => 'value'];
        $exception = MaskingOperationFailedException::fieldPathMaskingFailed(
            'test.field',
            $object,
            'Test'
        );
        $this->assertStringContainsString('value_preview: "stdClass"', $exception->getMessage());
        $this->assertStringNotContainsString('property', $exception->getMessage());
    }

    public function testExceptionHierarchy(): void
    {
        $baseException = new GdprProcessorException('Base exception');
        $regexException = InvalidRegexPatternException::forPattern(
            TestConstants::PATTERN_TEST,
            'Invalid'
        );
        $maskingException = MaskingOperationFailedException::regexMaskingFailed(
            TestConstants::PATTERN_TEST,
            'input',
            'Failed'
        );

        // All should inherit from GdprProcessorException
        $this->assertInstanceOf(GdprProcessorException::class, $baseException);
        $this->assertInstanceOf(GdprProcessorException::class, $regexException);
        $this->assertInstanceOf(GdprProcessorException::class, $maskingException);

        // All should inherit from \Exception
        $this->assertInstanceOf(Exception::class, $baseException);
        $this->assertInstanceOf(Exception::class, $regexException);
        $this->assertInstanceOf(Exception::class, $maskingException);
    }

    public function testExceptionChaining(): void
    {
        $originalException = new RuntimeException('Original error');
        $gdprException = InvalidRegexPatternException::forPattern(
            TestConstants::PATTERN_TEST,
            'Invalid pattern',
            0,
            $originalException
        );

        $this->assertSame($originalException, $gdprException->getPrevious());
        $this->assertSame('Original error', $gdprException->getPrevious()->getMessage());
    }
}

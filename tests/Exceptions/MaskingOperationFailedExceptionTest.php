<?php

declare(strict_types=1);

namespace Tests\Exceptions;

use Ivuorinen\MonologGdprFilter\Exceptions\CommandExecutionException;
use Ivuorinen\MonologGdprFilter\Exceptions\GdprProcessorException;
use Ivuorinen\MonologGdprFilter\Exceptions\MaskingOperationFailedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

#[CoversClass(GdprProcessorException::class)]
#[CoversClass(MaskingOperationFailedException::class)]
final class MaskingOperationFailedExceptionTest extends TestCase
{
    public function testJsonMaskingFailedWithJsonError(): void
    {
        $exception = MaskingOperationFailedException::jsonMaskingFailed(
            '{"invalid": json}',
            'Malformed JSON',
            JSON_ERROR_SYNTAX
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('JSON masking failed', $message);
        $this->assertStringContainsString('Malformed JSON', $message);
        $this->assertStringContainsString('(JSON Error: Syntax error)', $message);
        $this->assertStringContainsString('json_error_message: "Syntax error"', $message);
        $this->assertStringContainsString('json_masking', $message);
    }

    public function testJsonMaskingFailedWithoutJsonError(): void
    {
        $exception = MaskingOperationFailedException::jsonMaskingFailed(
            '{"valid": "json"}',
            'Processing failed',
            0 // No JSON error
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('JSON masking failed', $message);
        $this->assertStringContainsString('Processing failed', $message);
        $this->assertStringNotContainsString('JSON Error:', $message);
    }

    public function testJsonMaskingFailedWithLongString(): void
    {
        $longJson = str_repeat('{"key": "value"},', 100);

        $exception = MaskingOperationFailedException::jsonMaskingFailed(
            $longJson,
            'Too large',
            0
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('string (1700 bytes)', $message);
        $this->assertStringContainsString('json_length:', $message);
    }

    public function testRegexMaskingFailedWithLongInput(): void
    {
        $longInput = str_repeat('test ', 50);

        $exception = MaskingOperationFailedException::regexMaskingFailed(
            '/pattern/',
            $longInput,
            'PCRE error'
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('Regex masking failed', $message);
        $this->assertStringContainsString('/pattern/', $message);
        $this->assertStringContainsString('string (250 bytes)', $message);
    }

    public function testFieldPathMaskingFailedWithPrevious(): void
    {
        $previous = new \RuntimeException('Inner error');

        $exception = MaskingOperationFailedException::fieldPathMaskingFailed(
            TestConstants::FIELD_USER_DATA,
            ['complex' => 'value'],
            'Failed',
            $previous
        );

        $this->assertSame($previous, $exception->getPrevious());
    }

    public function testCustomCallbackFailedWithAllTypes(): void
    {
        // Test with resource
        $resource = fopen('php://memory', 'r');
        $this->assertIsResource($resource);

        $exception = MaskingOperationFailedException::customCallbackFailed(
            'field',
            $resource,
            'Callback error'
        );

        if (is_resource($resource)) {
            fclose($resource);
        }

        $message = $exception->getMessage();
        $this->assertStringContainsString('Custom callback masking failed', $message);
        $this->assertStringContainsString('resource', $message);
    }

    public function testDataTypeMaskingFailedShowsTypes(): void
    {
        $exception = MaskingOperationFailedException::dataTypeMaskingFailed(
            'string',
            12345, // Integer value when string expected
            'Type mismatch'
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('Data type masking failed', $message);
        $this->assertStringContainsString('string', $message);
        $this->assertStringContainsString('integer', $message); // actual_type
    }

    public function testDataTypeMaskingFailedWithObjectValue(): void
    {
        $obj = (object) ['key' => 'value'];

        $exception = MaskingOperationFailedException::dataTypeMaskingFailed(
            'string',
            $obj,
            'Cannot convert object'
        );

        $message = $exception->getMessage();
        $this->assertStringContainsString('Data type masking failed', $message);
        $this->assertStringContainsString('object', $message);
        $this->assertStringContainsString('stdClass', $message);
        $this->assertStringNotContainsString('key', $message);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function jsonErrorProvider(): array
    {
        return [
            'depth' => [JSON_ERROR_DEPTH],
            'state' => [JSON_ERROR_STATE_MISMATCH],
            'control character' => [JSON_ERROR_CTRL_CHAR],
            'syntax' => [JSON_ERROR_SYNTAX],
            'UTF-8' => [JSON_ERROR_UTF8],
            'recursion' => [JSON_ERROR_RECURSION],
            'infinity' => [JSON_ERROR_INF_OR_NAN],
            'type' => [JSON_ERROR_UNSUPPORTED_TYPE],
            'property name' => [JSON_ERROR_INVALID_PROPERTY_NAME],
            'UTF-16' => [JSON_ERROR_UTF16],
        ];
    }

    #[DataProvider('jsonErrorProvider')]
    public function testEveryJsonErrorHasAText(int $code): void
    {
        // A later successful call must not change the text
        $this->assertSame([], json_decode('[]'));

        $exception = MaskingOperationFailedException::jsonMaskingFailed('{', 'x', $code);
        $message = $exception->getMessage();

        $this->assertStringNotContainsString('No error', $message);
        $this->assertStringNotContainsString('Unknown error', $message);
    }

    public function testAnErrorOfALaterPhpVersionKeepsItsNumber(): void
    {
        $exception = MaskingOperationFailedException::jsonMaskingFailed('{', 'x', 999);

        $this->assertStringContainsString('(JSON Error: Unknown error 999)', $exception->getMessage());
    }

    /**
     * @return array<string, array{callable(mixed): GdprProcessorException}>
     */
    public static function factoryProvider(): array
    {
        return [
            'regex' => [static fn(mixed $value): GdprProcessorException =>
                MaskingOperationFailedException::regexMaskingFailed('/x/', self::text($value), '')],
            'field path' => [static fn(mixed $value): GdprProcessorException =>
                MaskingOperationFailedException::fieldPathMaskingFailed('path', $value, 'reason')],
            'callback' => [static fn(mixed $value): GdprProcessorException =>
                MaskingOperationFailedException::customCallbackFailed('path', $value, 'reason')],
            'data type' => [static fn(mixed $value): GdprProcessorException =>
                MaskingOperationFailedException::dataTypeMaskingFailed('string', $value, 'reason')],
            'JSON' => [static fn(mixed $value): GdprProcessorException =>
                MaskingOperationFailedException::jsonMaskingFailed(self::text($value), 'reason')],
            'debug command' => [static fn(mixed $value): GdprProcessorException =>
                CommandExecutionException::forJsonProcessing('name', self::text($value), 'reason')],
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value);
    }

    /**
     * @param callable(mixed): GdprProcessorException $factory
     */
    #[DataProvider('factoryProvider')]
    public function testNoFactoryQuotesTheValueThatCouldNotBeMasked(callable $factory): void
    {
        $values = [
            TestConstants::SSN_US,
            [TestConstants::SSN_US],
            (object) ['ssn' => TestConstants::SSN_US],
        ];

        foreach ($values as $value) {
            $message = $factory($value)->getMessage();
            $this->assertStringNotContainsString(TestConstants::SSN_US, $message);
        }
    }
}

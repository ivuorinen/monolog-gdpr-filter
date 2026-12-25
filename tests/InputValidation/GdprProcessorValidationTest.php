<?php

declare(strict_types=1);

namespace Tests\InputValidation;

use Closure;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Checks that the constructor passes each of its arguments to InputValidator.
 *
 * InputValidatorTest covers the rules themselves.
 *
 * @api
 */
#[CoversClass(GdprProcessor::class)]
class GdprProcessorValidationTest extends TestCase
{
    /**
     * @return array<string, array{Closure(): GdprProcessor, string}>
     */
    public static function invalidArgumentProvider(): array
    {
        return [
            'patterns' => [
                static fn(): GdprProcessor => new GdprProcessor(['' => 'x']),
                'Pattern cannot be empty',
            ],
            'fieldPaths' => [
                static fn(): GdprProcessor => new GdprProcessor([], fieldPaths: ['' => 'x']),
                'Field path cannot be empty',
            ],
            'customCallbacks' => [
                static fn(): GdprProcessor => new GdprProcessor(
                    [],
                    customCallbacks: ['' => trim(...)]
                ),
                'Custom callback path cannot be empty',
            ],
            'auditLogger' => [
                static fn(): GdprProcessor => new GdprProcessor([], auditLogger: 'not_callable'),
                'Audit logger must be of type callable or null',
            ],
            'maxDepth' => [
                static fn(): GdprProcessor => new GdprProcessor([], maxDepth: 0),
                'Must be a positive integer',
            ],
            'dataTypeMasks' => [
                static fn(): GdprProcessor => new GdprProcessor(
                    [],
                    dataTypeMasks: ['string' => '']
                ),
                'Cannot be empty',
            ],
            'conditionalRules' => [
                static fn(): GdprProcessor => new GdprProcessor(
                    [],
                    conditionalRules: ['' => is_object(...)]
                ),
                'Conditional rule name cannot be empty',
            ],
        ];
    }

    /**
     * @param Closure(): GdprProcessor $construct
     */
    #[Test]
    #[DataProvider('invalidArgumentProvider')]
    public function constructorRejectsAnInvalidArgument(Closure $construct, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $construct();
    }
}

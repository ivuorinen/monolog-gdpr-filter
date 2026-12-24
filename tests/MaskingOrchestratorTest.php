<?php

declare(strict_types=1);

namespace Tests;

use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;
use Ivuorinen\MonologGdprFilter\ArrayAccessor\ArrayAccessorFactory;
use Ivuorinen\MonologGdprFilter\ContextProcessor;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\RecursiveProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

#[CoversClass(MaskingOrchestrator::class)]
final class MaskingOrchestratorTest extends TestCase
{
    public function testProcessMasksMessage(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $result = $orchestrator->process('This is a test message', []);

        $this->assertSame(
            'This is a ' . MaskConstants::MASK_GENERIC . ' message',
            $result[TestConstants::FIELD_MESSAGE]
        );
        $this->assertSame([], $result['context']);
    }

    public function testProcessMasksContext(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $result = $orchestrator->process(TestConstants::FIELD_MESSAGE, ['key' => TestConstants::VALUE_TEST]);

        $this->assertSame(TestConstants::FIELD_MESSAGE, $result[TestConstants::FIELD_MESSAGE]);
        $this->assertSame(MaskConstants::MASK_GENERIC . TestConstants::VALUE_SUFFIX, $result['context']['key']);
    }

    public function testProcessMasksFieldPaths(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            [TestConstants::CONTEXT_EMAIL => FieldMaskConfig::replace(TestConstants::MASK_EMAIL_BRACKETS)]
        );

        $result = $orchestrator->process(
            TestConstants::FIELD_MESSAGE,
            [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST]
        );

        $this->assertSame(TestConstants::MASK_EMAIL_BRACKETS, $result['context'][TestConstants::CONTEXT_EMAIL]);
    }

    public function testProcessExecutesCustomCallbacks(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            [],
            ['name' => fn(mixed $val): string => strtoupper((string) $val)]
        );

        $result = $orchestrator->process(TestConstants::FIELD_MESSAGE, ['name' => 'john']);

        $this->assertSame('JOHN', $result['context']['name']);
    }

    public function testProcessContextDirectly(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $result = $orchestrator->processContext(['key' => TestConstants::VALUE_TEST]);

        $this->assertSame(MaskConstants::MASK_GENERIC . TestConstants::VALUE_SUFFIX, $result['key']);
    }

    public function testRegExpMessageMasksPatterns(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_SSN_FORMAT => TestConstants::MASK_SSN_BRACKETS]
        );

        $result = $orchestrator->regExpMessage('SSN: 123-45-6789');

        $this->assertSame(TestConstants::EXPECTED_SSN_MASKED, $result);
    }

    public function testRegExpMessagePreservesEmptyString(): void
    {
        $orchestrator = new MaskingOrchestrator([TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]);

        $result = $orchestrator->regExpMessage('');

        $this->assertSame('', $result);
    }

    public function testRecursiveMaskMasksNestedArrays(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $result = $orchestrator->recursiveMask(['level1' => ['level2' => TestConstants::VALUE_TEST]]);

        $this->assertIsArray($result);
        $this->assertSame(MaskConstants::MASK_GENERIC . TestConstants::VALUE_SUFFIX, $result['level1']['level2']);
    }

    public function testRecursiveMaskMasksString(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $result = $orchestrator->recursiveMask(TestConstants::MESSAGE_TEST_STRING);

        $this->assertSame(MaskConstants::MASK_GENERIC . ' string', $result);
    }

    public function testCreateValidatesParameters(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        MaskingOrchestrator::create(
            [],
            [],
            [],
            null,
            -1 // Invalid depth
        );
    }

    public function testCreateWithValidParameters(): void
    {
        $orchestrator = MaskingOrchestrator::create(
            [TestConstants::PATTERN_DIGITS => TestConstants::MASK_DIGITS_BRACKETS],
            [],
            [],
            null,
            50
        );

        $result = $orchestrator->regExpMessage('Number: 12345');

        $this->assertSame('Number: [DIGITS]', $result);
    }

    public function testGetContextProcessor(): void
    {
        $orchestrator = new MaskingOrchestrator([]);

        $this->assertInstanceOf(ContextProcessor::class, $orchestrator->getContextProcessor());
    }

    public function testGetRecursiveProcessor(): void
    {
        $orchestrator = new MaskingOrchestrator([]);

        $this->assertInstanceOf(RecursiveProcessor::class, $orchestrator->getRecursiveProcessor());
    }

    public function testGetArrayAccessorFactory(): void
    {
        $orchestrator = new MaskingOrchestrator([]);

        $this->assertInstanceOf(ArrayAccessorFactory::class, $orchestrator->getArrayAccessorFactory());
    }

    public function testSetAuditLogger(): void
    {
        $logs = [];
        $auditLogger = function (string $path, mixed $original, mixed $masked) use (&$logs): void {
            $logs[] = ['path' => $path, 'original' => $original, TestConstants::DATA_MASKED => $masked];
        };

        $orchestrator = new MaskingOrchestrator(
            [],
            ['field' => FieldMaskConfig::replace(MaskConstants::MASK_BRACKETS)]
        );

        $orchestrator->setAuditLogger($auditLogger);
        $orchestrator->processContext(['field' => 'value']);

        $this->assertCount(1, $logs);
        $this->assertSame('field', $logs[0]['path']);
    }

    public function testWithCustomArrayAccessorFactory(): void
    {
        $customFactory = ArrayAccessorFactory::default();

        $orchestrator = new MaskingOrchestrator(
            [],
            [],
            [],
            null,
            100,
            [],
            $customFactory
        );

        $this->assertSame($customFactory, $orchestrator->getArrayAccessorFactory());
    }

    public function testProcessWithFieldPathsAndCustomCallbacksCombined(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC],
            [TestConstants::CONTEXT_EMAIL => FieldMaskConfig::replace(TestConstants::MASK_EMAIL_BRACKETS)],
            ['name' => fn(mixed $val): string => strtoupper((string) $val)]
        );

        $result = $orchestrator->process(
            'Hello test',
            [
                TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST,
                'name' => 'john',
                TestConstants::FIELD_MESSAGE => 'test'
            ]
        );

        $this->assertSame('Hello ' . MaskConstants::MASK_GENERIC, $result[TestConstants::FIELD_MESSAGE]);
        $this->assertSame(TestConstants::MASK_EMAIL_BRACKETS, $result['context'][TestConstants::CONTEXT_EMAIL]);
        $this->assertSame('JOHN', $result['context']['name']);
    }

    public function testProcessWithDataTypeMasks(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            [],
            [],
            null,
            100,
            ['integer' => TestConstants::MASK_INT_BRACKETS]
        );

        $result = $orchestrator->processContext(['count' => 42]);

        $this->assertSame(TestConstants::MASK_INT_BRACKETS, $result['count']);
    }

    public function testProcessContextWithRemoveConfig(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            ['secret' => FieldMaskConfig::remove()]
        );

        $result = $orchestrator->processContext(['secret' => 'value', 'public' => 'data']);

        $this->assertArrayNotHasKey('secret', $result);
        $this->assertSame('data', $result['public']);
    }

    #[IgnoreDeprecations]
    public function testConstructorReportsCatastrophicPatterns(): void
    {
        $this->expectUserDeprecationMessageMatches('/exponential time/');

        $orchestrator = new MaskingOrchestrator([
            TestConstants::PATTERN_REDOS_VULNERABLE => MaskConstants::MASK_GENERIC,
        ]);

        $this->assertSame(MaskConstants::MASK_GENERIC, $orchestrator->regExpMessage('aaa'));
    }

    /**
     * An incomplete replace rule must not switch masking off for the field it names.
     */
    public function testReplaceRuleWithoutReplacementStillMasksTheField(): void
    {
        $field = TestConstants::CONTEXT_EMAIL;
        $rule = FieldMaskConfig::fromArray(['type' => FieldMaskConfig::REPLACE]);

        $this->assertSame(
            [$field => MaskConstants::MASK_MASKED],
            (new MaskingOrchestrator([], [$field => $rule]))
                ->processContext([$field => TestConstants::EMAIL_TEST])
        );
    }

    /**
     * @return array<mixed>
     */
    private function patternsFromJson(string $json): array
    {
        return (array) json_decode($json, true);
    }

    /**
     * PHP turns the key "123" into an integer, for example in patterns read from a JSON file.
     */
    public function testAPatternWithAnIntegerKeyIsAuditedAndTheValueRedacted(): void
    {
        $audit = [];
        $orchestrator = new MaskingOrchestrator(
            $this->patternsFromJson('{"123":"x"}'),
            auditLogger: static function (string $path) use (&$audit): void {
                $audit[] = $path;
            }
        );

        $this->assertSame(MaskConstants::MASK_REDACTED, $orchestrator->applyPatterns('id 123'));
        $this->assertSame(['regex_error'], $audit);
    }
}

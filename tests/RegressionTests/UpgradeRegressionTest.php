<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use __PHP_Incomplete_Class;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\JsonMasker;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\PatternValidator;
use Ivuorinen\MonologGdprFilter\RecursiveProcessor;
use Ivuorinen\MonologGdprFilter\SerializedDataProcessor;
use Ivuorinen\MonologGdprFilter\Strategies\RegexMaskingStrategy;
use Monolog\Formatter\LineFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestHelpers;

/**
 * Input that was masked or accepted before the fixes for version 2 and has to stay that way.
 *
 * Each case was found by comparing the two versions. A change that makes one of them fail breaks
 * an existing installation, even when it looks like an improvement.
 */
#[CoversClass(GdprProcessor::class)]
#[CoversClass(JsonMasker::class)]
#[CoversClass(RecursiveProcessor::class)]
#[CoversClass(SerializedDataProcessor::class)]
final class UpgradeRegressionTest extends TestCase
{
    use TestHelpers;

    private const string TOKEN = 'this-is-not-a-real-api-key';

    /**
     * @return array<string, array{array<string, string>, array<string, string>, string, string}>
     */
    public static function jsonProvider(): array
    {
        $secret = ['/"secret":"[^"]+"/' => '"secret":"-"'];

        return [
            'spaces hide a match' => [
                $secret,
                [],
                'login {"user": "x", "secret": "hunter2"}',
                'login {"user":"x","secret":"-"}',
            ],
            'an escape hides a match' => [
                DefaultPatterns::get(),
                [],
                '{"john\u0040example.com": 1}',
                '{"' . Mask::MASK_EMAIL . '":1}',
            ],
            'a repeated key hides a value' => [
                [],
                ['string' => Mask::MASK_STRING],
                '{"name":"John Smith","name":5}',
                '{"name":5}',
            ],
            'nothing to hide' => [
                $secret,
                [],
                '{"a": 10.0, "b": 12345678901234567890}',
                '{"a": 10.0, "b": 12345678901234567890}',
            ],
            'a pattern for a large number' => [
                ['/"account":\d+/' => '"account":0'],
                ['string' => Mask::MASK_STRING],
                '{"account": 12345678901234567890, "name": "Jane"}',
                '{"account":0,"name":"' . Mask::MASK_STRING . '"}',
            ],
            'a masked large number' => [
                [],
                ['double' => '0'],
                '{"account": 12345678901234567890}',
                '{"account":0.0}',
            ],
        ];
    }

    /**
     * @param array<string, string> $patterns
     * @param array<string, string> $typeMasks
     */
    #[DataProvider('jsonProvider')]
    public function testJsonIsKeptAsWrittenOnlyWhenNothingIsHidden(
        array $patterns,
        array $typeMasks,
        string $message,
        string $expected
    ): void {
        $orchestrator = new MaskingOrchestrator($patterns, dataTypeMasks: $typeMasks);

        $this->assertSame($expected, $orchestrator->regExpMessage($message));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function repeatedGroupProvider(): array
    {
        return [
            'bounded parts' => ['/\b(?:\d{1,4}[ -]?){4,}\b/', 'no 12 34 56 78', 'no [N]'],
            'phone number' => ['/\+?(?:\d{2,4}\s?){3,}/', 'tel 040 123 4567', 'tel [N]'],
            'short parts' => ['/(\d{2,3}\s?)+/', 'n 12 345', 'n [N]'],
            'nothing after the group' => ['/\+(?:\d+\s?)+/', 'tel +358 40', 'tel [N]'],
            'plus sign in a class' => ['/(?:[ +]?\d{2,3}){3,}x/', 'tel +358 40 12x', 'tel [N]'],
        ];
    }

    #[DataProvider('repeatedGroupProvider')]
    public function testPatternsWithRepeatedGroupsAreStillAccepted(
        string $pattern,
        string $message,
        string $expected
    ): void {
        $notices = [];
        set_error_handler(static function (int $level, string $notice) use (&$notices): bool {
            $notices[$level] = $notice;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $orchestrator = new MaskingOrchestrator([$pattern => '[N]']);
            $rule = FieldMaskConfig::regexMask($pattern, '[N]');
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $notices);
        $this->assertSame($expected, $orchestrator->regExpMessage($message));
        $this->assertSame($pattern, $rule->getRegexPattern());
    }

    #[IgnoreDeprecations]
    public function testAnExponentialPatternIsReportedAndStillAccepted(): void
    {
        $pattern = '/^(\w+\s?){2,}$/';
        $this->expectUserDeprecationMessageMatches('/exponential time.*next major version/');

        $this->assertTrue(new PatternValidator()->validate($pattern));

        $processor = new GdprProcessor([$pattern => '[TEXT]']);
        $this->assertSame('[TEXT]', $processor->regExpMessage('two words'));
    }

    public function testArraysOfTheCallerStayUnchanged(): void
    {
        $rows = [
            [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST],
            [TestConstants::CONTEXT_EMAIL => TestConstants::EMAIL_TEST],
        ];
        $before = unserialize(serialize($rows));
        foreach ($rows as &$row) {
            // Leaves a reference to the last row behind, as in much existing code
            $row += [];
        }
        $flat = TestConstants::EMAIL_TEST;
        $user = [TestConstants::CONTEXT_PASSWORD => 'hunter2', 'keep' => 1];
        $context = ['rows' => $rows, 'user' => &$user];
        $context['flat.key'] = &$flat;

        $processor = new GdprProcessor(DefaultPatterns::get(), [
            // First, because the other rules would already have copied the data
            TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove(),
            'flat.key' => '[F]',
            'user.keep' => '[K]',
        ]);
        $masked = $processor($this->createLogRecord('x', $context))->context;

        $mask = [TestConstants::CONTEXT_EMAIL => Mask::MASK_EMAIL];
        $this->assertSame(
            ['rows' => [$mask, $mask], 'user' => ['keep' => '[K]'], 'flat.key' => '[F]'],
            $masked
        );
        $this->assertSame($before, $rows);
        $this->assertSame(TestConstants::EMAIL_TEST, $flat);
        $this->assertSame([TestConstants::CONTEXT_PASSWORD => 'hunter2', 'keep' => 1], $user);
    }

    /**
     * With a field rule the string mask came first. A pattern that finds only a part of the text
     * must not leave the rest of it readable.
     */
    public function testAStringMaskHidesTheWholeTextWhenAFieldRuleExists(): void
    {
        $patterns = [TestConstants::PATTERN_DIGITS => '#'];
        $masks = ['string' => Mask::MASK_STRING];
        $context = ['note' => 'Jane 12', 'list' => ['Jane 34']];

        $with = new MaskingOrchestrator($patterns, ['other' => '[O]'], dataTypeMasks: $masks);
        $without = new MaskingOrchestrator($patterns, dataTypeMasks: $masks);

        $this->assertSame(
            ['note' => Mask::MASK_STRING, 'list' => [Mask::MASK_STRING]],
            $with->processContext($context)
        );
        $this->assertSame(
            ['note' => 'Jane #', 'list' => ['Jane #']],
            $without->processContext($context)
        );
    }

    public function testAFlatAndANestedFieldWithTheSamePathAreBothMasked(): void
    {
        $context = [
            TestConstants::FIELD_USER_PASSWORD => 'hunter2',
            'other' => 1,
            'user' => [TestConstants::CONTEXT_PASSWORD => 'hunter3', 'id' => 2],
        ];

        $replace = new MaskingOrchestrator([], [TestConstants::FIELD_USER_PASSWORD => '[P]']);
        $remove = new MaskingOrchestrator(
            [],
            [TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove()]
        );

        $this->assertSame(
            [
                TestConstants::FIELD_USER_PASSWORD => '[P]',
                'other' => 1,
                'user' => [TestConstants::CONTEXT_PASSWORD => '[P]', 'id' => 2],
            ],
            $replace->processContext($context)
        );
        $this->assertSame(
            ['other' => 1, 'user' => ['id' => 2]],
            $remove->processContext($context)
        );
    }

    /**
     * The documented return type is string, but other results were used as they are.
     */
    public function testACallbackMayReturnAnotherType(): void
    {
        $audited = [];
        $orchestrator = new MaskingOrchestrator(
            [],
            ['both' => '[B]'],
            [
                'age' => static fn(): mixed => self::untyped(30),
                'tags' => static fn(): mixed => self::untyped(['a']),
                'both' => static fn(): mixed => self::untyped(7),
            ],
            function (string $path, mixed $original, mixed $masked) use (&$audited): void {
                $audited[$path] = [$original, $masked];
            }
        );

        $context = ['age' => 37, 'tags' => ['a', 'b'], 'both' => 'x'];

        $this->assertSame(
            ['age' => 30, 'tags' => ['a'], 'both' => 7],
            $orchestrator->processContext($context)
        );
        $this->assertSame(
            ['both' => ['x', '7'], 'age' => [37, '30'], 'tags' => [['a', 'b'], '["a"]']],
            $audited
        );
    }

    private static function untyped(mixed $value): mixed
    {
        return $value;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function dumpProvider(): array
    {
        $email = TestConstants::EMAIL_TEST;
        $mask = Mask::MASK_EMAIL;

        return [
            'print_r key with brackets' => [
                print_r(['user[email]' => $email, 'id' => 1], true),
                print_r(['user[email]' => $mask, 'id' => 1], true),
            ],
            'print_r text that ends in Object' => [
                print_r(['note' => $email . ' Object', 'id' => 1], true),
                print_r(['note' => $mask . ' Object', 'id' => 1], true),
            ],
            'print_r nested empty object' => [
                print_r(['a' => (object) [], 'b' => $email], true),
                print_r(['a' => (object) [], 'b' => $mask], true),
            ],
            'print_r that was cut off in a key' => [
                "Array\n(\n    [key] => " . self::TOKEN . "\n    [na",
                "Array\n(\n    [key] => " . Mask::MASK_APIKEY . "\n    [na",
            ],
            'print_r that was cut off, with more text' => [
                "Array\n(\n    [key] => " . self::TOKEN . "\nsent to {$email}",
                "Array\n(\n    [key] => " . Mask::MASK_APIKEY . "\nsent to {$mask}",
            ],
            'serialized text after a letter' => [
                sprintf('xs:%d:"%s";', strlen($email), $email),
                sprintf('xs:%d:"%s";', strlen($mask), $mask),
            ],
            'var_export with a long key' => [
                var_export([str_repeat('k', 300) => $email], true),
                var_export([str_repeat('k', 300) => $mask], true),
            ],
        ];
    }

    /**
     * The braces around serialized data are not JSON, and the search for JSON skips their content.
     */
    public function testJsonInsideSerializedDataIsDecoded(): void
    {
        $processor = new SerializedDataProcessor(
            static fn(string $value): string => $value === 'hunter2' ? '-' : $value
        );

        $this->assertSame(
            serialize(['data' => '{"key":"-"}', 'id' => 1]),
            $processor->process(serialize(['data' => '{"key":"hunter2"}', 'id' => 1]))
        );
    }

    #[DataProvider('dumpProvider')]
    public function testValuesInDumpsAreMasked(string $dump, string $expected): void
    {
        $processor = new SerializedDataProcessor(
            new GdprProcessor(DefaultPatterns::get())->maskMessage(...)
        );

        $this->assertSame($expected, $processor->process($dump));
    }

    public function testAnUnfinishedDumpTakesLinearTime(): void
    {
        $processor = new SerializedDataProcessor(static fn(string $value): string => $value);
        $dump = 'array (' . str_repeat("\\'", 40_000) . " => 1, 'a' => 'b'";

        $start = hrtime(true);
        $this->assertSame($dump, $processor->process($dump));

        // Took 1.8 seconds when every quote started a search up to the end of the text
        $this->assertLessThan(0.5e9, hrtime(true) - $start);
    }

    public function testAStrategyAppliesItsPatternsInOrder(): void
    {
        $strategy = new RegexMaskingStrategy([
            '/"secret":"\w+"/' => '"secret":"-"',
            TestConstants::PATTERN_DIGITS => '#',
        ]);
        $record = $this->createLogRecord('x');

        $this->assertSame(
            ['secret' => '-', 'id' => '#'],
            $strategy->mask(['secret' => 'hunter2x', 'id' => '5'], 'user', $record)
        );
    }

    public function testRegexSyntaxInWildcardPathsStillMatches(): void
    {
        $strategy = new RegexMaskingStrategy(['/x/' => '*'], ['(user|admin).*']);
        $record = $this->createLogRecord('x');

        $this->assertTrue($strategy->shouldApply('x', 'admin.name', $record));
        $this->assertFalse($strategy->shouldApply('x', 'guest.name', $record));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function defaultPatternProvider(): array
    {
        return [
            'IPv4 inside IPv6' => ['from fe80::192.168.1.10 ok', 'from ***IPv6*** ok'],
            'identity code in a token' => ['240101-1234-kJ8sQx92LmZpT7', Mask::MASK_APIKEY],
            'card number in a token' => ['341234567890123-kJ8sQx92LmZ', Mask::MASK_APIKEY],
            'IBAN' => ['DE89370400440532013000', Mask::MASK_IBAN],
            'insurance card' => ['12-3456-7890-1234-5678', Mask::MASK_EHIC],
        ];
    }

    #[DataProvider('defaultPatternProvider')]
    public function testABroaderDefaultPatternLeavesNoRest(string $value, string $expected): void
    {
        $this->assertSame(
            $expected,
            new GdprProcessor(DefaultPatterns::get())->regExpMessage($value)
        );
    }

    /**
     * Monolog prints only the class name of such an object, so a copy must not show more.
     */
    public function testAnObjectOfAMissingClassDoesNotShowItsOtherProperties(): void
    {
        $data = sprintf(
            'O:7:"Missing":2:{s:4:"name";s:10:"Jane Smith";s:4:"mail";s:%d:"%s";}',
            strlen(TestConstants::EMAIL_TEST),
            TestConstants::EMAIL_TEST
        );
        $object = unserialize($data);
        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $object);

        $processor = new GdprProcessor(DefaultPatterns::get());
        $record = $processor($this->createLogRecord('x', ['value' => $object]));

        $this->assertStringNotContainsString('Jane', new LineFormatter()->format($record));
        $this->assertSame(Mask::MASK_REDACTED, $record->context['value']);
    }

    /**
     * @return array<string, array{string, list<string>, FieldMaskConfig, string}>
     */
    public static function versionOneHelperProvider(): array
    {
        return [
            'maskWithRegex' => [
                'maskWithRegex',
                [],
                FieldMaskConfig::useProcessorPatterns(),
                'FieldMaskConfig::useProcessorPatterns()',
            ],
            'removeField' => [
                'removeField',
                [],
                FieldMaskConfig::remove(),
                'FieldMaskConfig::remove()',
            ],
            'replaceWith' => [
                'replaceWith',
                ['[CC]'],
                FieldMaskConfig::replace('[CC]'),
                'FieldMaskConfig::replace()',
            ],
        ];
    }

    /**
     * The README of version 1.0.0 builds its field rules with these methods.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('versionOneHelperProvider')]
    #[IgnoreDeprecations]
    public function testAHelperOfVersionOneNamesItsReplacement(
        string $helper,
        array $arguments,
        FieldMaskConfig $expected,
        string $replacement
    ): void {
        $this->expectUserDeprecationMessageMatches('/use ' . preg_quote($replacement, '/') . '/i');

        $this->assertEquals($expected, GdprProcessor::$helper(...$arguments));
    }
}

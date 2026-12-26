<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use ArrayObject;
use DateTimeImmutable;
use Ivuorinen\MonologGdprFilter\ArrayAccessor\DotArrayAccessor;
use Ivuorinen\MonologGdprFilter\ContextProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\HandledFields;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\ObjectMasker;
use JsonSerializable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestException;

/**
 * Field rules and callbacks that were skipped without a sign of it.
 *
 * Names and passwords have no pattern, so a rule that finds nothing leaves them in the log.
 */
#[CoversClass(MaskingOrchestrator::class)]
#[CoversClass(ContextProcessor::class)]
#[CoversClass(DotArrayAccessor::class)]
#[CoversClass(HandledFields::class)]
#[CoversClass(ObjectMasker::class)]
final class FieldRuleRegressionTest extends TestCase
{
    private const string SECRET = 'hunter2';

    /**
     * @param array<string, mixed> $context
     * @param array<string, FieldMaskConfig|string> $rules
     * @param array<string, callable(mixed): mixed> $callbacks
     * @param array<string, string> $typeMasks
     */
    private function logged(
        array $context,
        array $rules = [],
        array $callbacks = [],
        array $typeMasks = []
    ): string {
        $orchestrator = new MaskingOrchestrator(
            DefaultPatterns::get(),
            $rules,
            $callbacks,
            dataTypeMasks: $typeMasks
        );

        $masked = $orchestrator->processContext($context);

        return (string) json_encode($masked, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, array{object}>
     */
    public static function userObjectProvider(): array
    {
        $data = [TestConstants::CONTEXT_PASSWORD => self::SECRET, 'name' => 'Jane', 'id' => 7];

        return [
            'stdClass' => [(object) $data],
            'ArrayObject' => [new ArrayObject($data)],
            'public properties' => [
                new class (self::SECRET, 'Jane', 7) {
                    public function __construct(
                        public string $password,
                        public string $name,
                        public int $id
                    ) {}
                },
            ],
            'JsonSerializable' => [
                new class ($data) implements JsonSerializable {
                    /**
                     * @param array<string, int|string> $data
                     */
                    public function __construct(private readonly array $data)
                    {}

                    /**
                     * @return array<string, int|string>
                     */
                    #[\Override]
                    public function jsonSerialize(): array
                    {
                        return $this->data;
                    }
                },
            ],
        ];
    }

    #[DataProvider('userObjectProvider')]
    public function testRulesAndCallbacksReachIntoObjects(object $user): void
    {
        $before = json_encode($user);

        $this->assertSame(
            '{"user":{"name":"[NAME]","id":"id-7"},"list":[{"name":"J***","id":7}]}',
            $this->logged(
                ['user' => $user, 'list' => [$user]],
                [
                    TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove(),
                    TestConstants::FIELD_USER_NAME => FieldMaskConfig::replace('[NAME]'),
                    'list.0.password' => FieldMaskConfig::remove(),
                    'list.0.name' => FieldMaskConfig::regexMask('/(?<=J)\w+/', Mask::MASK_GENERIC),
                ],
                ['user.id' => static fn(mixed $id): string => 'id-' . $id]
            )
        );
        $this->assertSame($before, json_encode($user), 'the object of the application');
    }

    /**
     * Handlers may rely on the type of an object, so only a rule that finds something changes it.
     */
    #[DataProvider('userObjectProvider')]
    public function testAnObjectWithoutTheFieldStaysTheSameInstance(object $user): void
    {
        $orchestrator = new MaskingOrchestrator([], ['user.token' => FieldMaskConfig::remove()]);

        $this->assertSame(['user' => $user], $orchestrator->processContext(['user' => $user]));
    }

    public function testAMaskForObjectsStillReplacesTheWholeObject(): void
    {
        $logged = $this->logged(
            ['user' => new ArrayObject([TestConstants::CONTEXT_PASSWORD => 'x', 'name' => 'Jane'])],
            [TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove()],
            typeMasks: ['object' => Mask::MASK_OBJECT]
        );

        $this->assertStringContainsString(Mask::MASK_OBJECT, $logged);
        $this->assertStringNotContainsString('Jane', $logged);
    }

    /**
     * The patterns must not run on the result of a rule, in an object as little as in an array.
     */
    public function testTheResultOfARuleInAnObjectIsFinal(): void
    {
        $this->assertSame(
            '{"user":{"contact":"' . TestConstants::EMAIL_TEST . '"}}',
            $this->logged(
                ['user' => (object) ['contact' => 'x']],
                ['user.contact' => FieldMaskConfig::replace(TestConstants::EMAIL_TEST)]
            )
        );
    }

    /**
     * @return array<string, array{object}>
     */
    public static function objectWithoutItemsProvider(): array
    {
        // An exception with recorded arguments is always replaced
        $ignoreArguments = (string) ini_set('zend.exception_ignore_args', '1');
        $exception = new TestException('nothing to hide');
        ini_set('zend.exception_ignore_args', $ignoreArguments);

        return [
            'date' => [new DateTimeImmutable()],
            'exception' => [$exception],
            'text' => [new class implements JsonSerializable {
                #[\Override]
                public function jsonSerialize(): string
                {
                    return 'nothing to hide';
                }
            }],
        ];
    }

    /**
     * Formatters treat a date or an exception specially, and need the object for that.
     */
    #[DataProvider('objectWithoutItemsProvider')]
    public function testRulesDoNotTakeOtherObjectsApart(object $value): void
    {
        $orchestrator = new MaskingOrchestrator([], array_fill_keys(
            ['value.date', 'value.timezone', 'value.message', 'value.0'],
            Mask::MASK_GENERIC
        ));

        $this->assertSame(['value' => $value], $orchestrator->processContext(['value' => $value]));
    }

    public function testAnObjectThatCannotBeReadIsRedacted(): void
    {
        $broken = new class implements JsonSerializable {
            #[\Override]
            public function jsonSerialize(): never
            {
                throw new TestException('no data');
            }
        };

        $this->assertSame(
            '{"user":"' . Mask::MASK_REDACTED . '"}',
            $this->logged(
                ['user' => $broken],
                [TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove()]
            )
        );
        $this->assertSame(
            '{"user":"[U]"}',
            $this->logged(['user' => $broken], [
                TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove(),
                'user' => FieldMaskConfig::replace('[U]'),
                'other' => FieldMaskConfig::remove(),
            ]),
            'the rule for the object itself comes later'
        );
    }

    /**
     * The search for the field reads the object first. When only that fails, for example because a
     * connection was lost, the rule finds nothing, and the next read shows the field.
     */
    public function testAnObjectThatFailsOnTheFirstReadIsRedacted(): void
    {
        $user = new class implements JsonSerializable {
            private bool $isRead = false;

            /**
             * @return array<string, string>
             */
            #[\Override]
            public function jsonSerialize(): array
            {
                if (!$this->isRead) {
                    $this->isRead = true;

                    throw new TestException('connection lost');
                }

                return [TestConstants::CONTEXT_PASSWORD => 'hunter2'];
            }
        };

        $this->assertSame(
            '{"a":{"user":"' . Mask::MASK_REDACTED . '"}}',
            $this->logged(
                ['a' => ['user' => $user]],
                ['a.user.password' => FieldMaskConfig::remove()]
            )
        );
    }

    /**
     * "user" is not a parent of the field "user.email", so its mask still applies.
     */
    public function testAFlatKeyDoesNotProtectAnArrayFromItsMask(): void
    {
        $context = [TestConstants::FIELD_USER_EMAIL => 'x', 'user' => ['id' => 12345]];
        $expected = '{"' . TestConstants::FIELD_USER_EMAIL . '":"[E]","user":["[]"]}';
        $rules = [TestConstants::FIELD_USER_EMAIL => FieldMaskConfig::replace('[E]')];
        $callbacks = [TestConstants::FIELD_USER_EMAIL => static fn(): string => '[E]'];

        $this->assertSame($expected, $this->logged($context, $rules, [], ['array' => '[]']));
        $this->assertSame($expected, $this->logged($context, [], $callbacks, ['array' => '[]']));
    }

    /**
     * The rule saw one value, and the value of the next read was then logged without a check.
     */
    public function testARuleDoesNotLetALaterValueOfAnObjectThrough(): void
    {
        $rules = [
            [[TestConstants::FIELD_USER_NAME => FieldMaskConfig::useProcessorPatterns()], []],
            [[TestConstants::FIELD_USER_NAME => FieldMaskConfig::regexMask('/never/', '[X]')], []],
            [[], [TestConstants::FIELD_USER_NAME => static fn(mixed $value): mixed => $value]],
        ];

        foreach ([[], ['mail' => TestConstants::EMAIL_TEST]] as $others) {
            foreach ($rules as [$paths, $callbacks]) {
                $user = new class ($others) implements JsonSerializable {
                    private int $reads = 0;

                    /** @param array<string, string> $others */
                    public function __construct(private readonly array $others)
                    {
                    }

                    #[\Override]
                    public function jsonSerialize(): mixed
                    {
                        $name = $this->reads++ === 0 ? 'Jane' : TestConstants::EMAIL_ADMIN;

                        return ['name' => $name] + $this->others;
                    }
                };

                $masked = array_fill_keys(array_keys($others), Mask::MASK_EMAIL);
                $this->assertSame(
                    json_encode(['user' => ['name' => 'Jane'] + $masked]),
                    $this->logged(['user' => $user], $paths, $callbacks)
                );
            }
        }
    }

    /**
     * The mask for arrays replaced these arrays before rules reached into objects and to keys with a
     * dot. The other values in them must not appear because a rule finds something.
     *
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function arrayAroundAFieldProvider(): array
    {
        $user = (object) ['code' => self::SECRET, 'id' => 7];
        $json = new class implements JsonSerializable {
            /**
             * @return array<string, mixed>
             */
            #[\Override]
            public function jsonSerialize(): array
            {
                return [
                    'id' => 7,
                    'login' => ['code' => 'hunter2', 'pin' => 1234],
                ];
            }
        };

        return [
            'object in a list' => [['a' => [$user]], 'a.0.code', '{"a":["[]"]}'],
            'object deep in a list' => [
                ['a' => [['b' => $user, 'pin' => 1234]]],
                'a.0.b.code',
                '{"a":["[]"]}',
            ],
            'array in an object' => [['a' => $json], 'a.login.code', '{"a":{"id":7,"login":["[]"]}}'],
            'object in an object' => [
                ['a' => (object) ['b' => $user, 'id' => 7]],
                'a.b.code',
                '{"a":{"b":["[]"],"id":7}}',
            ],
            'key with a dot' => [['a' => ['b.code' => 'x', 'id' => 7]], 'a.b.code', '{"a":["[]"]}'],
            'parent with a dot' => [
                ['a.b' => ['code' => 'x', 'id' => 7]],
                'a.b.code',
                '{"a.b":["[]"]}',
            ],
            'key with a dot in an object' => [
                ['a' => (object) ['b.code' => 'x', 'id' => 7]],
                'a.b.code',
                '{"a":{"b.code":"[P]","id":7}}',
            ],
            'both keys' => [
                ['a' => ['b.code' => 'x', 'b' => ['code' => 'y', 'id' => 7]]],
                'a.b.code',
                '{"a":{"b.code":"[P]","b":{"code":"[P]","id":7}}}',
            ],
            // Rules have always led here, so the rule still decides about the array
            'object as the field' => [['a' => [$user, 5]], 'a.0', '{"a":["[P]",5]}'],
            'object at the top' => [['a' => $user], 'a.code', '{"a":{"code":"[P]","id":7}}'],
            'array only' => [['a' => [(array) $user]], 'a.0.code', '{"a":[{"code":"[P]","id":7}]}'],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('arrayAroundAFieldProvider')]
    public function testARuleDoesNotUncoverAnArrayThatItsMaskHides(
        array $context,
        string $path,
        string $expected
    ): void {
        $rules = [$path => FieldMaskConfig::replace('[P]')];
        $callbacks = [$path => static fn(): string => '[P]'];

        $this->assertSame($expected, $this->logged($context, $rules, [], ['array' => '[]']));
        $this->assertSame($expected, $this->logged($context, [], $callbacks, ['array' => '[]']));
    }

    /**
     * Two rules can lead into the same list. One of them passes no object, so the list stays, and
     * the result of the other one stays too.
     */
    public function testAListWithAnArrayAndAnObjectKeepsBothResults(): void
    {
        $user = ['code' => self::SECRET, 'tags' => [5]];
        $rules = array_fill_keys(['a.0.code', 'a.1.code'], FieldMaskConfig::replace('[P]'));

        foreach (['[]' => '["[]"]', 'recursive' => '[0]'] as $mask => $tags) {
            $item = '{"code":"[P]","tags":' . $tags . '}';
            $context = ['a' => [$user, new ArrayObject($user)]];
            $types = ['array' => $mask, 'integer' => '0', 'string' => '[S]'];
            $expected = '{"a":[' . $item . ',' . $item . ']}';

            $this->assertSame($expected, $this->logged($context, $rules, [], $types));
            $this->assertSame($expected, $this->logged($context, array_reverse($rules), [], $types));
        }
    }

    /**
     * The "recursive" mask does not replace an array, so the result of a rule inside must stay.
     */
    public function testTheRecursiveMaskKeepsTheResultOfARuleForAnObject(): void
    {
        $this->assertSame(
            '{"a":[{"code":"[P]","id":0}]}',
            $this->logged(
                ['a' => [(object) ['code' => self::SECRET, 'id' => 7]]],
                ['a.0.code' => FieldMaskConfig::replace('[P]')],
                [],
                ['array' => 'recursive', 'integer' => '0', 'string' => '[S]']
            )
        );
    }

    /**
     * A field that is handled as a whole stays as it is, whatever happens to its parts.
     */
    public function testTheResultOfACallbackForAnArrayIsFinal(): void
    {
        $this->assertSame(
            '{"user":{"id":1,"' . TestConstants::CONTEXT_EMAIL . '":"[E]"}}',
            $this->logged(['user' => 'x'], [], [
                'user' => static fn(): array => ['id' => 1, TestConstants::CONTEXT_EMAIL => 'x'],
                TestConstants::FIELD_USER_EMAIL => static fn(): string => '[E]',
            ], ['integer' => '0'])
        );
        $this->assertSame(
            '{"user":{"id":1}}',
            $this->logged(
                ['user' => [TestConstants::CONTEXT_EMAIL => 'x']],
                [TestConstants::FIELD_USER_EMAIL => FieldMaskConfig::replace('[E]')],
                ['user' => static fn(): array => ['id' => 1]],
                ['integer' => '0']
            ),
            'the rule for a part comes first'
        );
    }

    /**
     * OpenTelemetry and ECS keep keys with dots inside "attributes" or "labels".
     *
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function dottedKeyProvider(): array
    {
        $secret = self::SECRET;

        return [
            'inside an array' => [
                'attributes.user.password',
                ['attributes' => [TestConstants::FIELD_USER_PASSWORD => $secret, 'a' => 1]],
                '{"attributes":{"' . TestConstants::FIELD_USER_PASSWORD . '":"[X]","a":1}}',
            ],
            'parent with a dot' => [
                'user.profile.password',
                ['user.profile' => [TestConstants::CONTEXT_PASSWORD => $secret]],
                '{"user.profile":{"' . TestConstants::CONTEXT_PASSWORD . '":"[X]"}}',
            ],
            'in an object' => [
                'attributes.user.password',
                ['attributes' => (object) [TestConstants::FIELD_USER_PASSWORD => $secret]],
                '{"attributes":{"' . TestConstants::FIELD_USER_PASSWORD . '":"[X]"}}',
            ],
            'every notation at once' => [
                'a.b.c',
                [
                    'a' => ['b.c' => $secret, 'b' => ['c' => $secret]],
                    'a.b' => ['c' => $secret],
                    'a.b.c' => $secret,
                ],
                '{"a":{"b.c":"[X]","b":{"c":"[X]"}},"a.b":{"c":"[X]"},"a.b.c":"[X]"}',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('dottedKeyProvider')]
    public function testARuleFindsKeysWithDotsAtEveryLevel(
        string $path,
        array $context,
        string $expected
    ): void {
        $rule = FieldMaskConfig::replace('[X]');
        $callback = static fn(): string => '[X]';
        $this->assertSame($expected, $this->logged($context, [$path => $rule]));
        $this->assertSame($expected, $this->logged($context, [], [$path => $callback]));
        $this->assertStringNotContainsString(
            self::SECRET,
            $this->logged($context, [$path => FieldMaskConfig::remove()])
        );
    }

    /**
     * Null blanks a field. It counted as "no change" when the path also had a rule.
     */
    public function testACallbackThatReturnsNullBlanksTheFieldWithAndWithoutARule(): void
    {
        $callbacks = [TestConstants::FIELD_USER_NAME => static fn(): null => null];
        $context = ['user' => ['name' => 'Jane']];

        $this->assertSame('{"user":{"name":null}}', $this->logged($context, [], $callbacks));
        $this->assertSame(
            '{"user":{"name":null}}',
            $this->logged(
                $context,
                [TestConstants::FIELD_USER_NAME => FieldMaskConfig::replace('[NAME]')],
                $callbacks
            )
        );
    }

    public function testAFailingCallbackDoesNotStopTheNextOne(): void
    {
        $this->assertSame(
            '{"a":"' . Mask::MASK_REDACTED . '","b":"[B]"}',
            $this->logged(['a' => 'Jane', 'b' => 'Smith'], [], [
                'a' => static fn(): never => throw new TestException('broken'),
                'b' => static fn(): string => '[B]',
            ])
        );
    }

    /**
     * An item can be a reference to a variable of the application, at any level.
     */
    public function testRulesDoNotChangeDataBehindReferences(): void
    {
        $inner = [TestConstants::CONTEXT_PASSWORD => self::SECRET, 'name' => 'Jane'];
        $user = ['login' => &$inner];
        $context = ['user' => &$user, 'other' => 'x'];
        $rules = [
            'user.login.password' => FieldMaskConfig::remove(),
            'user.login.name' => FieldMaskConfig::replace('[NAME]'),
        ];

        $this->assertSame(
            '{"user":{"login":{"name":"[NAME]"}},"other":"x"}',
            $this->logged($context, $rules)
        );
        $this->assertSame(
            [TestConstants::CONTEXT_PASSWORD => self::SECRET, 'name' => 'Jane'],
            $inner
        );
        $this->assertSame(['login' => $inner], $user);
    }

    public function testTheProcessorAppliesRulesToObjectsInARecord(): void
    {
        $processor = new GdprProcessor(
            DefaultPatterns::get(),
            [TestConstants::FIELD_USER_PASSWORD => FieldMaskConfig::remove()]
        );
        $user = (object) [TestConstants::CONTEXT_PASSWORD => self::SECRET, 'id' => 1];
        $context = ['user' => $user];

        $this->assertEquals(
            ['user' => (object) ['id' => 1]],
            $processor->getOrchestrator()->process('x', $context)['context']
        );
    }
}

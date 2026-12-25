<?php

declare(strict_types=1);

namespace Tests;

use ArrayObject;
use DateTimeImmutable;
use Error;
use Fiber;
use FiberError;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\ObjectMasker;
use JsonSerializable;
use LogicException;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Stringable;

/**
 * Objects are judged by what a formatter writes, because that is where they used to leak.
 */
#[CoversClass(ObjectMasker::class)]
final class ObjectMaskerTest extends TestCase
{
    use TestHelpers;

    private function mask(mixed $value): mixed
    {
        $processor = new GdprProcessor(DefaultPatterns::get());

        return $processor($this->createLogRecord(context: ['value' => $value]))->context['value'];
    }

    /**
     * @return array<string, array{object}>
     */
    public static function leakingObjectProvider(): array
    {
        $email = TestConstants::EMAIL_TEST;

        return [
            'stdClass' => [(object) ['profile' => [TestConstants::CONTEXT_EMAIL => $email]]],
            'public property' => [new class ($email) {
                public function __construct(
                    public string $email
                ) {}
            }],
            'JsonSerializable' => [new class ($email) implements JsonSerializable {
                public function __construct(
                    private readonly string $email
                ) {}

                /** @return array<string, string> */
                #[\Override]
                public function jsonSerialize(): array
                {
                    return [TestConstants::CONTEXT_EMAIL => $this->email];
                }
            }],
            'Stringable' => [new class ($email) implements Stringable {
                public function __construct(
                    private readonly string $email
                ) {}

                #[\Override]
                public function __toString(): string
                {
                    return 'user ' . $this->email;
                }
            }],
            'exception' => [new RuntimeException("Duplicate entry '" . $email . "'")],
            'error' => [new Error('No user ' . $email)],
            'previous exception' => [
                new LogicException('Failed', 3, new RuntimeException('No user ' . $email)),
            ],
        ];
    }

    #[DataProvider('leakingObjectProvider')]
    public function testFormattedObjectHoldsTheMaskInsteadOfTheValue(object $object): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());
        $record = $this->createLogRecord(context: ['value' => $object]);
        $formatter = new LineFormatter();

        // Guard the guard: without the processor the formatter must write the value
        $this->assertStringContainsString(TestConstants::EMAIL_TEST, $formatter->format($record));

        $masked = $processor($record);
        $this->assertStringContainsString(MaskConstants::MASK_EMAIL, $formatter->format($masked));

        foreach ([$formatter, new JsonFormatter()] as $anyFormatter) {
            $this->assertStringNotContainsString(
                TestConstants::EMAIL_TEST,
                $anyFormatter->format($masked)
            );
        }
    }

    public function testObjectsWithoutSensitiveDataKeepTheirIdentity(): void
    {
        // An exception with recorded arguments is always replaced
        $ignoreArguments = (string) ini_set('zend.exception_ignore_args', '1');
        $exception = new RuntimeException('Connection refused');
        ini_set('zend.exception_ignore_args', $ignoreArguments);

        $objects = [
            new DateTimeImmutable(TestConstants::DOB),
            Level::Info,
            $exception,
            new ArrayObject(['a' => 1]),
            (object) ['a' => 1.0],
            strlen(...),
        ];

        foreach ($objects as $object) {
            $this->assertSame($object, $this->mask($object));
        }
    }

    /**
     * Error trackers look for a Throwable in the context and group events by class and position.
     */
    public function testAMaskedExceptionKeepsItsClassAndDetails(): void
    {
        $previous = new RuntimeException('No user ' . TestConstants::EMAIL_TEST, 7);
        $original = new TestException('Failed for ' . TestConstants::EMAIL_TEST, 5, $previous);

        $masked = $this->mask($original);

        $this->assertInstanceOf(TestException::class, $masked);
        $this->assertNotSame($original, $masked);
        $this->assertSame('Failed for ' . MaskConstants::MASK_EMAIL, $masked->getMessage());
        $this->assertSame(5, $masked->getCode());
        $this->assertSame($original->getFile(), $masked->getFile());
        $this->assertSame($original->getLine(), $masked->getLine());
        $this->assertSame(
            array_column($original->getTrace(), 'function'),
            array_column($masked->getTrace(), 'function')
        );
        $this->assertInstanceOf(RuntimeException::class, $masked->getPrevious());
        $this->assertSame(
            'No user ' . MaskConstants::MASK_EMAIL,
            $masked->getPrevious()->getMessage()
        );

        // The caller's exception may still be rethrown or rendered, so it must not change
        $this->assertSame('Failed for ' . TestConstants::EMAIL_TEST, $original->getMessage());
    }

    /**
     * getTraceAsString() prints the start of string arguments when PHP records them.
     */
    public function testArgumentsAreRemovedFromTheTraceOfAMaskedException(): void
    {
        $ignore = (string) ini_set('zend.exception_ignore_args', '0');
        $length = (string) ini_set('zend.exception_string_param_max_len', '15');

        try {
            $original = $this->failFor('a@b.example');
            $masked = $this->mask($original);

            $this->assertInstanceOf(RuntimeException::class, $masked);
            $this->assertStringContainsString('a@b.example', $original->getTraceAsString());
            $this->assertStringNotContainsString('a@b.example', $masked->getTraceAsString());
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
            ini_set('zend.exception_string_param_max_len', $length);
        }
    }

    private function failFor(string $secret): RuntimeException
    {
        return new RuntimeException('Failed after ' . strlen($secret) . ' characters');
    }

    public function testAnObjectThatCannotBeReadIsRedacted(): void
    {
        $object = new class implements JsonSerializable {
            #[\Override]
            public function jsonSerialize(): never
            {
                throw new LogicException('broken');
            }
        };

        $this->assertSame(MaskConstants::MASK_REDACTED, $this->mask($object));
    }

    public function testAnObjectThatRefersToItselfIsStillMasked(): void
    {
        $object = new stdClass();
        $object->self = $object;
        $object->email = TestConstants::EMAIL_TEST;

        $masked = $this->mask($object);

        $this->assertInstanceOf(stdClass::class, $masked);
        $this->assertSame(MaskConstants::MASK_EMAIL, $masked->email ?? null);
    }

    /**
     * PHP does not create a copy of this exception. Its data is written in place of the exception.
     */
    public function testAnExceptionThatCannotBeCopiedIsReplacedByItsMaskedData(): void
    {
        $error = null;
        try {
            new Fiber(static fn(): int => 1)->resume();
        } catch (FiberError $error) {
            // PHP itself has to create it
        }

        $this->assertInstanceOf(FiberError::class, $error);
        $processor = new GdprProcessor(['/fiber/' => MaskConstants::MASK_GENERIC]);
        $masked = $processor($this->createLogRecord(context: ['value' => $error]));

        $this->assertSame([
            'class' => FiberError::class,
            TestConstants::FIELD_MESSAGE => 'Cannot resume a ' . MaskConstants::MASK_GENERIC
                . ' that is not suspended',
            'code' => 0,
            'file' => __FILE__ . ':' . $error->getLine(),
        ], $masked->context['value']);
    }

    public function testAnObjectThatIsWrittenAsANumberIsKept(): void
    {
        $object = new class implements JsonSerializable {
            #[\Override]
            public function jsonSerialize(): int
            {
                return 5;
            }
        };

        $this->assertSame($object, $this->mask($object));
    }
}

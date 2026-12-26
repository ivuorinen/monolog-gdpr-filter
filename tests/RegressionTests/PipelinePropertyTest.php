<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use ArrayObject;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\TestException;
use Tests\TestHelpers;

/**
 * Guarantees of the pipeline, checked with records that nobody thought of.
 *
 * Every record holds random values of the supported types between random text, as message, array,
 * object, exception and JSON. The seed is fixed, so a failure can be repeated.
 */
#[CoversClass(GdprProcessor::class)]
#[CoversClass(DefaultPatterns::class)]
final class PipelinePropertyTest extends TestCase
{
    use TestHelpers;

    private const int RECORDS = 400;

    private const array WORDS = [
        'user', 'logged in', 'GET 200', 'failed:', 'päivää', '[info]', '{', '}', '"', '\\', '(',
        ')', 'a::b', "line\nbreak", Mask::MASK_GENERIC, "\xC3\x28", 'id=7', '=>', '€', "tab\t",
        '\\u0040', '{"a":', '["', '\'', '<b>',
    ];

    /**
     * Never empty: two numbers without anything between them are one number to every reader.
     */
    private const array SEPARATORS = [
        ' ', ', ', "\n", ' = ', '; ', '|', '>', '"', '(', '\'', '_', '\\n',
    ];

    private const array TYPES = [
        'address', 'HETU', 'card', 'IBAN', 'SSN', 'number', 'IPv4', 'IPv6', 'MAC', 'token',
    ];

    private Randomizer $random;

    /**
     * @var array<string, string> Generated value => its type
     */
    private array $secrets = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->random = new Randomizer(new Xoshiro256StarStar(1));
    }

    public function testNoSensitiveValueIsReadableAndMaskingIsStable(): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());
        $another = new GdprProcessor(DefaultPatterns::get());

        for ($i = 0; $i < self::RECORDS; $i++) {
            $this->secrets = [];
            $record = $this->createLogRecord($this->text(), [
                'a' => $this->value(0),
                'b.c' => $this->value(1),
            ])->with(extra: ['e' => $this->value(2)]);
            $input = $this->format($record);

            $masked = $processor($record);
            $output = $this->format($masked);

            $this->assertSame($input, $this->format($record), 'The input was changed');
            $this->assertSame(
                $output,
                $this->format($another($record)),
                'Another processor gives another result'
            );
            $this->assertSame($output, $this->format($processor($masked)), 'Not stable');

            foreach ($this->secrets as $secret => $type) {
                $this->assertStringNotContainsString(
                    (string) $secret,
                    $output,
                    $type . ' is readable'
                );
            }
        }
    }

    /**
     * Write a record in both common formats, with exceptions and their traces.
     */
    private function format(LogRecord $record): string
    {
        return (new JsonFormatter())->format($record)
            . (new LineFormatter(null, null, true, true, true))->format($record);
    }

    /**
     * @template T
     * @param non-empty-array<T> $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[$this->random->pickArrayKeys($items, 1)[0]];
    }

    private function digits(int $length): string
    {
        return $this->random->getBytesFromString('0123456789', $length);
    }

    /**
     * @return array{int, int}
     */
    private function numbers(int $maximum): array
    {
        return [$this->random->getInt(1, $maximum), $this->random->getInt(1, $maximum)];
    }

    private function secret(): string
    {
        $type = $this->pick(self::TYPES);
        $value = match ($type) {
            'address' => $this->pick(['anna', 'j.doe', 'a+tag', 'jörg']) . $this->digits(3) . '@'
                . $this->pick(['example.net', 'mail.example.org', 'ex-ample.fi', 'yhtiö.fi']),
            'HETU' => sprintf('%02d', $this->random->getInt(1, 28))
                . sprintf('%02d', $this->random->getInt(1, 12)) . $this->digits(2)
                . $this->pick(['-', 'A', 'B', 'Y', "\u{2013}"]) . $this->digits(3)
                . $this->pick(['1', '9', 'A', 'T', 'y']),
            'card' => $this->pick([
                '4' . $this->digits(15),
                '37' . $this->digits(13),
                '4' . $this->digits(3) . str_repeat(' ' . $this->digits(4), 3),
            ]),
            'IBAN' => $this->pick([
                'FI' . $this->digits(16),
                'DE' . $this->digits(20),
                'gb29nwbk' . $this->digits(14),
            ]),
            'SSN' => $this->digits(3) . '-' . $this->digits(2) . '-' . $this->digits(4),
            'number' => $this->pick(['+358 4', '+44 (0)2', '+49-15', '+1.555.2']) . $this->digits(1)
                . $this->pick([' ', '-']) . $this->digits(3)
                . $this->pick([' ', '-']) . $this->digits(4),
            'IPv4' => sprintf('10.%d.%d.7', ...$this->numbers(255)),
            'IPv6' => sprintf('2001:db8:%x::%x', ...$this->numbers(65535)),
            'MAC' => implode(':', str_split(bin2hex($this->random->getBytes(6)), 2)),
            'token' => $this->pick(['Bearer ', 'bearer ']) . 'a1'
                . bin2hex($this->random->getBytes(12)),
        };
        $this->secrets[$value] = $type;

        return $value;
    }

    private function text(): string
    {
        $text = $this->pick(self::WORDS);

        for ($parts = $this->random->getInt(1, 4); $parts > 0; $parts--) {
            $text .= $this->random->getInt(0, 1) === 0
                ? ' ' . $this->pick(self::WORDS) . ' '
                : $this->pick(self::SEPARATORS) . $this->secret() . $this->pick(self::SEPARATORS);
        }

        return $text;
    }

    private function value(int $depth): mixed
    {
        $next = $depth + 1;
        $flags = JSON_INVALID_UTF8_SUBSTITUTE;

        return match ($this->random->getInt(0, $depth > 3 ? 4 : 9)) {
            0, 1 => $this->text(),
            2 => json_encode(['k' => $this->text(), 'n' => 1.0], $flags | JSON_PRETTY_PRINT),
            3 => json_encode(['deep' => json_encode([$this->text()], $flags)], $flags),
            4 => new TestException($this->text(), 0, new TestException($this->text())),
            5 => (object) ['p' => $this->value($next)],
            6 => new ArrayObject(['p' => $this->value($next), 'q' => [$this->text()]]),
            // JSON that was cut, so that nothing can decode it
            7 => substr((string) json_encode(['x' => $this->text(), 'y' => 1], $flags), 0, -3),
            default => [
                'a' => $this->value($next),
                'x.y' => $this->value($next),
                3 => $this->text(),
            ],
        };
    }
}

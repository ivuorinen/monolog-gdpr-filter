<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use Ivuorinen\MonologGdprFilter\DefaultPatterns;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;

/**
 * Notations of supported values that the default patterns missed, and text that has to stay.
 *
 * Each of these reached the log in clear text although the documentation lists its type.
 */
#[CoversClass(DefaultPatterns::class)]
#[CoversClass(GdprProcessor::class)]
final class DetectionGapRegressionTest extends TestCase
{
    private const string JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl';

    /**
     * @return array<string, array{string, string}>
     */
    public static function missedValueProvider(): array
    {
        $space = "\u{A0}";

        return [
            // An underscore or a letter next to the value
            'HETU in a file name' => ['a_131052-308T.pdf', 'a_' . Mask::MASK_HETU . '.pdf'],
            'card in a cache key' => [
                'miss user_4111111111111111_profile',
                'miss user_' . Mask::MASK_CC . '_profile',
            ],
            'SSN in a key' => ['ssn_123-45-6789', 'ssn_' . Mask::MASK_USSSN],
            'IBAN in a key' => ['hit iban_DE89370400440532013000', 'hit iban_' . Mask::MASK_IBAN],
            'IPv4 in a key' => ['ip_192.168.1.100_x', 'ip_***IPv4***_x'],
            'IPv6 before a colon' => ['2001:db8::1: refused', '***IPv6***: refused'],
            'date in a key' => ['dob_1980-05-12', 'dob_' . Mask::MASK_DOB],

            // Text with escape sequences, such as a response body that was cut
            'HETU after an escaped line break' => [
                '{"note":"Customer:\n131052-308T\nCard:\t4111111111111111\r\n123-45-6789", (cut)',
                '{"note":"Customer:\n' . Mask::MASK_HETU . '\nCard:\t' . Mask::MASK_CC . '\r\n'
                    . Mask::MASK_USSSN . '", (cut)',
            ],

            // Percent-encoding, as in the URL that HTTP client exceptions quote
            'encoded email' => [
                'GET https://api.example.org/users?email=john.doe%40example.com failed',
                'GET https://api.example.org/users?email=' . Mask::MASK_EMAIL . ' failed',
            ],
            'encoded phone' => ['?tel=%2B358401234567&x', '?tel=' . Mask::MASK_PHONE . '&x'],

            // Letters outside ASCII
            'email with an umlaut' => ['to jörg.müller@example.com', 'to ' . Mask::MASK_EMAIL],
            'email at an IDN' => ['to matti@yhtiö.fi now', 'to ' . Mask::MASK_EMAIL . ' now'],

            'two joined addresses' => [
                'to john@example.com_jane@example.com',
                'to ' . Mask::MASK_EMAIL . Mask::MASK_EMAIL,
            ],

            // Authentication schemes are case-insensitive
            'lower case bearer' => ['auth: bearer ' . self::JWT, 'auth: ' . Mask::MASK_TOKEN],
            'upper case bearer' => ['BEARER ' . self::JWT, Mask::MASK_TOKEN],
            'bearer with two spaces' => ['Bearer  ' . self::JWT, Mask::MASK_TOKEN],

            // Phone notations
            'parentheses' => ['tel +1 (555) 123-4567.', 'tel ' . Mask::MASK_PHONE . '.'],
            'trunk zero' => ['tel +44 (0)20 7946 0958', 'tel ' . Mask::MASK_PHONE],
            'trunk zero without a space' => ['tel +358 (0)40 123 4567', 'tel ' . Mask::MASK_PHONE],
            'dots' => ['tel +1.555.123.4567', 'tel ' . Mask::MASK_PHONE],
            'slashes' => ['tel +358/40/1234567', 'tel ' . Mask::MASK_PHONE],
            'long subscriber number' => ['tel +55 11 91234-5678', 'tel ' . Mask::MASK_PHONE],
            'groups after a long one' => ['tel +86 1381234 5678', 'tel ' . Mask::MASK_PHONE],
            'no-break spaces' => [
                "tel +358{$space}40{$space}1234567",
                'tel ' . Mask::MASK_PHONE,
            ],

            // Lower case
            'lower case HETU' => ['id 131052-308t', 'id ' . Mask::MASK_HETU],
            'lower case Finnish IBAN' => ['to fi2112345600000785', 'to ' . Mask::MASK_IBAN],
            'lower case IBAN' => ['to de89370400440532013000', 'to ' . Mask::MASK_IBAN],
            'lower case IBAN with a bank code' => [
                'to gb29nwbk60161331926819',
                'to ' . Mask::MASK_IBAN,
            ],
            'lower case NI number' => ['ni ab123456c', 'ni ' . Mask::MASK_UKNI],

            // Separators that word processors and web pages insert
            'HETU with an en dash' => ["id 131052\u{2013}308T", 'id ' . Mask::MASK_HETU],
            'HETU with a no-break hyphen' => ["id 131052\u{2011}308T", 'id ' . Mask::MASK_HETU],
            'SSN with an en dash' => ["ssn 123\u{2013}45\u{2013}6789", 'ssn ' . Mask::MASK_USSSN],
            'card with no-break spaces' => [
                "card 4111{$space}1111{$space}1111{$space}1111",
                'card ' . Mask::MASK_CC,
            ],
            'IBAN with no-break spaces' => [
                "to FI21{$space}1234{$space}5600{$space}0007{$space}85",
                'to ' . Mask::MASK_IBAN,
            ],
            'foreign IBAN with no-break spaces' => [
                "to DE89{$space}3704{$space}0044{$space}0532{$space}0130{$space}00",
                'to ' . Mask::MASK_IBAN,
            ],
            'grouped NI number' => ['ni AB 12 34 56 C', 'ni ' . Mask::MASK_UKNI],

            // A birth date in the form in which Laravel models serialize dates
            'midnight in UTC' => ['born 1980-05-12T00:00:00.000000Z', 'born ' . Mask::MASK_DOB],
            'midnight with an offset' => [
                'born 1980-05-12T00:00:00+02:00',
                'born ' . Mask::MASK_DOB,
            ],

            // A number inside a longer value must not hide a part of it only
            'card number in an email' => [
                'to alice_4111111111111111@example.com now',
                'to ' . Mask::MASK_EMAIL . ' now',
            ],
            'HETU in an email' => [
                'to alice.131052-308T@example.com now',
                'to ' . Mask::MASK_EMAIL . ' now',
            ],
            'card number in a token' => [
                'auth Bearer abcdefghij_4111111111111111_klmnopqrst',
                'auth ' . Mask::MASK_TOKEN,
            ],
            'card number in a lower case token' => [
                'auth bearer abcdefghij-4111111111111111-klmnopqrst',
                'auth ' . Mask::MASK_TOKEN,
            ],
            'grouped card number before an email' => [
                'to 4111 1111 1111 1111_jane@example.com',
                'to ' . Mask::MASK_EMAIL,
            ],
            'two numbers in an email' => [
                'to 4111111111111111.a.131052-308T%40example.com',
                'to ' . Mask::MASK_EMAIL,
            ],
            'secret key after an email' => [
                'to jane@example.com.sk_test_' . 'abcdefghijklmnop',
                'to ' . Mask::MASK_EMAIL . '.' . Mask::MASK_APIKEY,
            ],

            // Next to a letter outside ASCII, where \b depended on the locale
            'SSN after a letter with a tilde' => ['Tõ123-45-6789', 'Tõ' . Mask::MASK_USSSN],
        ];
    }

    #[DataProvider('missedValueProvider')]
    public function testEveryNotationOfASupportedValueIsMasked(string $text, string $expected): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());

        $this->assertSame($expected, $processor->maskMessage($text));
        $this->assertSame($expected, $processor->regExpMessage($expected), 'second pass');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ordinaryTextProvider(): array
    {
        return [
            'price change' => ['price +10.50 -3.20'],
            'load average' => ['load average +0.52 0.58 0.59'],
            'build metadata' => ['release v1.2.3+20261225101010'],
            'the word bearer' => ['The bearer certificate was accepted'],
            'percentage before a domain' => ['50%40 done.now'],
            'event time' => ['started 2026-12-25T10:15:00Z'],
            'constant' => ['HTTP_200_OK and E_1234_FAIL'],
            'words after a short code' => ['be21 this will then mask some more text'],
            'lower case units' => ['at 12 34 56 a clock'],
            'span id' => ['span ae12f0c49b7d3e58'],
            'digest' => ['etag de12f0c49b7d3e58ae12f0c49b7d3e58'],
            'version' => ['php 8.4.12 on linux 6.8.0-147'],
            'hashtag' => ['build #12345 passed in 3.5 s'],
        ];
    }

    #[DataProvider('ordinaryTextProvider')]
    public function testOrdinaryTextStaysReadable(string $text): void
    {
        $this->assertSame($text, new GdprProcessor(DefaultPatterns::get())->maskMessage($text));
    }

    /**
     * A status code after a number belongs to the message, not to the number.
     */
    public function testTheTextAfterAPhoneNumberStaysReadable(): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());

        $this->assertSame(
            'sent to ' . Mask::MASK_PHONE . ' 200 OK',
            $processor->maskMessage('sent to +358401234567 200 OK')
        );
        $this->assertSame(
            'sent to ' . Mask::MASK_PHONE . ' 200 OK',
            $processor->maskMessage('sent to ' . TestConstants::PHONE_INTL . ' 200 OK')
        );
    }

    /**
     * Languages without spaces continue directly after an address.
     */
    public function testTheTextAroundAnEmailInJapaneseStaysReadable(): void
    {
        $this->assertSame(
            'メールは' . Mask::MASK_EMAIL . 'です',
            new GdprProcessor(DefaultPatterns::get())
                ->maskMessage('メールは' . TestConstants::EMAIL_TEST . 'です')
        );
    }

    /**
     * Without the JIT the search started again at every character: 40 KB took 0.7 seconds.
     */
    public function testLongTextWithoutAnEmailTakesLinearTimeWithoutJit(): void
    {
        $jit = (string) ini_set('pcre.jit', '0');

        try {
            $email = array_search(Mask::MASK_EMAIL, DefaultPatterns::get(), true);
            $this->assertIsString($email);
            // The added group makes PHP compile the pattern again, without the JIT
            $email = '/(?:)' . substr($email, 1);
            $start = microtime(true);
            $this->assertSame(0, preg_match($email, str_repeat('a.', 40000) . ' @'));
            $this->assertLessThan(1.0, microtime(true) - $start);
        } finally {
            ini_set('pcre.jit', $jit);
        }
    }
}

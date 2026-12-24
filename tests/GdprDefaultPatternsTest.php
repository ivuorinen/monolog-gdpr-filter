<?php

declare(strict_types=1);

namespace Tests;

use Tests\TestConstants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\DefaultPatterns;

/**
 * GDPR Default Patterns Test
 *
 * @api
 */
#[CoversClass(FieldMaskConfig::class)]
#[CoversMethod(DefaultPatterns::class, 'get')]
class GdprDefaultPatternsTest extends TestCase
{
    public function testPatternIban(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        // Finnish IBAN with spaces
        $iban = TestConstants::IBAN_FI;
        $masked = $processor->maskMessage($iban);
        $this->assertSame(MaskConstants::MASK_IBAN, $masked);
        // Finnish IBAN without spaces
        $ibanWithoutSpaces = TestConstants::IBAN_FI_COMPACT;
        $this->assertSame(MaskConstants::MASK_IBAN, $processor->maskMessage($ibanWithoutSpaces));
        $this->assertNotSame($ibanWithoutSpaces, $processor->maskMessage($ibanWithoutSpaces));

        // Edge: not an IBAN
        $notIban = 'FI21 1234 5600 000 85A';
        $this->assertSame($notIban, $processor->maskMessage($notIban));
    }

    public function testPatternPhone(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $phone = TestConstants::PHONE_INTL;
        $masked = $processor->maskMessage($phone);
        $this->assertSame(MaskConstants::MASK_PHONE, $masked);
        // Edge: not a phone
        $notPhone = 'Call me maybe';
        $this->assertSame($notPhone, $processor->maskMessage($notPhone));
    }

    public function testPatternUsSsn(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $ssn = TestConstants::SSN_US;
        $masked = $processor->maskMessage($ssn);
        $this->assertSame(MaskConstants::MASK_USSSN, $masked);
        // Edge: not a SSN
        $notSsn = '123456789';
        $this->assertSame($notSsn, $processor->maskMessage($notSsn));
    }

    public function testPatternDob(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $dob1 = TestConstants::DOB;
        $dob2 = '31/12/1990';
        $masked1 = $processor->maskMessage($dob1);
        $masked2 = $processor->maskMessage($dob2);
        $this->assertSame(MaskConstants::MASK_DOB, $masked1);
        $this->assertSame(MaskConstants::MASK_DOB, $masked2);
        // Edge: not a DOB
        $notDob = '1990/31/12';
        $this->assertSame($notDob, $processor->maskMessage($notDob));
    }

    public function testPatternPassport(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $passport = TestConstants::PASSPORT;
        $masked = $processor->maskMessage($passport);
        $this->assertSame(MaskConstants::MASK_PASSPORT, $masked);
        // Edge: too short
        $notPassport = 'A1234';
        $this->assertSame($notPassport, $processor->maskMessage($notPassport));
    }


    public function testPatternCreditCard(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $cc1 = '4111 1111 1111 1111'; // Visa
        $cc2 = '5500-0000-0000-0004'; // MasterCard
        $cc3 = '340000000000009'; // Amex (15 digits)
        $cc4 = '6011000000000004'; // Discover
        $masked1 = $processor->maskMessage($cc1);
        $masked2 = $processor->maskMessage($cc2);
        $masked3 = $processor->maskMessage($cc3);
        $masked4 = $processor->maskMessage($cc4);
        $this->assertSame(MaskConstants::MASK_CC, $masked1);
        $this->assertSame(MaskConstants::MASK_CC, $masked2);
        $this->assertSame(MaskConstants::MASK_CC, $masked3);
        $this->assertSame(MaskConstants::MASK_CC, $masked4);
        // Edge: not a CC
        $notCc = '1234 5678 9012';
        $this->assertSame($notCc, $processor->maskMessage($notCc));
    }

    public function testPatternBearerToken(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $token = 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9';
        $masked = $processor->maskMessage($token);
        $this->assertSame(MaskConstants::MASK_TOKEN, $masked);
        // Edge: not a token
        $notToken = 'bearer token';
        $this->assertSame($notToken, $processor->maskMessage($notToken));
    }

    public function testPatternApiKey(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $apiKey = 'sk_test_4eC39HqLyjWDarj';
        $masked = $processor->maskMessage($apiKey);
        $this->assertSame(MaskConstants::MASK_APIKEY, $masked);
        // Edge: short string
        $notApiKey = 'shortkey';
        $this->assertSame($notApiKey, $processor->maskMessage($notApiKey));
    }

    public function testPatternMac(): void
    {
        $patterns = DefaultPatterns::get();
        $processor = new GdprProcessor($patterns);
        $mac = '00:1A:2B:3C:4D:5E';
        $masked = $processor->maskMessage($mac);
        $this->assertSame(MaskConstants::MASK_MAC, $masked);
        $mac2 = '00-1A-2B-3C-4D-5E';
        $masked2 = $processor->maskMessage($mac2);
        $this->assertSame(MaskConstants::MASK_MAC, $masked2);
        // Edge: not a MAC
        $notMac = '001A2B3C4D5E';
        $this->assertSame($notMac, $processor->maskMessage($notMac));
    }

    /**
     * Values the documentation lists as covered, in the formats people actually write.
     *
     * Every case is embedded in a sentence and compared exactly, because a leftover digit
     * group ("***PHONE*** 56 78") is still personal data.
     *
     * @return array<string, array{string, string}>
     */
    public static function documentedFormatProvider(): array
    {
        return [
            'hetu, letter check character' => [TestConstants::HETU_ALT, MaskConstants::MASK_HETU],
            'hetu, digit check character' => ['010190-1234', MaskConstants::MASK_HETU],
            'hetu, 2000s separator A' => ['010105A1235', MaskConstants::MASK_HETU],
            'hetu, 2023 separator Y' => ['010190Y1234', MaskConstants::MASK_HETU],
            'hetu, 2023 separator B' => ['010105B123X', MaskConstants::MASK_HETU],
            'visa, spaces' => [TestConstants::CC_VISA_FORMATTED, MaskConstants::MASK_CC],
            'visa, hyphens' => [TestConstants::CC_VISA, MaskConstants::MASK_CC],
            'mastercard, hyphens' => [TestConstants::CC_MASTERCARD, MaskConstants::MASK_CC],
            'amex, grouped' => [TestConstants::CC_AMEX, MaskConstants::MASK_CC],
            'amex, compact' => ['378282246310005', MaskConstants::MASK_CC],
            'diners, compact' => ['30569309025904', MaskConstants::MASK_CC],
            'german iban, grouped' => [TestConstants::IBAN_DE, MaskConstants::MASK_IBAN],
            'german iban, compact' => ['DE89370400440532013000', MaskConstants::MASK_IBAN],
            'british iban' => ['GB29 NWBK 6016 1331 9268 19', MaskConstants::MASK_IBAN],
            'norwegian iban, shortest' => ['NO93 8601 1117 947', MaskConstants::MASK_IBAN],
            'ipv4' => [TestConstants::IP_ADDRESS, '***IPv4***'],
            'ipv6, full' => ['2001:db8:85a3:0:0:8a2e:370:7334', '***IPv6***'],
            'ipv6, compressed' => ['2001:db8::1', '***IPv6***'],
            'ipv6, link local' => ['fe80::1', '***IPv6***'],
            'french phone, pairs' => ['+33 6 12 34 56 78', MaskConstants::MASK_PHONE],
            'norwegian phone, pairs' => ['+47 22 12 34 56', MaskConstants::MASK_PHONE],
            'stripe key' => ['sk_test_4eC39HqLyjWDarjt', MaskConstants::MASK_APIKEY],
            'vehicle plate' => ['ABC-123', MaskConstants::MASK_VEHICLE],
            'vehicle plate that looks like a hash' => ['SHA-256', MaskConstants::MASK_VEHICLE],
        ];
    }

    #[DataProvider('documentedFormatProvider')]
    public function testDocumentedFormatIsMaskedCompletely(string $value, string $mask): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());

        $this->assertSame(
            'value ' . $mask . ' was logged',
            $processor->maskMessage('value ' . $value . ' was logged')
        );
    }

    /**
     * Ordinary log text that the broad vehicle and IPv6 shapes must leave readable.
     *
     * @return array<string, array{string}>
     */
    public static function ordinaryTextProvider(): array
    {
        return [
            'http method and status' => ['GET 200'],
            'http status and reason' => ['status 200 OK'],
            'standard' => ['ISO 8601'],
            'character set' => ['charset ISO-8859-1'],
            'amount before currency' => ['paid 550 USD'],
            'amount after currency' => ['paid EUR 1200'],
            'size' => ['used 512 MB'],
            'static method call' => ['DB::add failed'],
            'time of day' => ['at 12:30:45'],
            'uppercase words after a code' => ['BE12 DONE'],
        ];
    }

    #[DataProvider('ordinaryTextProvider')]
    public function testOrdinaryLogTextIsLeftReadable(string $text): void
    {
        $processor = new GdprProcessor(DefaultPatterns::get());

        $this->assertSame($text, $processor->maskMessage($text));
    }
}

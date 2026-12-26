<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;

/**
 * Provides default GDPR regex patterns for common sensitive data types.
 */
final class DefaultPatterns
{
    /**
     * Countries in the IBAN registry, Finland excepted because it has its own stricter pattern.
     *
     * Two capitals and two digits alone would also match product codes and room numbers.
     */
    private const string IBAN_COUNTRIES = 'AD|AE|AL|AT|AZ|BA|BE|BG|BH|BR|BY|CH|CR|CY|CZ|DE|DK'
        . '|DO|EE|EG|ES|FO|FR|GB|GE|GI|GL|GR|GT|HR|HU|IE|IL|IQ|IS|IT|JO|KW|KZ|LB|LC|LI|LT|LU|LV'
        . '|LY|MC|MD|ME|MK|MR|MT|MU|NL|NO|PK|PL|PS|PT|QA|RO|RS|SA|SC|SE|SI|SK|SM|ST|SV|TL|TN|TR'
        . '|UA|VA|VG|XK';

    /**
     * Words that have the shape of a plate's letter group but belong to ordinary log text.
     *
     * Without them "GET 200", "ISO 8601" and "550 USD" are masked as vehicles. A plate that
     * uses one of these letter groups with a space is therefore not recognised. With a hyphen it
     * still is, because "SHA-256" can be a real plate.
     */
    private const string NOT_A_PLATE = 'GET|PUT|OK|NOT|ISO|IEC|RFC|UTF|SHA|PHP|SQL|TLS|SSL|TCP'
        . '|UDP|UTC|GMT|AM|PM|KB|MB|GB|TB|MS|USD|EUR|GBP|SEK|NOK|DKK|CHF|JPY|CNY|CAD|AUD|INR|PLN'
        . '|CZK';

    /**
     * Start of a value: no ASCII letter or digit before it, except in an escape sequence.
     *
     * \b treats the underscore as a part of a word, so values in file names and cache keys stayed
     * readable, and next to other letters its result depends on the locale. The second alternative
     * is for text with escaped line breaks, such as JSON that was cut: "\n131052-308T".
     */
    private const string START = '(?:(?<![A-Za-z0-9])|(?<=\\\\[nrt]))';

    /**
     * End of a value: no ASCII letter or digit after it.
     */
    private const string END = '(?![A-Za-z0-9])';

    /**
     * Hyphens and dashes for a character class. Word processors replace the typed hyphen.
     */
    private const string DASH = '\x{2010}-\x{2015}-';

    /**
     * Spaces for a character class, with the no-break spaces of web pages and documents.
     */
    private const string SPACE = ' \x{A0}\x{202F}';

    /**
     * Letters for a character class, from scripts that put spaces between words.
     *
     * In Japanese or Thai the text goes on directly after an address and would be masked with it.
     */
    private const string LETTER = '\p{Latin}\p{Greek}\p{Cyrillic}\p{Mn}';

    /**
     * Get default GDPR regex patterns. Non-exhaustive, should be extended with your own.
     *
     * @return array<string, string>
     */
    public static function get(): array
    {
        // Patterns are applied in order, so the most specific must come first: a broader
        // pattern listed earlier would consume the match and mask it under the wrong label
        // (e.g. Medicare swallowing a US SSN, IPv6 swallowing a MAC address).
        //
        // Patterns are boundary-anchored (START and END), not string-anchored (^...$), so they
        // also match sensitive values embedded in a log message. Only the generic API-key
        // heuristic stays whole-value anchored; unanchored it would match ordinary words.
        $start = self::START;
        $end = self::END;
        $dash = self::DASH;
        $space = self::SPACE;
        $letter = self::LETTER;
        // The part of an email address before the @, and a mask such as ***CC***. The checks for slow
        // patterns would take a literal "+" or "*" for a repetition, hence the character codes.
        $local = $letter . '\d._%\x2B-';
        $mask = '\x2A{3}[A-Za-z0-9]{2,12}\x2A{3}';
        $separator = '[\s' . self::DASH . ']';
        $gap = "[{$space}{$dash}]";
        $incomplete = "(?<!\d{10}|{$gap}\d{2}{$gap}\d{7}|{$gap}\d{3}{$gap}\d{7})";

        return [
            // A value that is one long token, such as an API key. A pattern below could match a
            // part of it and leave the rest readable. The two conditions keep out IBANs (capital
            // letters and digits) and insurance card numbers (digits and hyphens).
            '/^(?![A-Z\d]+$)(?![\d-]+$)[A-Za-z0-9_-]{20,}$/' => Mask::MASK_APIKEY,

            // Credentials. A token can contain a number in the form of a card, and masking only
            // that number would leave the rest readable.
            // Bearer tokens (JWT, at least 10 chars after Bearer)
            "/{$start}Bearer [A-Za-z0-9\-\._~\+\/]{10,}/" => Mask::MASK_TOKEN,
            // The scheme is case-insensitive. A digit is required, or "bearer certificate" would
            // match. The limits keep PatternValidator from taking the pattern for a slow one.
            "/{$start}Bearer\s{1,4}(?=\S{0,200}\d)[A-Za-z0-9._~+\/-]{10,}/i" => Mask::MASK_TOKEN,

            // Personal / national identifiers
            // Finnish SSN (HETU)
            "/{$start}\d{6}[+A{$dash}]?\d{3}[A-Z]{$end}/u" => Mask::MASK_HETU,
            // The check character is a digit for one code in three, and the 2023 reform added
            // the separators B-F and U-Y. The date shape keeps "123456-1234" out.
            "/{$start}[0-3]\d[01]\d{3}[+A-FU-Y{$dash}]\d{3}[0-9A-Z]{$end}/ui" => Mask::MASK_HETU,
            // European Health Insurance Card (longest numeric grouping — match before
            // the shorter bank/health formats it would otherwise be split into)
            "/{$start}\d{2}(?:{$separator}\d{4}){3}{$separator}\d{1,4}{$end}/u" => Mask::MASK_EHIC,
            // UK Sort Code + Account (6 digits + 8 digits)
            "/{$start}\d{6}{$separator}\d{8}{$end}/u" => Mask::MASK_UKBANK,
            // Canadian Transit + Account (5 digits + 7-12 digits)
            "/{$start}\d{5}{$separator}\d{7,12}{$end}/u" => Mask::MASK_CABANK,
            // Canadian Social Insurance Number (3-3-3 format)
            "/{$start}\d{3}{$separator}\d{3}{$separator}\d{3}{$end}/u" => Mask::MASK_CASIN,
            // US Social Security Number (3-2-4, hyphens only) — must precede Medicare,
            // whose 3-2-4 form is otherwise identical
            "/{$start}\d{3}[{$dash}]\d{2}[{$dash}]\d{4}{$end}/u" => Mask::MASK_USSSN,
            // US Medicare number (3-2-4, hyphen or space)
            "/{$start}\d{3}{$separator}\d{2}{$separator}\d{4}{$end}/u" => Mask::MASK_MEDICARE,
            // UK National Insurance Number (2 letters, 6 digits, 1 letter)
            "/{$start}[A-Z]{2}\d{6}[A-Z]{$end}/i" => Mask::MASK_UKNI,
            // The same number in pairs, with the letters that are issued. Any capitals would
            // match "NO 12 34 56 X".
            "/{$start}[A-CEGHJ-PR-TW-Z][A-CEGHJ-NPR-TW-Z](?:{$gap}\d{2}){3}"
                . "{$gap}?[A-D]{$end}/u" => Mask::MASK_UKNI,
            // Passport numbers (A followed by 6 digits)
            "/{$start}A\d{6}{$end}/" => Mask::MASK_PASSPORT,

            // Financial
            // IBAN (Finnish, grouped or compact)
            "/{$start}FI\d{2}(?:[{$space}]?\d{4}){3}[{$space}]?\d{2}{$end}/ui" => Mask::MASK_IBAN,
            // IBAN of the other registry countries (15 to 34 characters, grouped or compact)
            "/{$start}(?:" . self::IBAN_COUNTRIES . ")\d{2}(?=(?:[{$space}]?[A-Z0-9]){11,30}{$end})"
                . "(?:[{$space}]?[A-Z0-9]{4}){2,7}(?:[{$space}]?[A-Z0-9]{1,3})?{$end}/u"
                => Mask::MASK_IBAN,
            // The same in lower case, compact only: a bank code of up to four letters and then
            // digits. Any mix of both would match words and hexadecimal identifiers.
            "/{$start}(?:" . self::IBAN_COUNTRIES . ")\d{2}[A-Z]{0,4}\d{10,26}{$end}/i"
                => Mask::MASK_IBAN,
            // Credit card, 16 digits in groups of four (first digit of the issuing networks)
            "/{$start}[2-6]\d{3}(?:{$gap}\d{4}){3}{$end}/u" => Mask::MASK_CC,
            // American Express (15 digits, 4-6-5)
            "/{$start}3[47]\d{2}{$gap}?\d{6}{$gap}?\d{5}{$end}/u"
                => Mask::MASK_CC,
            // Diners Club (14 digits, 4-6-4)
            "/{$start}3(?:0[0-5]|[68]\d)\d{$gap}?\d{6}{$gap}?\d{4}{$end}/u"
                => Mask::MASK_CC,
            // Generic 16-digit credit card
            "/{$start}[0-9]{16}{$end}/" => Mask::MASK_CC,

            // Dates of birth. Of the timestamps only those at midnight, which is how models
            // serialize a date. The others are times of events.
            "/{$start}(?:19|20)\d{2}-[01]\d-[0-3]\d"
                . "(?:T00:00:00(?:\.0{1,9})?(?:Z|[+-]\d{2}:?\d{2})?)?{$end}/" => Mask::MASK_DOB,
            "/{$start}[0-3]\d\/[01]\d\/(?:19|20)\d{2}{$end}/" => Mask::MASK_DOB,

            // Contact details
            // International phone numbers of 7 to 15 digits, with one separator or a parenthesis
            // between two digits. A space ends a number that is complete: after ten digits in a
            // row, or after an area code and seven digits. What follows is other text, for
            // example a status code.
            "/(?<![\d+])(?:\+|%2B)[1-9](?:(?:{$incomplete}[{$space}]|[.\/{$dash}])?\d"
                . "|[{$space}]?\(\d|\){$gap}?\d){6,14}(?!\d)/ui" => Mask::MASK_PHONE,
            // Shorter ones and other groupings (E.164, +countrycode...)
            '/(?<![\d+])\+\d{1,3}[\s-]?\d{1,4}[\s-]?\d{1,4}[\s-]?\d{1,9}\b/' => Mask::MASK_PHONE,
            // Stripe-style secret keys. They precede email addresses, because a domain can end
            // in ".sk".
            "/{$start}sk_(?:live|test)_[A-Za-z0-9]{16,}{$end}/" => Mask::MASK_APIKEY,
            // Email address, also with the percent-encoded @ of a URL. The patterns above can have
            // masked a number in it, so it may contain a mask. A match starts only at the first
            // character of a run or directly after another match. Otherwise the search takes
            // quadratic time without the JIT.
            "/(?:\G|(?<![{$local}]))(?:[{$local}]+|{$mask}[{$local}]{0,200})"
                . "(?:{$mask}[{$local}]{0,200}){0,9}(?:@|%40)[{$letter}\d.-]+\.[{$letter}]{2,}/u"
                => Mask::MASK_EMAIL,

            // Network identifiers
            // MAC addresses — must precede IPv6, which also matches colon-separated hex
            "/{$start}(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}{$end}/" => Mask::MASK_MAC,
            // Compressed IPv6 address (contains "::"). At least one digit is required, because
            // a static call such as DB::add consists of hexadecimal letters only. The end can be
            // written as an IPv4 address.
            '/(?<![0-9A-Za-z:])(?=[0-9a-fA-F:]*\d)(?:[0-9a-fA-F]{1,4}:){1,7}:'
                . '(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6}(?:(?:\.\d{1,3}){3})?)?'
                . "{$end}/"
                => '***IPv6***',
            // IPv6 address (specific pattern with colons)
            "/{$start}[0-9a-fA-F]{1,4}:[0-9a-fA-F:]{6,34}[0-9a-fA-F]{$end}/" => '***IPv6***',
            // IPv4 address (dotted decimal notation)
            "/{$start}(?:(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\.){3}"
                . "(?:25[0-5]|2[0-4]\d|[01]?\d\d?){$end}/" => '***IPv4***',

            // Vehicle Registration Numbers (more specific patterns)
            // US License plates (specific formats: ABC-1234, ABC1234)
            '/\b(?!(?:' . self::NOT_A_PLATE . ')\s|(?:ISO|RFC)-\d{4})[A-Z]{2,3}[-\s]?\d{3,4}\b/'
                => Mask::MASK_VEHICLE,
            // Reverse format (123-ABC)
            '/\b\d{3,4}(?!\s(?:' . self::NOT_A_PLATE . ')\b)[-\s]?[A-Z]{2,3}\b/'
                => Mask::MASK_VEHICLE,

            // Generic API-key heuristic: whole-value only. Unanchored, `[A-Za-z0-9\-_]{20,}`
            // would match any long word in a log message, so it stays string-anchored.
            '/^[A-Za-z0-9\-_]{20,}$/' => Mask::MASK_APIKEY,
        ];
    }
}

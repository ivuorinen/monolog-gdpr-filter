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
        // Patterns are boundary-anchored (\b), not string-anchored (^...$), so they also
        // match sensitive values embedded in a log message. Only the generic API-key
        // heuristic stays whole-value anchored; unanchored it would match ordinary words.
        return [
            // A value that is one long token, such as an API key. A pattern below could match a
            // part of it and leave the rest readable. The two conditions keep out IBANs (capital
            // letters and digits) and insurance card numbers (digits and hyphens).
            '/^(?![A-Z\d]+$)(?![\d-]+$)[A-Za-z0-9_-]{20,}$/' => Mask::MASK_APIKEY,

            // Personal / national identifiers
            // Finnish SSN (HETU)
            '/\b\d{6}[-+A]?\d{3}[A-Z]\b/u' => Mask::MASK_HETU,
            // The check character is a digit for one code in three, and the 2023 reform added
            // the separators B-F and U-Y. The date shape keeps "123456-1234" out.
            '/\b[0-3]\d[01]\d{3}[-+A-FU-Y]\d{3}[0-9A-Z]\b/u' => Mask::MASK_HETU,
            // European Health Insurance Card (longest numeric grouping — match before
            // the shorter bank/health formats it would otherwise be split into)
            '/\b\d{2}[-\s]\d{4}[-\s]\d{4}[-\s]\d{4}[-\s]\d{1,4}\b/' => Mask::MASK_EHIC,
            // UK Sort Code + Account (6 digits + 8 digits)
            '/\b\d{6}[-\s]\d{8}\b/' => Mask::MASK_UKBANK,
            // Canadian Transit + Account (5 digits + 7-12 digits)
            '/\b\d{5}[-\s]\d{7,12}\b/' => Mask::MASK_CABANK,
            // Canadian Social Insurance Number (3-3-3 format)
            '/\b\d{3}[-\s]\d{3}[-\s]\d{3}\b/' => Mask::MASK_CASIN,
            // US Social Security Number (3-2-4, hyphens only) — must precede Medicare,
            // whose 3-2-4 form is otherwise identical
            '/\b\d{3}-\d{2}-\d{4}\b/' => Mask::MASK_USSSN,
            // US Medicare number (3-2-4, hyphen or space)
            '/\b\d{3}[-\s]\d{2}[-\s]\d{4}\b/' => Mask::MASK_MEDICARE,
            // UK National Insurance Number (2 letters, 6 digits, 1 letter)
            '/\b[A-Z]{2}\d{6}[A-Z]\b/' => Mask::MASK_UKNI,
            // Passport numbers (A followed by 6 digits)
            '/\bA\d{6}\b/' => Mask::MASK_PASSPORT,

            // Financial
            // IBAN (Finnish, grouped or compact)
            '/\bFI\d{2}(?: ?\d{4}){3} ?\d{2}\b/u' => Mask::MASK_IBAN,
            '/\bFI\d{16}\b/u' => Mask::MASK_IBAN,
            // IBAN of the other registry countries (15 to 34 characters, grouped or compact)
            '/\b(?:' . self::IBAN_COUNTRIES . ')\d{2}(?=(?: ?[A-Z0-9]){11,30}\b)'
                . '(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,3})?\b/' => Mask::MASK_IBAN,
            // Credit card, 16 digits in groups of four (first digit of the issuing networks)
            '/\b[2-6]\d{3}(?:[ -]\d{4}){3}\b/' => Mask::MASK_CC,
            // American Express (15 digits, 4-6-5)
            '/\b3[47]\d{2}[ -]?\d{6}[ -]?\d{5}\b/' => Mask::MASK_CC,
            // Diners Club (14 digits, 4-6-4)
            '/\b3(?:0[0-5]|[68]\d)\d[ -]?\d{6}[ -]?\d{4}\b/' => Mask::MASK_CC,
            // Generic 16-digit credit card
            '/\b[0-9]{16}\b/u' => Mask::MASK_CC,

            // Dates of birth
            '/\b(?:19|20)\d{2}-[01]\d\-[0-3]\d\b/' => Mask::MASK_DOB,
            '/\b[0-3]\d\/[01]\d\/(?:19|20)\d{2}\b/' => Mask::MASK_DOB,

            // Contact details
            // International phone numbers written in pairs (+33 6 12 34 56 78). Must precede
            // the general form, which stops after three groups and leaves the last digits.
            '/(?<![\d+])\+\d{1,3}[ .-]\d{1,3}(?:[ .-]\d{2}){3,5}\b/' => Mask::MASK_PHONE,
            // International phone numbers (E.164, +countrycode...)
            '/(?<![\d+])\+\d{1,3}[\s-]?\d{1,4}[\s-]?\d{1,4}[\s-]?\d{1,9}\b/' => Mask::MASK_PHONE,
            // Email address
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => Mask::MASK_EMAIL,

            // Credentials
            // Bearer tokens (JWT, at least 10 chars after Bearer)
            '/\bBearer [A-Za-z0-9\-\._~\+\/]{10,}/' => Mask::MASK_TOKEN,
            // Stripe-style secret keys
            '/\bsk_(?:live|test)_[A-Za-z0-9]{16,}\b/' => Mask::MASK_APIKEY,

            // Network identifiers
            // MAC addresses — must precede IPv6, which also matches colon-separated hex
            '/\b(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}\b/' => Mask::MASK_MAC,
            // Compressed IPv6 address (contains "::"). At least one digit is required, because
            // a static call such as DB::add consists of hexadecimal letters only. The end can be
            // written as an IPv4 address.
            '/(?<![0-9A-Za-z:])(?=[0-9a-fA-F:]*\d)(?:[0-9a-fA-F]{1,4}:){1,7}:'
                . '(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6}(?:(?:\.\d{1,3}){3})?)?'
                . '(?![0-9A-Za-z:])/'
                => '***IPv6***',
            // IPv6 address (specific pattern with colons)
            '/\b[0-9a-fA-F]{1,4}:[0-9a-fA-F:]{7,35}\b/' => '***IPv6***',
            // IPv4 address (dotted decimal notation)
            '/\b(?:(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\.){3}(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\b/' =>
                '***IPv4***',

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

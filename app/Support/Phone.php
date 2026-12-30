<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers as canonical E.164 ("+5547999998888"), the only format used to compare,
 * deduplicate and send. The empresa's country decides how national numbers are read.
 */
class Phone
{
    /** Valid E.164 number, or null when the input can't be read as a valid number. */
    public static function normalize(?string $raw, string $defaultRegion = 'BR'): ?string
    {
        [$raw, $digits] = self::clean($raw);
        if ($digits === '') {
            return null;
        }

        // Without "+" the number is read as national first; failing that it may still carry
        // its country code (e.g. "14155238886" saved from an old webhook).
        $candidates = str_starts_with($raw, '+') ? ['+' . $digits] : [$digits, '+' . $digits];

        foreach ($candidates as $candidate) {
            $number = self::parse($candidate, $defaultRegion);
            if ($number !== null) {
                return self::util()->format($number, PhoneNumberFormat::E164);
            }
        }

        return null;
    }

    /**
     * normalize(), but an explicit international number ("+...") that libphonenumber can't
     * validate is kept as "+digits": an inbound sender must never be dropped.
     */
    public static function canonical(?string $raw, string $defaultRegion = 'BR'): ?string
    {
        $normalized = self::normalize($raw, $defaultRegion);
        if ($normalized !== null) {
            return $normalized;
        }

        [$raw, $digits] = self::clean($raw);

        return str_starts_with($raw, '+') && $digits !== '' ? '+' . $digits : null;
    }

    /**
     * A contact whose number WhatsApp hides: a linked device's "lid:201843727138927", or the Cloud
     * API's business-scoped user id "bsuid:BR.1a2b...". It is an id, not a number: keep it as it
     * came and never reduce it to digits.
     */
    public static function isLid(?string $raw): bool
    {
        return (bool) preg_match('/^(lid:\d+|bsuid:[A-Z]{2}\.[A-Za-z0-9.]{1,128})$/i', trim((string) $raw));
    }

    /** @return 'mobile'|'fixed'|'fixed_or_mobile'|'toll_free'|'voip'|'unknown' */
    public static function lineType(string $e164): string
    {
        $number = self::parse($e164, 'ZZ');

        return match ($number ? self::util()->getNumberType($number) : null) {
            PhoneNumberType::MOBILE               => 'mobile',
            PhoneNumberType::FIXED_LINE           => 'fixed',
            PhoneNumberType::FIXED_LINE_OR_MOBILE => 'fixed_or_mobile',
            PhoneNumberType::TOLL_FREE            => 'toll_free',
            PhoneNumberType::VOIP                 => 'voip',
            default                               => 'unknown',
        };
    }

    public static function isLikelyWhatsApp(string $e164): bool
    {
        return in_array(self::lineType($e164), ['mobile', 'fixed_or_mobile'], true);
    }

    /** How people read the number: national format at home ("(47) 99999-8888"), international abroad. */
    public static function display(?string $raw, string $region = 'BR'): ?string
    {
        $e164 = self::normalize($raw, $region);
        $number = $e164 ? self::parse($e164, $region) : null;
        if ($number === null) {
            return $raw !== null && trim($raw) !== '' ? trim($raw) : null;
        }

        $sameCountry = self::util()->getRegionCodeForNumber($number) === strtoupper($region);

        return self::util()->format($number, $sameCountry ? PhoneNumberFormat::NATIONAL : PhoneNumberFormat::INTERNATIONAL);
    }

    /**
     * Phone numbers written in a message ("47 99691-8841", "(47) 3333-4444", "+55 47 ..."), as E.164.
     * Without "+", only numbers of $defaultRegion count (a CPF must not read as a US number). A
     * number written without area code ("99691-8841") takes the one of $near, the number that wrote it.
     *
     * @return list<string>
     */
    public static function findIn(string $text, string $defaultRegion = 'BR', ?string $near = null): array
    {
        return array_values(array_unique(array_column(self::mentionsIn($text, $defaultRegion, $near), 'e164')));
    }

    /**
     * findIn(), with what was written around each number: since the number before it, and up to
     * the next one.
     *
     * @return list<array{e164: string, before: string, after: string}>
     */
    public static function mentionsIn(string $text, string $defaultRegion = 'BR', ?string $near = null): array
    {
        // Numbers copied from WhatsApp carry invisible direction marks and typographic hyphens.
        $text = preg_replace(['/\p{Cf}/u', '/\p{Pd}|\x{2212}/u', '/\p{Zs}/u'], ['', '-', ' '], $text) ?? $text;
        // Two numbers with only a space between them.
        $text = preg_replace('/(\d{4,5}[- .]?\d{4})[ \t]+(?=\+\d|\(?\d{2}\)?[ \t]*\d{4,5}[- .]?\d{4})/', "$1\n", $text) ?? $text;

        // Horizontal separators only: numbers on separate lines stay apart.
        preg_match_all('/\+?\(?\d[\d \t().-]{6,20}\d/', $text, $matches, PREG_OFFSET_CAPTURE);

        $home = self::util()->getCountryCodeForRegion(strtoupper($defaultRegion));
        $found = [];
        $end = 0;
        foreach ($matches[0] as [$raw, $offset]) {
            $digits = preg_replace('/\D/', '', $raw);
            if (strlen($digits) < 8 || strlen($digits) > 15) {
                continue;
            }

            $e164 = self::normalize($raw, $defaultRegion);
            if ($e164 !== null && !str_starts_with($raw, '+') && self::parse($e164, 'ZZ')?->getCountryCode() !== $home) {
                $e164 = null;
            }
            // A digit short ("99691-884") is a typo, not the old 8-digit form ("9691-8841"): adding
            // the ninth digit would make it a stranger's number.
            if ($e164 !== null && str_starts_with($e164, '+55') && strlen($e164) === 14
                && !str_ends_with($digits, substr($e164, 3)) && !preg_match('/(?:\D\d{4}|\d{8,})$/', $raw)) {
                continue;
            }

            $before = substr($text, $end, $offset - $end);
            $e164 ??= strlen($digits) <= 9 && self::writtenAsPhone($raw, $text, $before) ? self::inAreaOf($digits, $near) : null;
            if ($e164 === null) {
                continue;
            }

            if ($found !== []) {
                $found[count($found) - 1]['after'] = $before;
            }
            $end = $offset + strlen($raw);
            $found[] = ['e164' => $e164, 'before' => $before, 'after' => substr($text, $end)];
        }

        return $found;
    }

    /**
     * Without an area code, a run of digits is only a phone when it looks like one: "3222-1111", a
     * mobile, the whole message, or said to be one. "pedido 20261230" and "cep 30130000" are not.
     */
    private static function writtenAsPhone(string $raw, string $text, string $before): bool
    {
        return preg_match('/\d{4,5}[- .]\d{4}$/', $raw)
            || preg_match('/^9\d{8}$/', $raw)
            || trim($text) === $raw
            || (preg_match('/(?:fone|\btel\b|fixo|celular|\bcel\b|whats|zap|n[uú]mero|contato|lig[ae]|cham[ae])[^\d]{0,20}$/iu', $before)
                && !preg_match('/(?:pedido|protocolo|\bcep\b|\bpix\b|nota)[^\d]{0,15}$/iu', $before));
    }

    /** Opens a chat in the user's own WhatsApp, with $text ready to send. */
    public static function waMeLink(?string $raw, string $defaultRegion = 'BR', ?string $text = null): ?string
    {
        $e164 = self::canonical($raw, $defaultRegion);
        if (!$e164) {
            return null;
        }

        $link = 'https://wa.me/' . ltrim($e164, '+');

        return ($text ?? '') !== '' ? $link . '?text=' . rawurlencode($text) : $link;
    }

    /**
     * "99691-8841" written by +5547...: the local number in that area code. In Brazil only a
     * 9-digit mobile or an 8-digit landline (2-5): a CEP ("89010-000") is not a phone.
     */
    private static function inAreaOf(string $local, ?string $near): ?string
    {
        $number = $near !== null ? self::parse($near, 'ZZ') : null;
        if ($number === null || ($number->getCountryCode() === 55 && !preg_match('/^(9\d{8}|[2-5]\d{7})$/', $local))) {
            return null;
        }

        $area = substr(self::util()->getNationalSignificantNumber($number), 0, self::util()->getLengthOfNationalDestinationCode($number));

        return $area !== '' ? self::normalize('+' . $number->getCountryCode() . $area . $local) : null;
    }

    private static function parse(string $candidate, string $region): ?PhoneNumber
    {
        try {
            $number = self::util()->parse($candidate, strtoupper($region));
        } catch (NumberParseException) {
            return null;
        }

        return self::util()->isValidNumber($number) ? $number : self::withBrazilianNinthDigit($number);
    }

    /**
     * WhatsApp still reports many Brazilian mobiles in the old 8-digit form (+55 47 9280-1006);
     * the dialable number has a 9 after the area code. Only applied to otherwise invalid numbers.
     */
    private static function withBrazilianNinthDigit(PhoneNumber $number): ?PhoneNumber
    {
        $national = (string) $number->getNationalNumber();

        if ($number->getCountryCode() !== 55 || strlen($national) !== 10 || $national[2] < '6') {
            return null;
        }

        $withNine = (clone $number)->setNationalNumber(substr($national, 0, 2) . '9' . substr($national, 2));

        return self::util()->getNumberType($withNine) === PhoneNumberType::MOBILE ? $withNine : null;
    }

    /** Twilio addressed numbers as "whatsapp:+55..."; everything here keeps them plain. */
    public static function withoutPrefix(?string $raw): string
    {
        return preg_replace('/^whatsapp:/i', '', trim((string) $raw));
    }

    /** @return array{string, string} the trimmed input without "whatsapp:", and its digits */
    private static function clean(?string $raw): array
    {
        $raw = self::withoutPrefix($raw);

        return [$raw, preg_replace('/\D/', '', $raw)];
    }

    private static function util(): PhoneNumberUtil
    {
        return PhoneNumberUtil::getInstance();
    }
}

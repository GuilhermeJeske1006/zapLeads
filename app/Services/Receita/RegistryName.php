<?php

namespace App\Services\Receita;

/**
 * Company names as the registry publishes them. A MEI's carries the owner's CPF ("MARIA SILVA
 * 02111904970") or, in newer registrations, the CNPJ root ("12.345.678 MARIA SILVA"): neither
 * belongs in a lead's name or a message, and the CPF is never stored.
 */
final class RegistryName
{
    private const CPF = '/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/';

    private const CNPJ_ROOT = '/^\s*\d{2}\.\d{3}\.\d{3}\s+/';

    /**
     * For data already stored, where an 11-digit run may be a phone: only numbers whose CPF check
     * digits are right are removed, with the space before them.
     */
    public static function withoutCpf(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return preg_replace_callback(
            '/ ?(?<![\d.\/-])\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?![\d\/]|-\d)/',
            fn (array $m) => self::isCpf($m[0]) ? '' : $m[0],
            $text,
        ) ?? $text;
    }

    private static function isCpf(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);
        if (strlen($digits) !== 11 || count(array_unique(str_split($digits))) === 1) {
            return false;
        }
        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * ($length + 1 - $i);
            }
            if ($sum * 10 % 11 % 10 !== (int) $digits[$length]) {
                return false;
            }
        }

        return true;
    }

    public static function clean(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $clean = preg_replace([self::CNPJ_ROOT, self::CPF], '', $name);
        if ($clean === $name) {
            return $name;
        }
        $clean = trim((string) preg_replace('/\s{2,}/', ' ', $clean), " -/");

        return $clean === '' ? null : $clean;
    }
}

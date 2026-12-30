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

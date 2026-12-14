<?php

namespace App\Services\WhiteLabel;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use InvalidArgumentException;

/**
 * Canonical catalog of platform modules and route-to-module mapping.
 * Effective modules are the intersection of Brand, Domain and Empresa restrictions.
 */
final class ModuleRegistry
{
    public const ALL = [
        'dashboard',
        'leads',
        'chat',
        'agenda',
        'prospeccao',
        'piloto',
        'produtos',
        'empresa',
        'simulador',
    ];

    /** Maps route name prefixes to the module key required to access them. */
    private const ROUTE_MAP = [
        'dashboard' => 'dashboard',
        'leads.' => 'leads',
        'chat.' => 'chat',
        'agenda.' => 'agenda',
        'prospeccao.' => 'prospeccao',
        'piloto.' => 'piloto',
        'produtos.' => 'produtos',
        'empresa.' => 'empresa',
        'simulador.' => 'simulador',
    ];

    /**
     * Validates and deduplicates a module list. Null means "no restriction" (all modules).
     *
     * @param list<string>|null $modules
     * @return list<string>|null
     */
    public static function normalize(?array $modules): ?array
    {
        if ($modules === null) {
            return null;
        }

        $clean = [];
        foreach ($modules as $module) {
            if (!is_string($module) || !in_array($module, self::ALL, true)) {
                throw new InvalidArgumentException('Módulo inválido: ' . (is_scalar($module) ? (string) $module : gettype($module)));
            }
            $clean[] = $module;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Resolves the effective list of enabled modules for a given brand/domain/empresa context.
     *
     * @return list<string>
     */
    public static function effective(?Brand $brand = null, ?Domain $domain = null, ?Empresa $empresa = null): array
    {
        $enabled = self::ALL;

        foreach ([$brand?->modulos, $domain?->modulos, $empresa?->modulos_habilitados] as $subset) {
            if (is_array($subset)) {
                $enabled = array_values(array_intersect($enabled, $subset));
            }
        }

        return $enabled;
    }

    public static function forRoute(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        foreach (self::ROUTE_MAP as $prefix => $module) {
            if ($routeName === $prefix || str_starts_with($routeName, $prefix)) {
                return $module;
            }
        }

        return null;
    }
}

<?php

namespace App\Services\WhiteLabel;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;

/**
 * Active white-label brand and domain context for the current request.
 * Exposes minimal, escaped-safe public branding tokens and backend module checks.
 */
class BrandContext
{
    private ?Domain $domain = null;

    private ?Brand $brand = null;

    public function set(?Domain $domain, ?Brand $brand = null): void
    {
        $this->domain = $domain;
        $this->brand = $brand ?? $domain?->brand;
    }

    public function clear(): void
    {
        $this->domain = null;
        $this->brand = null;
    }

    public function domain(): ?Domain
    {
        return $this->domain;
    }

    public function brand(): ?Brand
    {
        return $this->brand;
    }

    public function name(): string
    {
        return $this->brand?->nome ?: (string) config('app.name', 'ZapLeads');
    }

    public function logoUrl(): string
    {
        return $this->brand ? $this->brand->logoUrl() : asset('brand/logo.png');
    }

    public function faviconUrl(): string
    {
        return $this->brand ? $this->brand->faviconUrl() : asset('favicon/favicon.ico');
    }

    public function primaryColor(): string
    {
        return $this->brand?->cor_primaria ?: '#16a34a';
    }

    /**
     * The primary color darkened until white text on it reaches 4.5:1 (WCAG 1.4.3),
     * for solid buttons. The brand color itself stays as set for accents.
     */
    public function solidPrimaryColor(?string $primaryColor = null): string
    {
        $hex = ltrim($primaryColor ?? $this->primaryColor(), '#');
        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            return '#15803d';
        }

        $rgb = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];

        for ($i = 0; $i < 30 && self::contrastWithWhite($rgb) < 4.5; $i++) {
            $rgb = array_map(fn (float|int $c) => (int) floor($c * 0.94), $rgb);
        }

        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    /** @param  array{0: int, 1: int, 2: int}  $rgb */
    private static function contrastWithWhite(array $rgb): float
    {
        [$r, $g, $b] = array_map(function (int $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 1.05 / (0.2126 * $r + 0.7152 * $g + 0.0722 * $b + 0.05);
    }

    public function backgroundColor(): string
    {
        return $this->brand?->cor_fundo ?: '#030712';
    }

    public function theme(): string
    {
        return $this->brand?->tema ?: 'dark';
    }

    /** @return list<string> */
    public function enabledModules(?Empresa $empresa = null): array
    {
        return ModuleRegistry::effective($this->brand, $this->domain, $empresa);
    }

    public function hasModule(string $module, ?Empresa $empresa = null): bool
    {
        return in_array($module, $this->enabledModules($empresa), true);
    }

    /**
     * Minimal public configuration safe to expose before login (no internal IDs, tokens or tenant PII).
     *
     * @return array<string, mixed>
     */
    public function publicConfig(?Empresa $empresa = null): array
    {
        return [
            'name' => $this->name(),
            'logo_url' => $this->logoUrl(),
            'favicon_url' => $this->faviconUrl(),
            'primary_color' => $this->primaryColor(),
            'background_color' => $this->backgroundColor(),
            'theme' => $this->theme(),
            'login_title' => $this->brand?->login_titulo ?: $this->name(),
            'login_subtitle' => $this->brand?->login_subtitulo,
            'support_email' => $this->brand?->suporte_email,
            'support_url' => $this->brand?->suporte_url,
            'terms_url' => $this->brand?->termos_url,
            'modules' => $this->enabledModules($empresa),
        ];
    }
}

<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Services\WhiteLabel\BrandContext;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhiteLabelColorsTest extends TestCase
{
    public static function primaryColors(): array
    {
        return [['#2563eb'], ['#dc2626'], ['#ffff00'], ['#ffffff'], ['#000000']];
    }

    #[DataProvider('primaryColors')]
    public function test_solid_brand_buttons_keep_white_text_readable(string $primary): void
    {
        $context = app(BrandContext::class);
        $context->set(null, new Brand(['cor_primaria' => $primary]));

        $solid = $context->solidPrimaryColor();
        $channels = array_map(function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($solid, 1), 2));
        $luminance = $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;

        $this->assertSame($primary, $context->primaryColor());
        $this->assertGreaterThanOrEqual(4.5, 1.05 / ($luminance + 0.05));
    }

    public function test_clearing_brand_restores_platform_colors(): void
    {
        $context = app(BrandContext::class);
        $context->set(null, new Brand(['cor_primaria' => '#dc2626', 'cor_fundo' => '#18181b']));
        $branded = view('components.brand-theme')->render();
        $this->assertStringContainsString('--color-green-500: var(--brand-primary)', $branded);

        $context->clear();
        $platform = view('components.brand-theme')->render();
        $this->assertStringContainsString('--brand-primary: #16a34a', $platform);
        $this->assertStringNotContainsString('--color-green-500:', $platform);
        $this->assertStringNotContainsString('#dc2626', $platform);
    }
}

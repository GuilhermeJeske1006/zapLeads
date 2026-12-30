<?php

namespace Tests\Feature;

use App\Support\Branding;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelColorTest extends TestCase
{
    public static function primaryColors(): array
    {
        return [['#2563eb'], ['#dc2626'], ['#ffff00'], ['#ffffff'], ['#000000']];
    }

    #[DataProvider('primaryColors')]
    public function test_solid_brand_buttons_keep_white_text_readable(string $primary): void
    {
        $solid = Branding::solidColor($primary);
        $channels = array_map(function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($solid, 1), 2));
        $luminance = $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;

        $this->assertGreaterThanOrEqual(4.5, 1.05 / ($luminance + 0.05));
    }
}

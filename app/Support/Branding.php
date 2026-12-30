<?php

namespace App\Support;

/** Platform name, logo and the contrast rule for an empresa's own panel color. */
final class Branding
{
    public const PRIMARY = '#16a34a';

    public const BACKGROUND = '#030712';

    public static function name(): string
    {
        return (string) config('app.name', 'FA labs');
    }

    public static function logoUrl(): string
    {
        return asset('brand/logo.svg');
    }

    /**
     * The primary color darkened until white text on it reaches 4.5:1 (WCAG 1.4.3),
     * for solid buttons. The color itself stays as set for accents.
     */
    public static function solidColor(?string $primaryColor = null): string
    {
        $hex = ltrim($primaryColor ?? self::PRIMARY, '#');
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
}

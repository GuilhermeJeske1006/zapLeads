<?php

namespace App\Support;

/**
 * pg_trgm's similarity() in PHP, to compare a few strings without a round trip (street names of
 * the match candidates). Same rules: lowercase words padded as "  word ", shared trigrams over
 * all distinct trigrams of both.
 */
final class Trigram
{
    public static function similarity(string $a, string $b): float
    {
        $left = self::trigrams($a);
        $right = self::trigrams($b);
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $shared = count(array_intersect_key($left, $right));

        return $shared / (count($left) + count($right) - $shared);
    }

    /** @return array<string, true> */
    private static function trigrams(string $text): array
    {
        $set = [];
        foreach (preg_split('/[^a-z0-9]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $padded = "  {$word} ";
            for ($i = 0, $last = strlen($padded) - 3; $i <= $last; $i++) {
                $set[substr($padded, $i, 3)] = true;
            }
        }

        return $set;
    }
}

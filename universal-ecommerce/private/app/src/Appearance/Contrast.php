<?php
declare(strict_types=1);

namespace App\Appearance;

/** WCAG contrast maths on #rrggbb colours. Pure functions. */
final class Contrast
{
    public static function isHex(mixed $v): bool
    {
        return is_string($v) && strlen($v) === 7 && preg_match('/^#[0-9a-fA-F]{6}$/D', $v) === 1;
    }

    public static function luminance(string $hex): float
    {
        $c = [];
        foreach ([1, 3, 5] as $i) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $c[] = $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    /** 1.0 (same colour) to 21.0 (black on white). */
    public static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Black or white, whichever reads better on the given background. */
    public static function readableOn(string $bg): string
    {
        return self::ratio('#000000', $bg) >= self::ratio('#ffffff', $bg) ? '#000000' : '#ffffff';
    }
}

<?php
declare(strict_types=1);

namespace App\Catalog;

/** Money helpers. Amounts travel as strings with two decimals ("1200.00"); maths is done in whole cents. */
final class Money
{
    public const MAX_CENTS = 9999999999; // 99,999,999.99

    /** Parse user input (int, float or string like "12", "12.5", "12.50"). Returns cents or null when invalid. */
    public static function parse(mixed $v): ?int
    {
        if (is_int($v)) {
            $s = (string) $v;
        } elseif (is_float($v)) {
            if (!is_finite($v)) {
                return null;
            }
            $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        } elseif (is_string($v)) {
            $s = trim($v);
        } else {
            return null;
        }
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $s, $m)) {
            return null;
        }
        $cents = (int) $m[1] * 100 + (isset($m[2]) ? (int) str_pad($m[2], 2, '0') : 0);
        return $cents <= self::MAX_CENTS ? $cents : null;
    }

    /** Database value (string, int or float depending on the driver) to cents. null stays null. */
    public static function fromDb(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (int) round(((float) $v) * 100);
    }

    public static function format(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Value ready for a DECIMAL(12,2) column. */
    public static function toDb(?int $cents): ?string
    {
        return self::format($cents);
    }
}

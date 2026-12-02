<?php
declare(strict_types=1);

namespace App\Payments;

/** Money as whole cents (integers). Never floats for arithmetic; BDT has two decimals. */
final class Amount
{
    /** Accepts "1860", "1860.5", "1860.00" (and the int/float a SQLite test database may return). Null if it is not a plain amount. */
    public static function cents(mixed $v): ?int
    {
        if (is_int($v)) {
            $v = (string) $v;
        } elseif (is_float($v)) {
            $v = number_format($v, 2, '.', '');
        }
        if (!is_string($v)) {
            return null;
        }
        $v = trim($v);
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/D', $v, $m)) {
            return null;
        }
        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function same(mixed $a, mixed $b): bool
    {
        $x = self::cents($a);
        $y = self::cents($b);
        return $x !== null && $y !== null && $x === $y;
    }

    public static function format(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}

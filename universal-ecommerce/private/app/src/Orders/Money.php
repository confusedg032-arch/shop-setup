<?php
declare(strict_types=1);

namespace App\Orders;

/** Money is handled as whole "paisa" (integer, 1/100) inside PHP and as DECIMAL(12,2) strings at the edges. No floats in sums. */
final class Money
{
    /** "1200", "1200.5", 1200 or a DB DECIMAL value -> 120000 / 120050. Returns null when it is not a valid amount. */
    public static function cents(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v * 100;
        }
        if (is_float($v)) {
            return (int) round($v * 100);
        }
        if (!is_string($v) || !preg_match('/^(-?)(\d{1,10})(?:\.(\d{1,2}))?$/D', trim($v), $m)) {
            return null;
        }
        $c = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '0', 2, '0');
        return $m[1] === '-' ? -$c : $c;
    }

    /** 120050 -> "1200.50" */
    public static function dec(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}

<?php
declare(strict_types=1);

namespace App\Orders;

/** Bangladesh mobile numbers. Accepts 01XXXXXXXXX, 8801XXXXXXXXX, +8801XXXXXXXXX; stores 01XXXXXXXXX. */
final class Phone
{
    public static function normalize(string $raw): ?string
    {
        // Bangla digits to ASCII, then drop spaces, dashes, dots and brackets.
        $raw = strtr($raw, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $raw = preg_replace('/[\s\-.()]+/u', '', $raw) ?? '';
        // shortcut: only checks "01" plus 9 digits, not the operator prefix (013-019); tighten to 01[3-9] if junk numbers become a problem.
        if (preg_match('/^(?:\+?88)?(01\d{9})$/D', $raw, $m)) {
            return $m[1];
        }
        return null;
    }
}

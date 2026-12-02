<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * Owner phone numbers. WhatsApp wants international digits without a plus sign, for example 8801712345678.
 * Accepted: 01712345678, +8801712345678, 8801712345678, 008801712345678 (spaces, dashes, dots and brackets are ignored).
 * Bangladesh mobile numbers are checked strictly (880 + 1 + 3-9 + 8 digits). Another country is accepted only when the
 * number is written with + or 00 in front (8 to 15 digits, the international limit).
 */
final class PhoneNumber
{
    /** @return string|null digits in international form, or null when the text is not a usable number */
    public static function normalize(string $input): ?string
    {
        $s = trim($input);
        if ($s === '' || preg_match('/[^0-9+\s().-]/', $s)) {
            return null;
        }
        $explicit = false;
        $digits = (string) preg_replace('/\D/', '', $s);
        if (str_starts_with($s, '+')) {
            $explicit = true;
        } elseif (str_starts_with($digits, '00')) {
            $explicit = true;
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '01') && !$explicit) {
            $digits = '880' . substr($digits, 1);
        }
        if (str_starts_with($digits, '880')) {
            return preg_match('/^8801[3-9][0-9]{8}$/D', $digits) ? $digits : null;
        }
        if ($explicit && preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) {
            return $digits;
        }
        return null;
    }

    /** @return string[] the stored form ("a, b") back to a list */
    public static function parse(string $stored): array
    {
        $out = [];
        foreach (preg_split('/[,;\s]+/', trim($stored)) ?: [] as $p) {
            $n = self::normalize((string) $p);
            if ($n !== null) {
                $out[$n] = $n;
            }
        }
        return array_values($out);
    }

    /** "…5678": enough for the owner to recognise a number, not enough to show it in a log or a list. */
    public static function mask(string $digits): string
    {
        return '…' . substr($digits, -4);
    }
}

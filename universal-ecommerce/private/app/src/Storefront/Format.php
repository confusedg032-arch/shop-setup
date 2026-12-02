<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Orders\Money;
use App\Settings\SettingsService;

/** One place for money, dates and phone numbers on the storefront. */
final class Format
{
    /**
     * "৳1,250" (whole taka) or "৳1,250.50" when the paisa are not zero.
     * Accepts a DECIMAL string from the database ("1250.00"), an int of paisa, or null.
     */
    public static function money(mixed $amount): string
    {
        $cents = is_int($amount) ? $amount : Money::cents($amount);
        if ($cents === null) {
            $cents = 0;
        }
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        $taka = intdiv($cents, 100);
        $paisa = $cents % 100;
        return $sign . "\u{09F3}" . number_format($taka) . ($paisa === 0 ? '' : '.' . str_pad((string) $paisa, 2, '0', STR_PAD_LEFT));
    }

    /** "৳1,250" from a whole-taka integer, for strings that carry a number only. */
    public static function taka(int $taka): string
    {
        return "\u{09F3}" . number_format($taka);
    }

    /** The shop's calendar: stored UTC, shown in the shop time zone (Asia/Dhaka by default). */
    public static function datetime(?string $utc, string $format = 'j M Y, g:i a'): string
    {
        if ($utc === null || trim($utc) === '') {
            return '';
        }
        try {
            $zone = new \DateTimeZone(self::timezone());
            $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
            return $d->setTimezone($zone)->format($format);
        } catch (\Throwable) {
            return '';
        }
    }

    public static function date(?string $utc): string
    {
        return self::datetime($utc, 'j M Y');
    }

    public static function timezone(): string
    {
        try {
            $tz = (string) SettingsService::make()->typed('shop_timezone');
            return $tz !== '' ? $tz : 'Asia/Dhaka';
        } catch (\Throwable) {
            return 'Asia/Dhaka';
        }
    }

    /** A tappable phone number: digits and a leading + only. */
    public static function tel(string $phone): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        return $clean !== '' ? $clean : '';
    }

    /** A short piece of text for a card or a meta description. */
    public static function excerpt(?string $text, int $limit = 155): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit - 1);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, " \t\n\r\0\x0B,.;:") . '…';
    }
}

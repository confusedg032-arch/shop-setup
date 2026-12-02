<?php
declare(strict_types=1);

namespace App\Catalog\Admin;

use App\Auth\Http;

/** Small helpers shared by the catalog controllers. */
final class Support
{
    /** A positive id from the path; anything else is a 404. */
    public static function id(array $params, string $key = 'id', string $what = 'item'): int
    {
        $raw = (string) ($params[$key] ?? '');
        if (!ctype_digit($raw) || $raw === '0' || strlen($raw) > 18) {
            Http::fail(404, 'not_found', "That $what does not exist.");
        }
        return (int) $raw;
    }

    public static function userId(array $auth): int
    {
        return (int) $auth['user']['id'];
    }

    /** Short, safe audit text. */
    public static function label(string $text, int $max = 60): string
    {
        $t = preg_replace('/\s+/', ' ', $text) ?? '';
        return mb_substr($t, 0, $max);
    }

    /** Whole-number input from JSON (int or digit string). Null when missing or not a whole number. */
    public static function intOrNull(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^-?\d{1,10}$/D', trim($v))) {
            return (int) trim($v);
        }
        return null;
    }
}

<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Core\Logger;

/** All visible storefront text, loaded once from app/storefront/strings.php. */
final class Strings
{
    private static ?array $strings = null;

    public static function all(): array
    {
        if (self::$strings === null) {
            $file = APP_PATH . '/storefront/strings.php';
            $loaded = is_file($file) ? require $file : [];
            self::$strings = is_array($loaded) ? $loaded : [];
        }
        return self::$strings;
    }

    /** One string by key. A missing key is logged once and prints the key itself, never a blank page. */
    public static function get(string $key): string
    {
        $all = self::all();
        if (!isset($all[$key])) {
            Logger::warning('Storefront string is missing: ' . $key);
            return $key;
        }
        return (string) $all[$key];
    }

    /** One string with %s / %d placeholders filled. */
    public static function t(string $key, array $args = []): string
    {
        $text = self::get($key);
        if ($args === []) {
            return $text;
        }
        try {
            return vsprintf($text, $args);
        } catch (\Throwable) {
            return $text;
        }
    }
}

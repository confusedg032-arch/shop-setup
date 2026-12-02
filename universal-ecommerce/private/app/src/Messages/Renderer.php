<?php
declare(strict_types=1);

namespace App\Messages;

/**
 * Fills one customer message (foundation F4). It never throws and never guesses: a value the caller did
 * not pass becomes an empty string and is reported, so the caller decides what to do about it.
 */
final class Renderer
{
    /**
     * @param array<string,string> $values
     * @return array{text:string, missing:string[], unknown:string[]} placeholders with no value, and ones the catalog does not know
     */
    public static function render(string $body, array $values): array
    {
        $missing = [];
        $unknown = [];
        $text = (string) preg_replace_callback('/\{([a-z][a-z0-9_]{0,31})\}/', static function (array $m) use ($values, &$missing, &$unknown): string {
            $name = $m[1];
            if (!Placeholders::has($name)) {
                $unknown[] = $name;
                return $m[0];
            }
            $v = trim((string) ($values[$name] ?? ''));
            if ($v === '') {
                $missing[] = $name;
            }
            return $v;
        }, $body);

        return ['text' => self::oneLine($text), 'missing' => array_values(array_unique($missing)), 'unknown' => array_values(array_unique($unknown))];
    }

    /** One line, single spaces, and no space left in front of a comma or full stop by a value that was empty. */
    private static function oneLine(string $text): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', $text));
        return trim((string) preg_replace('/\s+([,.;:!?])/u', '$1', $s));
    }

    /** Approximate SMS parts: 160 ASCII characters in one part, 153 in each after; 70 and 67 once a Bengali or other non-ASCII character is used. */
    public static function parts(string $text): int
    {
        $len = mb_strlen(trim($text), 'UTF-8');
        if ($len === 0) {
            return 0;
        }
        $ascii = preg_match('/[^\x00-\x7F]/', $text) !== 1;
        $single = $ascii ? 160 : 70;
        return $len <= $single ? 1 : (int) ceil($len / ($ascii ? 153 : 67));
    }
}

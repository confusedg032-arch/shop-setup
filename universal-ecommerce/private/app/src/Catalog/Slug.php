<?php
declare(strict_types=1);

namespace App\Catalog;

use PDO;

/** Slugs: lower-case English letters, digits and hyphens only. */
final class Slug
{
    public const MAX = 160;

    /** Turns a name into a slug. Returns '' when the name has no usable English letters or digits (for example Bangla only). */
    public static function make(string $name): string
    {
        $s = $name;
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_KD);
            if (is_string($n)) {
                $s = preg_replace('/\p{Mn}+/u', '', $n) ?? $n; // strip accents (é -> e)
            }
        }
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        if (strlen($s) > self::MAX - 8) {
            $s = rtrim(substr($s, 0, self::MAX - 8), '-');
        }
        return $s;
    }

    public static function isValid(string $slug): bool
    {
        return strlen($slug) >= 1 && strlen($slug) <= self::MAX && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) === 1;
    }

    /**
     * Makes $base unique in $table.slug by adding -2, -3 ... ($exceptId is the row being edited).
     * Table name comes from code, never from a request.
     */
    public static function unique(PDO $pdo, string $table, string $base, ?int $exceptId = null): string
    {
        if (!in_array($table, ['products', 'categories'], true)) {
            throw new \InvalidArgumentException('Unknown table for slugs.');
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE slug = ?" . ($exceptId !== null ? ' AND id <> ?' : ''));
        $candidate = $base;
        for ($i = 2; $i < 10000; $i++) {
            $st->execute($exceptId !== null ? [$candidate, $exceptId] : [$candidate]);
            if ((int) $st->fetchColumn() === 0) {
                return $candidate;
            }
            $candidate = $base . '-' . $i;
        }
        throw new \RuntimeException('Could not find a free slug.');
    }
}

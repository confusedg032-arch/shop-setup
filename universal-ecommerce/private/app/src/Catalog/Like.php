<?php
declare(strict_types=1);

namespace App\Catalog;

/** Search text for SQL LIKE with no wildcards from the user. Always write: LIKE ? ESCAPE '!' */
final class Like
{
    public const ESCAPE = '!';

    public static function escape(string $s): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
    }

    /** "contains" pattern: %text% with the user's % _ and ! made literal. */
    public static function contains(string $s): string
    {
        return '%' . self::escape(mb_substr(trim($s), 0, 100)) . '%';
    }
}

<?php
declare(strict_types=1);

namespace App\Customers;

/** Search text for SQL LIKE with no wildcards from the user. Always write: LIKE ? ESCAPE '!' */
final class SearchText
{
    public static function contains(string $s): string
    {
        $s = mb_substr(trim($s), 0, 100);
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s) . '%';
    }
}

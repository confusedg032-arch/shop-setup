<?php
declare(strict_types=1);

namespace App\Catalog;

/** One place that says "in stock / low / out". */
final class StockState
{
    public const IN = 'in_stock';
    public const LOW = 'low';
    public const OUT = 'out';

    public static function of(bool $trackStock, int $quantity, int $threshold): string
    {
        if (!$trackStock) {
            return self::IN;
        }
        if ($quantity <= 0) {
            return self::OUT;
        }
        return $quantity <= $threshold ? self::LOW : self::IN;
    }

    /** Can a customer buy it right now? (backorder allows buying at zero or below.) */
    public static function purchasable(bool $trackStock, int $quantity, bool $allowBackorder): bool
    {
        return !$trackStock || $quantity > 0 || $allowBackorder;
    }
}

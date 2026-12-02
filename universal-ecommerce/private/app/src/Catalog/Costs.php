<?php
declare(strict_types=1);

namespace App\Catalog;

/**
 * What one unit costs the shop (foundation F5).
 *
 * The one place the rule lives: a variant's own cost wins, otherwise the product's, and no cost at all is null
 * rather than zero. Profit reports and the order snapshot both read it here.
 */
final class Costs
{
    /** In cents, or null when neither the variant nor the product has a cost. */
    public static function of(array $product, ?array $variant = null): ?int
    {
        return Money::fromDb($variant['cost_price'] ?? null) ?? Money::fromDb($product['cost_price'] ?? null);
    }
}

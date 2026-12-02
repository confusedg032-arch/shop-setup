<?php
declare(strict_types=1);

namespace App\Catalog;

/**
 * The only place that works out the price a customer pays. Do not re-implement it elsewhere.
 *
 * Rules:
 *  - regular price  = variant price override, else product price
 *  - sale price     = variant sale override, else (only when the variant has no price override) product sale price
 *  - effective      = sale price when it is set and lower than the regular price, else regular price
 */
final class Pricing
{
    /**
     * @param array $product row with price, sale_price
     * @param array|null $variant row with price, sale_price (either may be null)
     * @return array{price:string,regular_price:string,sale_price:?string,on_sale:bool}
     */
    public static function resolve(array $product, ?array $variant = null): array
    {
        $regular = Money::fromDb($product['price'] ?? 0) ?? 0;
        $sale = Money::fromDb($product['sale_price'] ?? null);
        if ($variant !== null) {
            $vp = Money::fromDb($variant['price'] ?? null);
            $vs = Money::fromDb($variant['sale_price'] ?? null);
            if ($vp !== null) {
                $regular = $vp;
                $sale = $vs; // the product's sale price belonged to the product's own price
            } elseif ($vs !== null) {
                $sale = $vs;
            }
        }
        $on = $sale !== null && $sale < $regular;
        return [
            'price' => (string) Money::format($on ? $sale : $regular),
            'regular_price' => (string) Money::format($regular),
            'sale_price' => $on ? Money::format($sale) : null,
            'on_sale' => $on,
        ];
    }

    /** The price to charge, as "1200.00". Variant override first, then sale price, then price. */
    public static function effective(array $product, ?array $variant = null): string
    {
        return self::resolve($product, $variant)['price'];
    }

    /**
     * SQL for the same rule, for sorting and filtering. $p = products alias, $v = variants alias.
     * Keep in step with resolve().
     */
    public static function sqlVariantEffective(string $p = 'p', string $v = 'v'): string
    {
        $regular = "COALESCE($v.price, $p.price)";
        $sale = "COALESCE($v.sale_price, CASE WHEN $v.price IS NULL THEN $p.sale_price END)";
        return "(CASE WHEN $sale IS NOT NULL AND $sale < $regular THEN $sale ELSE $regular END)";
    }

    public static function sqlProductEffective(string $p = 'p'): string
    {
        return "(CASE WHEN $p.sale_price IS NOT NULL AND $p.sale_price < $p.price THEN $p.sale_price ELSE $p.price END)";
    }

    /** Lowest effective price of a product (its variants' lowest when it has variants). */
    public static function sqlListedPrice(string $p = 'p'): string
    {
        $ve = self::sqlVariantEffective($p, 'pv');
        return "(CASE WHEN $p.has_variants = 1 THEN COALESCE((SELECT MIN($ve) FROM product_variants pv WHERE pv.product_id = $p.id AND pv.is_active = 1), $p.price) ELSE " . self::sqlProductEffective($p) . " END)";
    }

    /** Total stock: own stock, or the sum of active variants when the product has variants. Never mixed. */
    public static function sqlStockTotal(string $p = 'p'): string
    {
        return "(CASE WHEN $p.has_variants = 1 THEN COALESCE((SELECT SUM(sv.stock_quantity) FROM product_variants sv WHERE sv.product_id = $p.id AND sv.is_active = 1), 0) ELSE $p.stock_quantity END)";
    }
}

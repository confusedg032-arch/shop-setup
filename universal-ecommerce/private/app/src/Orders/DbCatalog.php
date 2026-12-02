<?php
declare(strict_types=1);

namespace App\Orders;

use App\Catalog\Costs;
use App\Catalog\Pricing;
use PDO;

/**
 * Orders' catalog port, backed by task 04. Price comes from Pricing::effective (the one place the price rule lives).
 * "Live" means the same as the shop: published and not deleted. Inactive variants cannot be ordered.
 */
final class DbCatalog implements CatalogPort
{
    public function __construct(private PDO $pdo)
    {
    }

    public function line(int $productId, ?int $variantId): array
    {
        $st = $this->pdo->prepare("SELECT * FROM products WHERE id = ? AND status = 'published' AND deleted_at IS NULL");
        $st->execute([$productId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return ['ok' => false, 'reason' => 'This product is no longer available.'];
        }
        $sku = $p['sku'];
        $label = null;
        $variant = null;
        $thumbId = null;

        if ((int) $p['has_variants'] === 1) {
            if ($variantId === null) {
                return ['ok' => false, 'reason' => 'Choose a size or colour for this product.'];
            }
            $vs = $this->pdo->prepare('SELECT * FROM product_variants WHERE id = ? AND product_id = ? AND is_active = 1');
            $vs->execute([$variantId, $productId]);
            $variant = $vs->fetch(PDO::FETCH_ASSOC);
            if (!$variant) {
                return ['ok' => false, 'reason' => 'This option is no longer available.'];
            }
            $sku = $variant['sku'] ?? $sku;
            $thumbId = $variant['image_id'] === null ? null : (int) $variant['image_id'];
            $ls = $this->pdo->prepare('SELECT o.name AS oname, ov.value AS oval FROM variant_option_values vo JOIN product_option_values ov ON ov.id = vo.option_value_id JOIN product_options o ON o.id = ov.option_id WHERE vo.variant_id = ? ORDER BY o.sort_order, o.id');
            $ls->execute([$variantId]);
            $parts = array_map(static fn(array $r): string => $r['oname'] . ': ' . $r['oval'], $ls->fetchAll(PDO::FETCH_ASSOC));
            $label = $parts ? implode(' / ', $parts) : null;
        } elseif ($variantId !== null) {
            return ['ok' => false, 'reason' => 'This product has no options.'];
        }

        $unit = Pricing::effective($p, $variant);
        $cost = Costs::of($p, $variant);
        if (Money::cents($unit) === null || Money::cents($unit) < 0) {
            return ['ok' => false, 'reason' => 'This product cannot be ordered right now.'];
        }

        // Thumbnail path kept as stored by task 04 (relative to /uploads/). Variant photo first, else the product's main photo.
        $thumb = null;
        if ($thumbId !== null) {
            $ts = $this->pdo->prepare('SELECT path_thumb FROM product_images WHERE id = ? AND product_id = ?');
            $ts->execute([$thumbId, $productId]);
            $t = $ts->fetchColumn();
            $thumb = $t === false ? null : (string) $t;
        }
        if ($thumb === null) {
            $is = $this->pdo->prepare('SELECT path_thumb FROM product_images WHERE product_id = ? ORDER BY is_primary DESC, sort_order, id LIMIT 1');
            $is->execute([$productId]);
            $t = $is->fetchColumn();
            $thumb = $t === false ? null : (string) $t;
        }
        return [
            'ok' => true, 'product_id' => $productId, 'variant_id' => $variantId,
            'name' => (string) $p['name'], 'variant_label' => $label,
            'sku' => $sku === null ? null : (string) $sku,
            'unit_price' => $unit, 'cost_cents' => $cost, 'thumbnail' => $thumb,
        ];
    }
}

<?php
declare(strict_types=1);

namespace App\Orders;

use App\Catalog\Stock;
use PDO;

/**
 * Orders' stock port, backed by task 04's real stock service (App\Catalog\Stock).
 * reserve and release delegate to it, so there is one set of stock rules and one movement log.
 * heldForOrder is orders-only: what an order still holds, from the movement log.
 * Known limit: task 04's release() does not take an admin id, so a returned-stock movement has no admin
 * attached. The order's own timeline (order_events) still records who cancelled.
 */
final class DbStock implements StockPort
{
    private Stock $stock;

    public function __construct(private PDO $pdo)
    {
        $this->stock = new Stock($pdo);
    }

    public function reserve(int $productId, ?int $variantId, int $qty, ?int $orderId, ?string $note = null): array
    {
        $r = $this->stock->reserve($productId, $variantId, $qty, $orderId, (string) ($note ?? ''));
        return $r->ok
            ? ['ok' => true, 'available' => null]
            : ['ok' => false, 'available' => max(0, (int) ($r->available ?? 0))];
    }

    public function release(int $productId, ?int $variantId, int $qty, string $reason, ?int $orderId, ?string $note, ?int $adminId): void
    {
        $r = $this->stock->release($productId, $variantId, $qty, $reason, $orderId, (string) ($note ?? ''));
        if (!$r->ok && $r->code !== 'not_found') {
            throw new \RuntimeException('Stock could not be returned: ' . $r->message);
        }
        // not_found: the product or variant was removed since the order. There is nothing to give back to.
    }

    public function heldForOrder(int $orderId): array
    {
        $st = $this->pdo->prepare("SELECT product_id, variant_id, SUM(quantity_change) AS net FROM stock_movements WHERE order_id = ? AND reason IN ('order', 'cancel') GROUP BY product_id, variant_id");
        $st->execute([$orderId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if ((int) $r['net'] < 0) {
                $out[] = ['product_id' => (int) $r['product_id'], 'variant_id' => $r['variant_id'] === null ? null : (int) $r['variant_id'], 'qty' => -(int) $r['net']];
            }
        }
        return $out;
    }
}

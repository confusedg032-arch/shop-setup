<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use App\Core\Db;
use PDO;

/**
 * Stock service. THE way to change stock (orders in task 05 call reserve() and release()).
 *
 *   $stock = Stock::make();                                   // or new Stock($pdo)
 *   $r = $stock->reserve($productId, $variantId, $qty, $orderId);   // StockResult
 *   if (!$r->ok) { ... $r->code ('not_enough_stock'|'not_found'|'invalid'), $r->message ... }
 *   $stock->release($productId, $variantId, $qty, 'cancel', $orderId);
 *   $stock->adjust($productId, $variantId, +5, 'manual', 'Recount', $adminUserId);
 *
 * Rules:
 *  - Runs inside the caller's transaction when one is open; otherwise opens its own.
 *  - reserve() and negative adjust() are ONE guarded UPDATE ("... WHERE stock >= qty OR backorder"), so two
 *    buyers of the last item cannot both win. No read-then-write.
 *  - A product with variants keeps stock on its variants (pass the variant id). A product without variants
 *    keeps stock on itself (variant id must be null). They are never mixed.
 *  - Stock never goes below zero unless the product allows backorder.
 *  - Products with track_stock = 0 are never changed and never run out (reserve/release succeed and write nothing).
 *  - Every change writes one stock_movements row.
 *  - "Not enough stock" is a normal answer (StockResult), not an exception. A failed reserve writes nothing and
 *    does not roll back the caller's transaction; the caller decides.
 */
final class Stock
{
    public const MAX_QTY = 1000000;
    public const ADJUST_REASONS = ['manual', 'correction', 'return'];
    public const RELEASE_REASONS = ['cancel', 'return'];

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /** Take $quantity from a product or variant. */
    public function reserve(int $productId, ?int $variantId, int $quantity, ?int $orderId = null, string $note = ''): StockResult
    {
        if ($quantity < 1 || $quantity > self::MAX_QTY) {
            return StockResult::fail(StockResult::INVALID, 'Quantity must be a whole number of 1 or more.');
        }
        return Db::transaction($this->pdo, function () use ($productId, $variantId, $quantity, $orderId, $note): StockResult {
            return $this->take($productId, $variantId, $quantity, 'order', $orderId, $note, null);
        });
    }

    /** Give $quantity back (cancelled or returned order). */
    public function release(int $productId, ?int $variantId, int $quantity, string $reason = 'cancel', ?int $orderId = null, string $note = ''): StockResult
    {
        if ($quantity < 1 || $quantity > self::MAX_QTY) {
            return StockResult::fail(StockResult::INVALID, 'Quantity must be a whole number of 1 or more.');
        }
        if (!in_array($reason, self::RELEASE_REASONS, true)) {
            return StockResult::fail(StockResult::INVALID, 'Release reason must be cancel or return.');
        }
        return Db::transaction($this->pdo, function () use ($productId, $variantId, $quantity, $reason, $orderId, $note): StockResult {
            return $this->give($productId, $variantId, $quantity, $reason, $orderId, $note, null);
        });
    }

    /** Manual change by an admin. $change may be negative. Reason and note are required. */
    public function adjust(int $productId, ?int $variantId, int $change, string $reason, string $note, ?int $adminUserId): StockResult
    {
        $note = trim($note);
        if ($change === 0 || abs($change) > self::MAX_QTY) {
            return StockResult::fail(StockResult::INVALID, 'Enter a whole number that is not zero.');
        }
        if (!in_array($reason, self::ADJUST_REASONS, true)) {
            return StockResult::fail(StockResult::INVALID, 'Choose a reason: manual, correction or return.');
        }
        if ($note === '') {
            return StockResult::fail(StockResult::INVALID, 'A note is required.');
        }
        return Db::transaction($this->pdo, function () use ($productId, $variantId, $change, $reason, $note, $adminUserId): StockResult {
            $t = $this->target($productId, $variantId);
            if ($t instanceof StockResult) {
                return $t;
            }
            if (!$t['track']) {
                return StockResult::fail(StockResult::INVALID, 'Stock is not tracked for this product. Turn on "Track stock" first.');
            }
            return $change < 0
                ? $this->take($productId, $variantId, -$change, $reason, null, $note, $adminUserId)
                : $this->give($productId, $variantId, $change, $reason, null, $note, $adminUserId);
        });
    }

    /** Current stock of a product or variant (null when it does not exist). */
    public function level(int $productId, ?int $variantId = null): ?int
    {
        if ($variantId !== null) {
            $st = $this->pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ? AND product_id = ?');
            $st->execute([$variantId, $productId]);
        } else {
            $st = $this->pdo->prepare('SELECT stock_quantity FROM products WHERE id = ?');
            $st->execute([$productId]);
        }
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    // ---- internals -------------------------------------------------------------------------------------------

    /** @return array{track:bool,backorder:bool,active:bool}|StockResult */
    private function target(int $productId, ?int $variantId): array|StockResult
    {
        $st = $this->pdo->prepare('SELECT track_stock, allow_backorder, has_variants, deleted_at FROM products WHERE id = ?');
        $st->execute([$productId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p || $p['deleted_at'] !== null) {
            return StockResult::fail(StockResult::NOT_FOUND, 'This product no longer exists.');
        }
        $hasVariants = (int) $p['has_variants'] === 1;
        if ($hasVariants && $variantId === null) {
            return StockResult::fail(StockResult::INVALID, 'This product has variants. Choose a variant.');
        }
        if (!$hasVariants && $variantId !== null) {
            return StockResult::fail(StockResult::INVALID, 'This product has no variants.');
        }
        $active = true;
        if ($variantId !== null) {
            $sv = $this->pdo->prepare('SELECT is_active FROM product_variants WHERE id = ? AND product_id = ?');
            $sv->execute([$variantId, $productId]);
            $v = $sv->fetch(PDO::FETCH_ASSOC);
            if (!$v) {
                return StockResult::fail(StockResult::NOT_FOUND, 'This variant no longer exists.');
            }
            $active = (int) $v['is_active'] === 1;
        }
        return ['track' => (int) $p['track_stock'] === 1, 'backorder' => (int) $p['allow_backorder'] === 1, 'active' => $active];
    }

    private function take(int $productId, ?int $variantId, int $qty, string $reason, ?int $orderId, string $note, ?int $adminId): StockResult
    {
        $t = $this->target($productId, $variantId);
        if ($t instanceof StockResult) {
            return $t;
        }
        if (!$t['active']) {
            return StockResult::fail(StockResult::NOT_FOUND, 'This option is no longer available.');
        }
        if (!$t['track']) {
            return StockResult::ok(0); // not tracked: never runs out, nothing to write
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($variantId === null) {
            $st = $this->pdo->prepare(
                'UPDATE products SET stock_quantity = stock_quantity - ?, updated_at = ?
                 WHERE id = ? AND has_variants = 0 AND track_stock = 1 AND (stock_quantity >= ? OR allow_backorder = 1)'
            );
            $st->execute([$qty, $now, $productId, $qty]);
        } else {
            $st = $this->pdo->prepare(
                'UPDATE product_variants SET stock_quantity = stock_quantity - ?, updated_at = ?
                 WHERE id = ? AND product_id = ? AND is_active = 1
                   AND (stock_quantity >= ? OR EXISTS (SELECT 1 FROM products pp WHERE pp.id = ? AND pp.allow_backorder = 1))'
            );
            $st->execute([$qty, $now, $variantId, $productId, $qty, $productId]);
        }
        if ($st->rowCount() !== 1) {
            $left = max(0, (int) $this->level($productId, $variantId));
            return StockResult::fail(
                StockResult::NOT_ENOUGH,
                $left > 0 ? "Not enough stock. Only $left left." : 'Out of stock.',
                $left
            );
        }
        $after = (int) $this->level($productId, $variantId);
        $this->movement($productId, $variantId, -$qty, $reason, $orderId, $note, $adminId);
        return StockResult::ok($after);
    }

    private function give(int $productId, ?int $variantId, int $qty, string $reason, ?int $orderId, string $note, ?int $adminId): StockResult
    {
        $t = $this->target($productId, $variantId);
        if ($t instanceof StockResult) {
            return $t;
        }
        if (!$t['track']) {
            return StockResult::ok(0);
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($variantId === null) {
            $st = $this->pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ?, updated_at = ? WHERE id = ? AND has_variants = 0');
            $st->execute([$qty, $now, $productId]);
        } else {
            $st = $this->pdo->prepare('UPDATE product_variants SET stock_quantity = stock_quantity + ?, updated_at = ? WHERE id = ? AND product_id = ?');
            $st->execute([$qty, $now, $variantId, $productId]);
        }
        if ($st->rowCount() !== 1) {
            return StockResult::fail(StockResult::NOT_FOUND, 'Could not find the stock record.');
        }
        $this->movement($productId, $variantId, $qty, $reason, $orderId, $note, $adminId);
        return StockResult::ok((int) $this->level($productId, $variantId));
    }

    /** Also used by Variants when it has to move or write off stock while restructuring. */
    public function movement(int $productId, ?int $variantId, int $change, string $reason, ?int $orderId, string $note, ?int $adminId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO stock_movements (product_id, variant_id, quantity_change, reason, order_id, note, admin_user_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$productId, $variantId, $change, $reason, $orderId, mb_substr($note, 0, 255), $adminId, $now, $now]);
    }
}

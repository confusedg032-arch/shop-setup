<?php
declare(strict_types=1);

namespace App\Orders;

/**
 * What orders need from task 04's stock service. Every method runs inside the caller's transaction.
 * Reserve must be atomic: the UPDATE itself checks that enough stock exists.
 */
interface StockPort
{
    /** @return array{ok:bool,available:?int}  ok=false means not enough stock (nothing changed). */
    public function reserve(int $productId, ?int $variantId, int $qty, ?int $orderId, ?string $note = null): array;

    public function release(int $productId, ?int $variantId, int $qty, string $reason, ?int $orderId, ?string $note, ?int $adminId): void;

    /**
     * Net quantity still held for an order (reserved minus already returned), one row per product and variant.
     * This is what makes "cancel returns stock exactly once" true even if cancel is called twice.
     * @return array<int,array{product_id:int,variant_id:?int,qty:int}>
     */
    public function heldForOrder(int $orderId): array;
}

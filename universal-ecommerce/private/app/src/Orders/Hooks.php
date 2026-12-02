<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\Logger;

/**
 * The two places other tasks plug into orders. Keep this file tiny.
 *
 * Discount hook (task 06 registers the real one):
 *   Hooks::setDiscountResolver(fn (string $subtotal, string $phone, ?string $code): array => [
 *       'amount' => '50.00',     // DECIMAL string, 0.00 or more, never above the subtotal (it is capped anyway)
 *       'code' => 'EID50',       // the code that applied, or null
 *       'message' => null,       // text for the customer, for example "Code expired"
 *   ]);
 *
 * Order events (tasks 06 and 08 add listeners):
 *   Hooks::listen('created', fn (array $order) => ...);
 *   Hooks::listen('status_changed', fn (array $order, string $from, string $to) => ...);
 * A listener that throws is logged and skipped. It can never undo an order.
 */
final class Hooks
{
    public const EVENTS = ['created', 'status_changed'];

    private static ?\Closure $discount = null;
    private static ?\Closure $redemption = null;
    /** @var array<string,\Closure[]> */
    private static array $listeners = ['created' => [], 'status_changed' => []];

    public static function setDiscountResolver(?\Closure $fn): void
    {
        self::$discount = $fn;
    }

    /** @return array{amount:string,code:?string,message:?string} */
    public static function discount(string $subtotal, string $phone, ?string $code): array
    {
        $none = ['amount' => '0.00', 'code' => null, 'message' => null];
        if (self::$discount === null) {
            return $none;
        }
        $r = (self::$discount)($subtotal, $phone, $code);
        if (!is_array($r)) {
            return $none;
        }
        return [
            'amount' => (string) ($r['amount'] ?? '0.00'),
            'code' => isset($r['code']) && $r['code'] !== '' ? (string) $r['code'] : null,
            'message' => isset($r['message']) && $r['message'] !== '' ? (string) $r['message'] : null,
        ];
    }

    /**
     * Task 06. Runs INSIDE the order's own database transaction, right after the order row has its id.
     * fn (int $orderId, string $code, string $phone, string $discountAmount): ?string
     * Return null when the use was recorded, or a message for the customer when it was not (the order is then rolled back).
     * A throw also rolls the order back. Nothing is registered by default, so orders without task 06 work as before.
     */
    public static function setRedemptionStep(?\Closure $fn): void
    {
        self::$redemption = $fn;
    }

    /** @return string|null null = fine (or no step registered); otherwise the message for the customer */
    public static function redeem(int $orderId, string $code, string $phone, string $amount): ?string
    {
        return self::$redemption === null ? null : (self::$redemption)($orderId, $code, $phone, $amount);
    }

    public static function listen(string $event, \Closure $fn): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            throw new \InvalidArgumentException('Unknown order event: ' . $event);
        }
        self::$listeners[$event][] = $fn;
    }

    /** Calls every listener. Returns how many failed. Never throws. */
    public static function dispatch(string $event, mixed ...$args): int
    {
        $failed = 0;
        foreach (self::$listeners[$event] ?? [] as $fn) {
            try {
                $fn(...$args);
            } catch (\Throwable $e) {
                $failed++;
                // Log the class and message only; never the order data.
                Logger::error('Order event listener failed', ['event' => $event, 'error' => get_class($e) . ': ' . $e->getMessage()]);
            }
        }
        return $failed;
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$discount = null;
        self::$redemption = null;
        self::$listeners = ['created' => [], 'status_changed' => []];
    }
}

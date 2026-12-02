<?php
declare(strict_types=1);

namespace App\Coupons;

use App\Core\App;
use App\Core\Logger;
use App\Customers\Customers;
use App\Orders\Hooks;
use App\Orders\Money;
use PDO;

/**
 * Plugs coupons and customers into task 05's hooks. Called from routes/admin_coupons.php, which the front controller
 * loads on every API request, so the checkout (later task) and the admin order screens both get it.
 *
 *  - discount resolver:  CouponRules::evaluate(), calculates and checks only, records nothing
 *  - redemption step:    Redemption::redeem(), runs inside the order's transaction (Hooks::redeem)
 *  - status_changed:     cancelled -> Redemption::release()  (once only)
 *  - created:            Customers::recordOrder()            (failure is logged and never undoes the order)
 */
final class Wiring
{
    private static bool $done = false;

    /** $pdo is for tests; the site uses App::db() at call time. */
    public static function register(?PDO $pdo = null, bool $force = false): void
    {
        if (self::$done && !$force) {
            return;
        }
        self::$done = true;
        $db = static fn(): PDO => $pdo ?? App::db();

        Hooks::setDiscountResolver(static function (string $subtotal, string $phone, ?string $code) use ($db): array {
            $r = CouponRules::evaluate($db(), $code, max(0, (int) Money::cents($subtotal)), $phone);
            return ['amount' => Money::dec($r['discount']), 'code' => $r['code'], 'message' => $r['message']];
        });
        Hooks::setRedemptionStep(static fn(int $orderId, string $code, string $phone, string $amount): ?string => Redemption::redeem($db(), $orderId, $code, $phone, $amount));

        Hooks::listen('status_changed', static function (array $order, string $from, string $to) use ($db): void {
            if ($to === 'cancelled') {
                Redemption::release($db(), (int) $order['id']);
            }
        });
        Hooks::listen('created', static function (array $order) use ($db): void {
            try {
                Customers::recordOrder($db(), $order);
            } catch (\Throwable $e) {
                Logger::error('Could not link order to a customer', ['order_id' => $order['id'] ?? null, 'error' => get_class($e)]);
            }
        });
    }
}

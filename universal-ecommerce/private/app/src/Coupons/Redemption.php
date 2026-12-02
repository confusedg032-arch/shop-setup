<?php
declare(strict_types=1);

namespace App\Coupons;

use App\Core\Db;
use PDO;

/**
 * Records and releases coupon uses. Both are safe when two orders arrive at the same moment.
 *
 * redeem() runs INSIDE the order's own transaction (OrderService calls it through Hooks::redeem):
 *   1. one guarded UPDATE raises used_count only while the coupon is active, inside its dates and below its total limit.
 *      It also takes the coupon row's lock, so a second order using the same code waits here until the first one commits or
 *      rolls back, then re-checks against the new count.
 *   2. one guarded INSERT ... SELECT writes the redemption row only while this phone is under the per-customer limit.
 *      (MySQL cannot do both in a single statement; the lock from step 1 is what makes the pair safe.)
 * On any failure it returns a message and the caller rolls the whole order back, which also undoes step 1.
 *
 * release() is called when an order is cancelled. A redemption is released once only: the UPDATE that sets released_at
 * is conditional on released_at IS NULL, and the counter only goes down when that UPDATE changed a row.
 */
final class Redemption
{
    public const MSG_LIMIT = 'This code has just reached its limit';
    public const MSG_CUSTOMER = 'You have already used this code';

    /** @return string|null null = recorded; otherwise the customer message (nothing was kept) */
    public static function redeem(PDO $pdo, int $orderId, string $code, string $phone, string $amount): ?string
    {
        $now = gmdate('Y-m-d H:i:s');
        $code = CouponRules::normalizeCode($code) ?? '';
        $up = $pdo->prepare(
            'UPDATE coupons SET used_count = used_count + 1, updated_at = ?
             WHERE code = ? AND is_active = 1 AND (starts_at IS NULL OR starts_at <= ?) AND (ends_at IS NULL OR ends_at >= ?)
               AND (usage_limit IS NULL OR used_count < usage_limit)'
        );
        $up->execute([$now, $code, $now, $now]);
        if ($up->rowCount() !== 1) {
            $q = $pdo->prepare('SELECT is_active, starts_at, ends_at FROM coupons WHERE code = ?');
            $q->execute([$code]);
            $c = $q->fetch(PDO::FETCH_ASSOC);
            $valid = $c && (int) $c['is_active'] === 1 && ($c['starts_at'] === null || (string) $c['starts_at'] <= $now) && ($c['ends_at'] === null || (string) $c['ends_at'] >= $now);
            return $valid ? self::MSG_LIMIT : CouponRules::NOT_VALID;
        }
        $ins = $pdo->prepare(
            'INSERT INTO coupon_redemptions (coupon_id, order_id, customer_phone, discount_amount, released_at, created_at, updated_at)
             SELECT c.id, ?, ?, ?, NULL, ?, ? FROM coupons c
             WHERE c.code = ? AND (c.per_customer_limit IS NULL OR
               (SELECT COUNT(*) FROM coupon_redemptions r WHERE r.coupon_id = c.id AND r.customer_phone = ? AND r.released_at IS NULL) < c.per_customer_limit)'
        );
        $ins->execute([$orderId, $phone, $amount, $now, $now, $code, $phone]);
        return $ins->rowCount() === 1 ? null : self::MSG_CUSTOMER;
    }

    /** Gives back the use(s) of a cancelled order. Safe to call again and again. Returns how many were released now. */
    public static function release(PDO $pdo, int $orderId): int
    {
        return (int) Db::transaction($pdo, static function (PDO $pdo) use ($orderId): int {
            $rows = $pdo->prepare('SELECT id, coupon_id FROM coupon_redemptions WHERE order_id = ? AND released_at IS NULL');
            $rows->execute([$orderId]);
            $now = gmdate('Y-m-d H:i:s');
            $n = 0;
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $mark = $pdo->prepare('UPDATE coupon_redemptions SET released_at = ?, updated_at = ? WHERE id = ? AND released_at IS NULL');
                $mark->execute([$now, $now, (int) $r['id']]);
                if ($mark->rowCount() === 1) {
                    $pdo->prepare('UPDATE coupons SET used_count = used_count - 1, updated_at = ? WHERE id = ? AND used_count > 0')->execute([$now, (int) $r['coupon_id']]);
                    $n++;
                }
            }
            return $n;
        });
    }
}

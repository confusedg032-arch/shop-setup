<?php
declare(strict_types=1);

namespace App\Coupons;

use App\Orders\Money;
use App\Orders\Phone;
use PDO;

/**
 * The ONE place that decides whether a code can be used and how much it takes off.
 * The discount hook (checkout), the preview function and the admin tests all call evaluate(), so they cannot disagree.
 * This only calculates and checks. It records nothing (see Redemption for that).
 *
 * Customer messages: unknown, inactive, not-yet-started and expired codes all give NOT_VALID, on purpose,
 * so nobody can learn which codes exist. The other failures are specific.
 */
final class CouponRules
{
    public const NOT_VALID = 'This code is not valid';
    public const CODE_MIN = 3;
    public const CODE_MAX = 30;

    /** "eid-50" -> "EID-50". Null when the text is not an allowed code (3 to 30 letters, digits, hyphen, underscore). */
    public static function normalizeCode(?string $code): ?string
    {
        $c = strtoupper(trim((string) $code));
        return preg_match('/^[A-Z0-9_\-]{' . self::CODE_MIN . ',' . self::CODE_MAX . '}$/D', $c) ? $c : null;
    }

    /**
     * @param string|null $nowUtc "Y-m-d H:i:s" (UTC); defaults to now
     * @return array{ok:bool,code:?string,discount:int,message:?string,coupon:?array,reason:string}
     *   discount is in paisa (whole cents). reason is for logs and tests only, never shown to customers:
     *   none | not_valid | minimum | limit_reached | customer_limit | phone_needed
     */
    public static function evaluate(PDO $pdo, ?string $code, int $subtotalCents, ?string $phone, ?string $nowUtc = null): array
    {
        $none = ['ok' => true, 'code' => null, 'discount' => 0, 'message' => null, 'coupon' => null, 'reason' => 'none'];
        if ($code === null || trim($code) === '') {
            return $none;
        }
        $fail = static fn(string $reason, string $msg): array => ['ok' => false, 'code' => null, 'discount' => 0, 'message' => $msg, 'coupon' => null, 'reason' => $reason];

        $norm = self::normalizeCode($code);
        if ($norm === null) {
            return $fail('not_valid', self::NOT_VALID);
        }
        $st = $pdo->prepare('SELECT * FROM coupons WHERE code = ?');
        $st->execute([$norm]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        if (!$c || (int) $c['is_active'] !== 1
            || ($c['starts_at'] !== null && (string) $c['starts_at'] > $now)
            || ($c['ends_at'] !== null && (string) $c['ends_at'] < $now)) {
            return $fail('not_valid', self::NOT_VALID);
        }

        $min = Money::cents($c['min_subtotal']);
        if ($min !== null && $subtotalCents < $min) {
            return $fail('minimum', 'Minimum order is ' . self::taka($min) . ' taka');
        }
        if ($c['usage_limit'] !== null && (int) $c['used_count'] >= (int) $c['usage_limit']) {
            return $fail('limit_reached', 'This code has been used up');
        }
        if ($c['per_customer_limit'] !== null) {
            $p = Phone::normalize((string) $phone);
            if ($p === null) {
                return $fail('phone_needed', 'Enter your phone number to use this code');
            }
            $n = $pdo->prepare('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ? AND customer_phone = ? AND released_at IS NULL');
            $n->execute([(int) $c['id'], $p]);
            if ((int) $n->fetchColumn() >= (int) $c['per_customer_limit']) {
                return $fail('customer_limit', 'You have already used this code');
            }
        }
        return ['ok' => true, 'code' => (string) $c['code'], 'discount' => self::discount($c, $subtotalCents), 'message' => null, 'coupon' => $c, 'reason' => 'none'];
    }

    /**
     * Discount in paisa for a subtotal in paisa. Percent: rounded half up to two decimals, then limited by max_discount.
     * Never more than the subtotal. Delivery is not part of the subtotal and is never discounted.
     */
    public static function discount(array $coupon, int $subtotalCents): int
    {
        if ($subtotalCents <= 0) {
            return 0;
        }
        $value = (int) Money::cents($coupon['discount_value']); // 12.50 percent -> 1250
        if ($coupon['discount_type'] === 'percent') {
            // subtotal * value / 100 percent, in paisa, rounded half up: floor(x + 1/2)
            $d = intdiv(2 * $subtotalCents * $value + 10000, 20000);
            $max = Money::cents($coupon['max_discount']);
            if ($max !== null) {
                $d = min($d, $max);
            }
        } else {
            $d = $value;
        }
        return max(0, min($d, $subtotalCents));
    }

    /** 150000 -> "1500", 150050 -> "1500.50" */
    public static function taka(int $cents): string
    {
        return $cents % 100 === 0 ? (string) intdiv($cents, 100) : Money::dec($cents);
    }
}

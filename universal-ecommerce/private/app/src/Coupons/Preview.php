<?php
declare(strict_types=1);

namespace App\Coupons;

use App\Core\App;
use App\Orders\Money;
use PDO;

/**
 * For the storefront cart (a later task; there is no HTTP route yet).
 *   Preview::check('EID50', '1800.00', '01712345678')
 *     => ['valid' => true, 'code' => 'EID50', 'discount' => '180.00', 'subtotal' => '1800.00', 'message' => null]
 *     => ['valid' => false, 'code' => null, 'discount' => '0.00', 'subtotal' => '1800.00', 'message' => 'This code is not valid']
 * Uses CouponRules::evaluate(), exactly what the order uses. It is only a preview: the real check and the
 * redemption happen again, atomically, when the order is saved. An empty code is "valid" with no discount.
 */
final class Preview
{
    public static function check(string $code, string $subtotal, string $phone, ?PDO $pdo = null): array
    {
        $cents = Money::cents($subtotal) ?? 0;
        $r = CouponRules::evaluate($pdo ?? App::db(), $code, max(0, $cents), $phone);
        return [
            'valid' => $r['ok'] && $r['code'] !== null,
            'code' => $r['code'],
            'discount' => Money::dec($r['discount']),
            'subtotal' => Money::dec(max(0, $cents)),
            'message' => $r['message'],
        ];
    }
}

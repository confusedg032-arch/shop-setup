<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\App;

/** Reads the settings keys task 07's screen will write. Safe defaults when a key is missing or broken. */
final class OrderSettings
{
    /** @var \Closure(string):?string */
    private \Closure $get;

    public function __construct(?\Closure $get = null)
    {
        $this->get = $get ?? static fn(string $k): ?string => App::settings()->get($k);
    }

    public function shopName(): string
    {
        $v = trim((string) ($this->get)('shop_name'));
        return $v !== '' ? $v : 'Shop';
    }

    /**
     * Delivery charge in paisa. Free over a limit when delivery_free_over is set.
     * delivery_areas is a JSON list of {"key","label","charge"}; the order's area text is matched against key or label.
     * Free-over is checked against the subtotal before any discount.
     */
    public function deliveryCharge(int $subtotalCents, string $area): int
    {
        $free = Money::cents(trim((string) ($this->get)('delivery_free_over')));
        if ($free !== null && $free > 0 && $subtotalCents >= $free) {
            return 0;
        }
        $charge = Money::cents(trim((string) ($this->get)('delivery_charge_default')));
        $charge = ($charge === null || $charge < 0) ? 0 : $charge;

        $areas = json_decode((string) ($this->get)('delivery_areas'), true);
        if (is_array($areas)) {
            $needle = mb_strtolower(trim($area));
            foreach ($areas as $a) {
                if (!is_array($a) || $needle === '') {
                    continue;
                }
                if (mb_strtolower(trim((string) ($a['key'] ?? ''))) === $needle || mb_strtolower(trim((string) ($a['label'] ?? ''))) === $needle) {
                    $c = Money::cents(is_scalar($a['charge'] ?? null) ? (string) $a['charge'] : '');
                    if ($c !== null && $c >= 0) {
                        return $c;
                    }
                }
            }
        }
        return $charge;
    }
}

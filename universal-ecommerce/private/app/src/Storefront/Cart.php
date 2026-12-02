<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Catalog\Catalog;
use App\Coupons\Preview;
use App\Orders\Money;
use App\Orders\OrderSettings;

/**
 * The cart: lines live in the storefront session (a product, an optional variant and a quantity)
 * and are re-read from the catalog on every request. A price, a name, a photo or a stock count is
 * never taken from the session, so an old tab cannot hold yesterday's price.
 *
 * Totals are computed in one pure-ish function used by the cart, the checkout and the summary, and
 * they use the same rules as the order service: CouponRules through Coupons\Preview and the delivery
 * charge from OrderSettings.
 */
final class Cart
{
    public const MAX_LINES = 30;
    public const MAX_QTY = 20;

    public function __construct(private Catalog $catalog, private ?OrderSettings $settings = null)
    {
    }

    public static function make(): self
    {
        return new self(Catalog::make(), new OrderSettings());
    }

    public static function key(int $productId, ?int $variantId): string
    {
        return substr(sha1($productId . '|' . ($variantId ?? 0)), 0, 12);
    }

    /**
     * Hydrated lines, read from the database now. Lines whose product is unpublished, deleted or
     * sold out are dropped; a quantity above the available stock is reduced. Both are reported.
     *
     * @return array{lines:array<int,array>,messages:array<int,string>}
     */
    public function lines(): array
    {
        $stored = Session::cart();
        $out = [];
        $messages = [];
        $changed = false;
        foreach ($stored as $line) {
            $product = $this->catalog->findById($line['product_id']);
            if ($product === null) {
                $changed = true;
                $messages[] = Strings::get('cart.gone');
                continue;
            }
            $variant = null;
            if ($line['variant_id'] !== null) {
                foreach ($product['variants'] as $v) {
                    if ((int) $v['id'] === $line['variant_id']) {
                        $variant = $v;
                        break;
                    }
                }
                if ($variant === null) {
                    $changed = true;
                    $messages[] = Strings::get('cart.gone');
                    continue;
                }
            }
            $available = $this->available($product, $variant);
            if ($available === 0) {
                $changed = true;
                $messages[] = Strings::t('cart.line_problem', [0]);
                continue;
            }
            $qty = max(1, min(self::MAX_QTY, $line['quantity'], $available));
            if ($qty !== $line['quantity']) {
                $changed = true;
                $messages[] = Strings::t('cart.stock_changed', [$qty]);
            }
            $price = $variant['price'] ?? $product['price'];
            $regular = $variant['regular_price'] ?? $product['regular_price'];
            $onSale = (bool) ($variant['on_sale'] ?? $product['on_sale']);
            $unit = Money::cents($price) ?? 0;
            $out[] = [
                'key' => self::key((int) $product['id'], $line['variant_id']),
                'product_id' => (int) $product['id'],
                'variant_id' => $line['variant_id'],
                'name' => (string) $product['name'],
                'slug' => (string) $product['slug'],
                'option_label' => $variant['label'] ?? '',
                'image' => $product['image']['thumb'] ?? null,
                'alt' => (string) ($product['image']['alt'] ?? '') ?: (string) $product['name'],
                'quantity' => $qty,
                'available' => $available,
                'unit_price' => (string) $price,
                'regular_price' => (string) $regular,
                'on_sale' => $onSale,
                'line_total' => Money::dec($unit * $qty),
                'line_total_text' => Format::money($unit * $qty),
                'unit_price_text' => Format::money($unit),
            ];
        }
        if ($changed) {
            Session::setCart(array_map(static fn (array $l): array => [
                'key' => $l['key'], 'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => $l['quantity'],
            ], $out));
        }
        return ['lines' => $out, 'messages' => array_values(array_unique($messages))];
    }

    /** Add a quantity. The stock is read again here, and the result says so when it was clamped. */
    public function add(int $productId, ?int $variantId, int $quantity): array
    {
        $product = $this->catalog->findById($productId);
        if ($product === null) {
            return ['ok' => false, 'message' => Strings::get('cart.gone')];
        }
        $variant = null;
        if ($product['has_variants']) {
            foreach ($product['variants'] as $v) {
                if ($variantId !== null && (int) $v['id'] === $variantId) {
                    $variant = $v;
                    break;
                }
            }
            if ($variant === null) {
                return ['ok' => false, 'message' => Strings::get('product.choose_first')];
            }
        } elseif ($variantId !== null) {
            // A crafted variant id on a product without options is ignored, never trusted.
            $variantId = null;
        }
        $available = $this->available($product, $variant);
        if ($available === 0) {
            return ['ok' => false, 'message' => Strings::get('product.out')];
        }
        $key = self::key($productId, $variantId);
        $stored = Session::cart();
        $found = false;
        foreach ($stored as $i => $line) {
            if ($line['key'] === $key) {
                $have = $line['quantity'];
                $wanted = $have + max(1, min(self::MAX_QTY, $quantity));
                $stored[$i]['quantity'] = min($available, self::MAX_QTY, $wanted);
                $found = true;
                $clamped = $wanted > $stored[$i]['quantity'];
                Session::setCart($stored);
                return ['ok' => true, 'message' => $clamped ? Strings::t('cart.stock_changed', [$stored[$i]['quantity']]) : Strings::get('product.added')];
            }
        }
        if (!$found && count($stored) >= self::MAX_LINES) {
            return ['ok' => false, 'message' => Strings::t('cart.max_lines', [self::MAX_LINES])];
        }
        $wanted = max(1, min(self::MAX_QTY, $quantity, $available));
        $stored[] = ['key' => $key, 'product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $wanted];
        Session::setCart($stored);
        return ['ok' => true, 'message' => $wanted < $quantity ? Strings::t('cart.stock_changed', [$wanted]) : Strings::get('product.added')];
    }

    public function setQuantity(string $key, int $quantity): array
    {
        $stored = Session::cart();
        foreach ($stored as $i => $line) {
            if ($line['key'] !== $key) {
                continue;
            }
            $product = $this->catalog->findById($line['product_id']);
            if ($product === null) {
                unset($stored[$i]);
                Session::setCart(array_values($stored));
                return ['ok' => true, 'message' => Strings::get('cart.removed')];
            }
            $variant = null;
            foreach ($product['variants'] as $v) {
                if ($line['variant_id'] !== null && (int) $v['id'] === $line['variant_id']) {
                    $variant = $v;
                }
            }
            if ($quantity <= 0) {
                unset($stored[$i]);
                Session::setCart(array_values($stored));
                return ['ok' => true, 'message' => Strings::get('cart.removed')];
            }
            $available = $this->available($product, $variant);
            if ($available === 0) {
                unset($stored[$i]);
                Session::setCart(array_values($stored));
                return ['ok' => true, 'message' => Strings::get('cart.removed')];
            }
            $clamped = max(1, min(self::MAX_QTY, $quantity, $available));
            $stored[$i]['quantity'] = $clamped;
            Session::setCart(array_values($stored));
            if ($clamped < $quantity) {
                return ['ok' => true, 'message' => Strings::t('cart.stock_changed', [$clamped])];
            }
            return ['ok' => true, 'message' => Strings::get('cart.updated')];
        }
        return ['ok' => false, 'message' => Strings::get('cart.removed')];
    }

    public function remove(string $key): void
    {
        $stored = array_values(array_filter(Session::cart(), static fn (array $l): bool => $l['key'] !== $key));
        Session::setCart($stored);
    }

    public function count(): int
    {
        return Session::cartCount();
    }

    public function isEmpty(): bool
    {
        return $this->count() === 0;
    }

    /** Lines ready for the order service: product id, variant id, quantity only. */
    public function orderLines(): array
    {
        $out = [];
        foreach (Session::cart() as $line) {
            $out[] = ['product_id' => $line['product_id'], 'variant_id' => $line['variant_id'], 'quantity' => $line['quantity']];
        }
        return $out;
    }

    /**
     * The one totals function. Delivery is 0 for an empty cart; the coupon is re-checked against
     * today's subtotal and the phone the checkout has typed so far.
     *
     * @param array<int,array> $lines hydrated lines
     * @return array{subtotal:string,discount:string,delivery:string,total:string,subtotal_text:string,
     *   discount_text:string,delivery_text:string,total_text:string,coupon:?string,coupon_message:?string,
     *   free_delivery:bool,remaining_for_free:string,remaining_for_free_text:string,free_over_text:string,quantity:int}
     */
    public function totals(array $lines, string $area = '', string $phone = ''): array
    {
        $subtotal = 0;
        $quantity = 0;
        foreach ($lines as $line) {
            $subtotal += Money::cents($line['line_total']) ?? 0;
            $quantity += (int) $line['quantity'];
        }
        $settings = $this->settings ?? new OrderSettings();
        $discount = 0;
        $coupon = Session::coupon();
        $couponMessage = null;
        $applied = null;
        if ($coupon !== null && $subtotal > 0) {
            $check = Preview::check($coupon, Money::dec($subtotal), $phone);
            if ($check['valid']) {
                $discount = Money::cents($check['discount']) ?? 0;
                $applied = $check['code'];
            } else {
                $couponMessage = $check['message'];
            }
        }
        $delivery = $subtotal === 0 ? 0 : $settings->deliveryCharge($subtotal, $area);
        $total = max(0, $subtotal - $discount + $delivery);

        $freeOver = Money::cents((string) $settings->deliveryCharge(0, ''));
        $freeThreshold = 0;
        try {
            $freeThreshold = (int) (Money::cents(self::setting('delivery_free_over')) ?? 0);
        } catch (\Throwable) {
            $freeThreshold = 0;
        }
        $remaining = $freeThreshold > 0 ? max(0, $freeThreshold - $subtotal) : 0;

        return [
            'subtotal' => Money::dec($subtotal),
            'discount' => Money::dec($discount),
            'delivery' => Money::dec($delivery),
            'total' => Money::dec($total),
            'subtotal_text' => Format::money($subtotal),
            'discount_text' => Format::money($discount),
            'delivery_text' => Format::money($delivery),
            'total_text' => Format::money($total),
            'coupon' => $applied,
            'coupon_message' => $couponMessage,
            'free_delivery' => $freeThreshold > 0 && $subtotal >= $freeThreshold && $subtotal > 0,
            'remaining_for_free' => Money::dec($remaining),
            'remaining_for_free_text' => Format::money($remaining),
            'free_over_text' => Format::money($freeThreshold),
            'quantity' => $quantity,
        ];
    }

    /** Apply a code only when it is valid for today's subtotal; otherwise keep nothing. */
    public function applyCoupon(string $code, array $lines): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            Session::setCoupon(null);
            return ['ok' => false, 'message' => ''];
        }
        $subtotal = 0;
        foreach ($lines as $line) {
            $subtotal += Money::cents($line['line_total']) ?? 0;
        }
        $check = Preview::check($code, Money::dec($subtotal), '');
        if (!$check['valid']) {
            Session::setCoupon(null);
            return ['ok' => false, 'message' => (string) ($check['message'] ?: Strings::get('cart.coupon_bad'))];
        }
        Session::setCoupon($code);
        return ['ok' => true, 'message' => Strings::get('cart.coupon_ok')];
    }

    public function removeCoupon(): void
    {
        Session::setCoupon(null);
    }

    /** How many of this product (or variant) can be bought now. Backorder allows the full 20. */
    private function available(array $product, ?array $variant): int
    {
        if ($variant !== null) {
            if (!($variant['in_stock'] ?? false)) {
                return 0;
            }
            return self::countable($variant['stock_quantity'], (bool) ($product['allow_backorder'] ?? false));
        }
        if (!$product['in_stock']) {
            return 0;
        }
        return self::countable($product['stock_quantity'] ?? null, (bool) ($product['allow_backorder'] ?? false));
    }

    /** How many a customer may order: unlimited when the stock is not tracked, and when it is sold out but backorder is allowed. */
    private static function countable(mixed $stock, bool $backorder): int
    {
        if ($stock === null) {
            return self::MAX_QTY;
        }
        $stock = (int) $stock;
        if ($stock <= 0 && $backorder) {
            return self::MAX_QTY;
        }
        return max(0, min(self::MAX_QTY, $stock));
    }

    private static function setting(string $key): string
    {
        return (string) \App\Settings\SettingsService::make()->raw($key);
    }
}

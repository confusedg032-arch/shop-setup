<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Coupons\Wiring as CouponWiring;
use App\Core\Logger;
use App\Notifications\Wiring as NotificationWiring;
use App\Orders\OrderService;
use App\Orders\Phone;
use App\Payments\PaymentException;
use App\Payments\PaymentService;
use App\Payments\PaymentSettings;

/**
 * Guest checkout. Everything that matters is worked out on the server: the payment method must be
 * one the shop switched on, the delivery area one of the configured areas, and prices, discount,
 * delivery and stock come from OrderService::create(), which reads the database again.
 *
 * The order is created once (an idempotency key in the session), and the cart is cleared only after
 * the order is saved. A gateway payment that cannot be started leaves the order saved and unpaid.
 */
final class Checkout
{
    public function __construct(private Cart $cart)
    {
    }

    public static function make(): self
    {
        return new self(Cart::make());
    }

    /**
     * @param array<string,mixed> $post
     * @return array{ok:bool,values:array,problems:array<string,string>,order?:array,redirect?:string,gateway?:bool,notice?:string}
     */
    public function submit(array $post): array
    {
        $values = $this->values($post);
        $problems = $this->validate($values, $post);
        if ($problems !== []) {
            Session::setCheckoutDraft($values);
            return ['ok' => false, 'values' => $values, 'problems' => $problems];
        }
        // The form asks for one delivery area; the order also stores a district. Use the area's label.
        if (trim((string) $values['district']) === '') {
            $values['district'] = $this->areaLabel($values['area']);
        }

        $hydrated = $this->cart->lines();
        if ($hydrated['lines'] === []) {
            return ['ok' => false, 'values' => $values, 'problems' => ['lines' => Strings::get('cart.empty')]];
        }

        // The storefront has no API request to wire these up for it: do it here, before anything is created.
        CouponWiring::register();
        NotificationWiring::register();

        $method = $values['payment_method'];
        $mode = $values['payment_mode'];
        $order = OrderService::default()->create([
            'lines' => $this->cart->orderLines(),
            'customer_id' => Account::id(),
            'customer_name' => $values['customer_name'],
            'phone' => $values['phone'],
            'email' => $values['email'],
            'address_line' => $values['address_line'],
            'area' => $values['area'],
            'district' => $values['district'],
            'customer_note' => $values['customer_note'],
            'payment_method' => $method,
            'payment_mode' => $mode,
            'payment_sender' => $values['payment_sender'],
            'payment_reference' => $values['payment_reference'],
            'coupon_code' => Session::coupon(),
            'idempotency_key' => Session::idempotencyKey(),
            'ip' => $this->ip(),
        ]);

        if (!$order['ok']) {
            $mapped = [];
            foreach ($order['problems'] as $problem) {
                $field = (string) ($problem['field'] ?? '');
                $message = (string) ($problem['message'] ?? '');
                if ($field === '' || $field === 'lines') {
                    $mapped['lines'] = $message;
                    continue;
                }
                $mapped[$field === 'customer_name' ? 'customer_name' : $field] = $message;
            }
            if (isset($mapped['customer_name'])) {
                $mapped['customer_name'] = Strings::get('field.name');
            }
            Session::setCheckoutDraft($values);
            return ['ok' => false, 'values' => $values, 'problems' => $mapped];
        }

        $created = $order['order'];
        $token = (string) $created['public_token'];
        $redirect = '/order/' . $token;

        // The order exists now. Nothing below may undo it.
        Session::clearCheckout();
        Session::newIdempotencyKey();

        if ($mode === 'gateway' && in_array($method, ['bkash', 'nagad'], true)) {
            try {
                $service = PaymentService::default();
                $started = $method === 'bkash'
                    ? $service->start((string) $created['order_number'], $token, $this->ip())
                    : $service->startNagad((string) $created['order_number'], $token, $this->ip());
                if (isset($started['redirect_url']) && is_string($started['redirect_url']) && $started['redirect_url'] !== '') {
                    return ['ok' => true, 'values' => $values, 'problems' => [], 'order' => $created, 'redirect' => $started['redirect_url'], 'gateway' => true];
                }
            } catch (PaymentException $e) {
                Logger::warning('Storefront gateway payment could not start: ' . $e->getMessage());
            } catch (\Throwable $e) {
                Logger::error('Storefront gateway payment failed unexpectedly', ['class' => get_class($e)]);
            }
            return ['ok' => true, 'values' => $values, 'problems' => [], 'order' => $created, 'redirect' => $redirect, 'gateway' => true,
                'notice' => Strings::get('checkout.gateway_failed')];
        }

        return ['ok' => true, 'values' => $values, 'problems' => [], 'order' => $created, 'redirect' => $redirect, 'gateway' => false];
    }

    /** @param array<string,mixed> $post @return array<string,string> */
    private function values(array $post): array
    {
        $str = static function (string $key, int $max = 500) use ($post): string {
            $v = $post[$key] ?? '';
            return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        };
        $method = $str('payment_method', 20);
        $mode = 'none';
        foreach ($this->methods() as $m) {
            if ((string) $m['id'] === $method) {
                $mode = (string) $m['mode'];
            }
        }
        return [
            'customer_name' => $str('customer_name', 150),
            'phone' => $str('phone', 30),
            'email' => $str('email', 190),
            'address_line' => $str('address_line', 500),
            'area' => $str('area', 100),
            'district' => $str('district', 100),
            'customer_note' => $str('customer_note', 1000),
            'payment_method' => $method,
            'payment_mode' => $mode,
            'payment_sender' => $mode === 'manual' ? $str('payment_sender', 30) : '',
            'payment_reference' => $mode === 'manual' ? $str('payment_reference', 100) : '',
        ];
    }

    /** @param array<string,string> $values @return array<string,string> */
    private function validate(array $values, array $post): array
    {
        $problems = [];
        // A bot that fills the hidden field is refused before anything else.
        if (is_string($post['website'] ?? null) && trim((string) $post['website']) !== '') {
            $problems['website'] = Strings::get('field.required');
        }
        if ($values['customer_name'] === '' || mb_strlen($values['customer_name']) < 2) {
            $problems['customer_name'] = Strings::get('field.name');
        }
        if (Phone::normalize($values['phone']) === null) {
            $problems['phone'] = Strings::get('field.phone');
        }
        if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $problems['email'] = Strings::get('field.email');
        }
        if ($values['address_line'] === '' || mb_strlen($values['address_line']) < 5) {
            $problems['address_line'] = Strings::get('field.address');
        }
        $areas = $this->areaKeys();
        if ($areas !== [] ) {
            if ($values['area'] === '' || !in_array($values['area'], $areas, true)) {
                $problems['area'] = Strings::get('field.area');
            } else {
                $values['district'] = $this->areaLabel($values['area']);
            }
        } elseif ($values['area'] === '') {
            $problems['area'] = Strings::get('field.area');
        }
        $methods = [];
        foreach ($this->methods() as $m) {
            $methods[(string) $m['id']] = (string) $m['mode'];
        }
        if ($values['payment_method'] === '' || !isset($methods[$values['payment_method']])) {
            $problems['payment_method'] = Strings::get('checkout.no_method');
        } elseif ($methods[$values['payment_method']] === 'manual') {
            if (Phone::normalize($values['payment_sender']) === null) {
                $problems['payment_sender'] = Strings::get('field.sender');
            }
            if ($values['payment_reference'] === '') {
                $problems['payment_reference'] = Strings::get('field.reference');
            }
        }
        return $problems;
    }

    /** @return array<int,array<string,string>> */
    private function methods(): array
    {
        try {
            return PaymentSettings::default()->publicMethods();
        } catch (\Throwable $e) {
            Logger::warning('Checkout could not read the payment methods: ' . $e->getMessage());
            return [];
        }
    }

    /** @return string[] */
    private function areaKeys(): array
    {
        return array_map(static fn (array $a): string => (string) $a['key'], $this->areas());
    }

    private function areaLabel(string $key): string
    {
        foreach ($this->areas() as $area) {
            if ($area['key'] === $key) {
                return $area['label'];
            }
        }
        return $key;
    }

    /** @return array<int,array{key:string,label:string}> */
    private function areas(): array
    {
        try {
            $rows = json_decode((string) \App\Settings\SettingsService::make()->raw('delivery_areas'), true);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? $row['label'] ?? ''));
            if ($key === '') {
                continue;
            }
            $out[] = ['key' => $key, 'label' => trim((string) ($row['label'] ?? $key)) ?: $key];
        }
        return $out;
    }

    private function ip(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }
}

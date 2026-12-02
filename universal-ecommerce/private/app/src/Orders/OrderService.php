<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\App;
use App\Core\Logger;
use PDO;

/**
 * The single way orders are created. The storefront checkout (a later task) calls create() and nothing else.
 *
 * create(array $in): array
 *   $in = [
 *     'lines' => [['product_id' => 12, 'variant_id' => 40 (optional), 'quantity' => 2], ...],
 *     'customer_name', 'phone', 'email' (optional), 'address_line', 'area', 'district', 'customer_note' (optional),
 *     'payment_method' => 'cod'|'bkash'|'nagad', 'payment_mode' => 'none'|'manual'|'gateway',
 *     'payment_sender', 'payment_reference'   (required for manual bkash/nagad)
 *     'coupon_code' (optional), 'idempotency_key' (optional), 'customer_id' (optional), 'ip' (optional)
 *   ]
 *   Any 'price', 'total' or 'unit_price' in the input is ignored on purpose.
 * Returns ['ok' => true, 'order' => <full order view>, 'duplicate' => bool, 'discount_message' => ?string]
 *      or ['ok' => false, 'problems' => [['field' => 'phone'|null, 'line' => 0-based index|null, 'message' => '...'], ...]]
 */
final class OrderService
{
    public const MAX_LINES = 30;
    public const MAX_QTY = 20;

    private OrderRepository $repo;

    public function __construct(
        private PDO $pdo,
        private CatalogPort $catalog,
        private StockPort $stock,
        private OrderSettings $settings,
    ) {
        $this->repo = new OrderRepository($pdo);
    }

    /** Wires the real database. Task 04's service replaces DbStock and DbCatalog here when stitched. */
    public static function default(): self
    {
        $pdo = App::db();
        return new self($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings());
    }

    public function create(array $in): array
    {
        [$clean, $problems] = $this->validate($in);
        if ($problems) {
            return ['ok' => false, 'problems' => $problems];
        }

        // Same key twice (double click, retry): hand back the first order.
        if ($clean['idempotency_key'] !== null && ($old = $this->repo->rowByIdempotencyKey($clean['idempotency_key'])) !== null) {
            return $this->duplicate((int) $old['id']);
        }

        // Prices, names and availability come from the database, never from the request.
        $lines = [];
        $subtotal = 0;
        foreach ($clean['lines'] as $i => $l) {
            $r = $this->catalog->line($l['product_id'], $l['variant_id']);
            if (!$r['ok']) {
                $problems[] = ['field' => null, 'line' => $i, 'message' => $r['reason']];
                continue;
            }
            $unit = Money::cents($r['unit_price']);
            $lines[] = $r + ['quantity' => $l['quantity'], 'unit_cents' => $unit, 'line_cents' => $unit * $l['quantity']];
            $subtotal += $unit * $l['quantity'];
        }
        if ($problems) {
            return ['ok' => false, 'problems' => $problems];
        }

        // Order guard pipeline (foundation F1): checks before saving anything.
        $guards = OrderGuards::run($clean, $lines, $this->pdo);
        if ($guards['block'] !== null) {
            return ['ok' => false, 'problems' => [['field' => null, 'line' => null, 'message' => $guards['block']]]];
        }
        $guardFlags = $guards['flags'];

        // Discount (hook), then delivery (settings).
        $discount = 0;
        $couponApplied = null;
        $discountMessage = null;
        try {
            $d = Hooks::discount(Money::dec($subtotal), $clean['phone'], $clean['coupon_code']);
            $discount = max(0, min($subtotal, (int) Money::cents($d['amount'])));
            $couponApplied = $discount > 0 || $d['code'] !== null ? $d['code'] : null;
            $discountMessage = $d['message'];
        } catch (\Throwable $e) {
            Logger::error('Discount hook failed', ['error' => get_class($e) . ': ' . $e->getMessage()]);
            if ($clean['coupon_code'] !== null) {
                return ['ok' => false, 'problems' => [['field' => 'coupon_code', 'line' => null, 'message' => 'The discount code could not be checked. Try again or remove it.']]];
            }
        }
        $delivery = $this->settings->deliveryCharge($subtotal, $clean['area']);
        $total = max(0, $subtotal - $discount + $delivery);

        $payStatus = $clean['payment_mode'] === 'manual' ? 'pending_verification' : 'unpaid';

        // One transaction: order, items, stock, first timeline event. All or nothing.
        $nested = $this->pdo->inTransaction();
        $savepoint = 'order_create';
        try {
            if ($nested) {
                $this->pdo->exec('SAVEPOINT ' . $savepoint);
            } else {
                $this->pdo->beginTransaction();
            }
            $orderId = $this->insertOrder($clean, $subtotal, $discount, $delivery, $total, $couponApplied, $payStatus);
            $shorts = [];
            // Task 06: record the coupon use inside this transaction so limits hold when two orders arrive together.
            if ($couponApplied !== null && ($why = Hooks::redeem($orderId, $couponApplied, $clean['phone'], Money::dec($discount))) !== null) {
                $shorts[] = ['field' => 'coupon_code', 'line' => null, 'message' => $why];
            }
            $this->insertItems($orderId, $lines);
            foreach ($lines as $i => $l) {
                $res = $this->stock->reserve($l['product_id'], $l['variant_id'], $l['quantity'], $orderId, 'Order #' . ($orderId + 1000));
                if (!$res['ok']) {
                    $left = $res['available'] ?? 0;
                    $name = $l['name'] . ($l['variant_label'] ? ' (' . $l['variant_label'] . ')' : '');
                    $shorts[] = ['field' => null, 'line' => $i, 'message' => $left > 0
                        ? "Only $left left of $name. You asked for {$l['quantity']}."
                        : "$name is out of stock."];
                }
            }
            if ($shorts) {
                throw new class($shorts) extends \RuntimeException {
                    public function __construct(public array $problems) { parent::__construct('not enough stock'); }
                };
            }
            $this->repo->addEvent($orderId, 'created', null, 'new', null, null);
            // Foundation F1: save guard flags on the order (atomic with the order).
            foreach ($guardFlags as $flag) {
                $this->repo->addFlag($orderId, $flag['reason'], $flag['points']);
            }
            $nested ? $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint) : $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($nested) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (isset($e->problems)) {
                return ['ok' => false, 'problems' => $e->problems];
            }
            // A second request with the same key got in first: return that order.
            if ($clean['idempotency_key'] !== null && $this->isDuplicateKey($e)
                && ($old = $this->repo->rowByIdempotencyKey($clean['idempotency_key'])) !== null) {
                return $this->duplicate((int) $old['id']);
            }
            throw $e;
        }

        // The order is saved. Nothing below may undo it.
        $order = $this->afterCommit($orderId);
        return ['ok' => true, 'order' => $order, 'duplicate' => false, 'discount_message' => $discountMessage];
    }

    private function afterCommit(int $orderId): array
    {
        try {
            $st = $this->pdo->prepare("UPDATE orders SET notification_status = 'pending', updated_at = ? WHERE id = ?");
            $st->execute([gmdate('Y-m-d H:i:s'), $orderId]);
        } catch (\Throwable $e) {
            Logger::error('Could not mark order notification pending', ['order_id' => $orderId, 'error' => get_class($e)]);
        }
        $order = (array) $this->repo->view($orderId);
        Hooks::dispatch('created', $order);
        return $order;
    }

    private function duplicate(int $id): array
    {
        return ['ok' => true, 'order' => (array) $this->repo->view($id), 'duplicate' => true, 'discount_message' => null];
    }

    private function insertOrder(array $c, int $subtotal, int $discount, int $delivery, int $total, ?string $coupon, string $payStatus): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $s = $c['source'];
        $st = $this->pdo->prepare('INSERT INTO orders (order_number, public_token, idempotency_key, customer_id, customer_name, phone, email, address_line, area, district, customer_note, subtotal, discount_total, delivery_charge, total, coupon_code, payment_method, payment_mode, payment_status, payment_reference, payment_sender, order_status, notification_status, ip_address, source_channel, utm_source, utm_medium, utm_campaign, referrer, user_agent, ip_hash, created_at, updated_at) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'new\', \'not_needed\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([
            bin2hex(random_bytes(16)), $c['idempotency_key'], $c['customer_id'], $c['customer_name'], $c['phone'], $c['email'],
            $c['address_line'], $c['area'], $c['district'], $c['customer_note'],
            Money::dec($subtotal), Money::dec($discount), Money::dec($delivery), Money::dec($total), $coupon,
            $c['payment_method'], $c['payment_mode'], $payStatus, $c['payment_reference'], $c['payment_sender'],
            $c['ip'],
            $s['channel'], $s['utm_source'], $s['utm_medium'], $s['utm_campaign'], $s['referrer'], $s['user_agent'],
            OrderSource::ipHash($c['ip']),
            $now, $now,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        // Number comes from the row's own auto-increment id: first order is 1001, never reused, no gap-prone counter.
        $this->pdo->prepare('UPDATE orders SET order_number = id + 1000 WHERE id = ?')->execute([$id]);
        return $id;
    }

    private function insertItems(int $orderId, array $lines): void
    {
        $now = gmdate('Y-m-d H:i:s');
        // Foundation F5: the cost at the moment of sale, not whatever the product costs later.
        $st = $this->pdo->prepare('INSERT INTO order_items (order_id, product_id, variant_id, product_name, variant_label, sku, unit_price, quantity, line_total, cost_price, thumbnail_path, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($lines as $l) {
            $st->execute([$orderId, $l['product_id'], $l['variant_id'], mb_substr($l['name'], 0, 200), $l['variant_label'] === null ? null : mb_substr($l['variant_label'], 0, 255),
                $l['sku'], Money::dec($l['unit_cents']), $l['quantity'], Money::dec($l['line_cents']),
                $l['cost_cents'] === null ? null : Money::dec($l['cost_cents']), $l['thumbnail'], $now, $now]);
        }
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $info = $e->errorInfo ?? [];
        return ($info[0] ?? '') === '23000' || (int) ($info[1] ?? 0) === 1062 || str_contains($e->getMessage(), 'UNIQUE');
    }

    // ---------- validation ----------

    /** @return array{0:array,1:array} cleaned input and a list of problems */
    private function validate(array $in): array
    {
        $p = [];
        $add = static function (string $field, string $msg) use (&$p): void {
            $p[] = ['field' => $field, 'line' => null, 'message' => $msg];
        };
        $str = static fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';

        // Lines: whole numbers 1..20, at most 30 lines. The same product and option twice is merged.
        $lines = [];
        $raw = $in['lines'] ?? null;
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            $add('lines', 'Your cart is empty.');
        } elseif (count($raw) > self::MAX_LINES) {
            $add('lines', 'A cart can hold at most ' . self::MAX_LINES . ' different items.');
        } else {
            foreach ($raw as $i => $l) {
                $pid = self::wholeNumber(is_array($l) ? ($l['product_id'] ?? null) : null);
                $vid = (is_array($l) && ($l['variant_id'] ?? null) !== null && $l['variant_id'] !== '') ? self::wholeNumber($l['variant_id']) : null;
                $qty = self::wholeNumber(is_array($l) ? ($l['quantity'] ?? null) : null);
                if ($pid === null || $pid < 1 || (is_array($l) && ($l['variant_id'] ?? null) !== null && $l['variant_id'] !== '' && ($vid === null || $vid < 1))) {
                    $p[] = ['field' => null, 'line' => $i, 'message' => 'This cart line is not valid.'];
                    continue;
                }
                if ($qty === null || $qty < 1 || $qty > self::MAX_QTY) {
                    $p[] = ['field' => null, 'line' => $i, 'message' => 'Quantity must be a whole number from 1 to ' . self::MAX_QTY . '.'];
                    continue;
                }
                $key = $pid . ':' . ($vid ?? 0);
                if (isset($lines[$key])) {
                    $lines[$key]['quantity'] += $qty;
                    if ($lines[$key]['quantity'] > self::MAX_QTY) {
                        $p[] = ['field' => null, 'line' => $i, 'message' => 'You can order at most ' . self::MAX_QTY . ' of one item.'];
                    }
                } else {
                    $lines[$key] = ['product_id' => $pid, 'variant_id' => $vid, 'quantity' => $qty];
                }
            }
        }

        $name = $str('customer_name');
        if ($name === '' || mb_strlen($name) > 150) {
            $add('customer_name', 'Enter your name (up to 150 characters).');
        }
        $phone = Phone::normalize($str('phone'));
        if ($phone === null) {
            $add('phone', 'Enter a Bangladesh mobile number like 01712345678.');
        }
        $email = $str('email');
        if ($email !== '' && (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $add('email', 'Enter a valid email address or leave it empty.');
        }
        $addr = $str('address_line');
        if ($addr === '' || mb_strlen($addr) > 500) {
            $add('address_line', 'Enter the delivery address (up to 500 characters).');
        }
        foreach (['area' => 'area', 'district' => 'district'] as $k => $label) {
            $v = $str($k);
            if ($v === '' || mb_strlen($v) > 100) {
                $add($k, "Enter the $label (up to 100 characters).");
            }
        }
        $note = $str('customer_note');
        if (mb_strlen($note) > 1000) {
            $add('customer_note', 'The note is too long (up to 1000 characters).');
        }

        $method = $str('payment_method');
        $mode = $str('payment_mode');
        if (!in_array($method, StatusFlow::PAYMENT_METHODS, true)) {
            $add('payment_method', 'Choose a payment method.');
        } elseif ($mode === '') {
            $mode = $method === 'cod' ? 'none' : 'manual';
        }
        if (in_array($method, StatusFlow::PAYMENT_METHODS, true)) {
            $okMode = $method === 'cod' ? $mode === 'none' : in_array($mode, ['manual', 'gateway'], true);
            if (!$okMode) {
                $add('payment_mode', 'This payment method cannot be used that way.');
            }
        }
        $sender = null;
        $ref = null;
        if ($mode === 'manual' && in_array($method, ['bkash', 'nagad'], true)) {
            $sender = Phone::normalize($str('payment_sender'));
            if ($sender === null) {
                $add('payment_sender', 'Enter the number you sent the money from.');
            }
            $ref = $str('payment_reference');
            if (!preg_match('/^[A-Za-z0-9]{4,40}$/D', $ref)) {
                $add('payment_reference', 'Enter the transaction ID (letters and digits, 4 to 40 characters).');
            }
        }

        $key = $str('idempotency_key');
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-]{8,100}$/D', $key)) {
            $add('idempotency_key', 'The request key is not valid.');
        }
        $coupon = $str('coupon_code');
        if (mb_strlen($coupon) > 50) {
            $add('coupon_code', 'The discount code is too long.');
        }
        $cid = self::wholeNumber($in['customer_id'] ?? null);

        $ip = $str('ip');
        return [[
            'lines' => array_values($lines), 'customer_name' => $name, 'phone' => (string) $phone,
            'email' => $email === '' ? null : $email, 'address_line' => $addr, 'area' => $str('area'), 'district' => $str('district'),
            'customer_note' => $note === '' ? null : $note,
            'payment_method' => $method, 'payment_mode' => $mode, 'payment_sender' => $sender, 'payment_reference' => $ref,
            'coupon_code' => $coupon === '' ? null : $coupon, 'idempotency_key' => $key === '' ? null : $key,
            'customer_id' => $cid !== null && $cid > 0 ? $cid : null, 'ip' => mb_substr($ip, 0, 45),
            'source' => OrderSource::clean($in),
        ], $p];
    }

    /** int, or a string of digits. Anything else (1.5, "2abc", true, null) gives null. */
    private static function wholeNumber(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^\d{1,9}$/D', trim($v))) {
            return (int) $v;
        }
        return null;
    }
}

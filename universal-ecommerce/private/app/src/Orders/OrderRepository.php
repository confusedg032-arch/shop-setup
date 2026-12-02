<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\Env;
use PDO;

/** Reads orders and writes timeline events. Row to API shape conversion lives here so every screen agrees. */
class OrderRepository
{
    /** Values of orders.notification_status (kept by the notification engine). */
    public const NOTIFICATION_STATUSES = ['not_needed', 'pending', 'sent', 'failed'];

    public function __construct(private PDO $pdo)
    {
    }

    public static function iso(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $t = strtotime($utc . ' UTC');
        return $t === false ? null : gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    /** Save a guard flag/reason on the order (foundation F1). */
    public function addFlag(int $orderId, string $reason, int $points): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $st = $this->pdo->prepare('INSERT INTO order_flags (order_id, reason, points, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
        $st->execute([$orderId, mb_substr($reason, 0, 255), $points, $now, $now]);
    }

    /** Read all flags saved on an order, in the same shape as the rest of the view. */
    public function flags(int $orderId): array
    {
        $st = $this->pdo->prepare('SELECT reason, points, created_at FROM order_flags WHERE order_id = ? ORDER BY id');
        $st->execute([$orderId]);
        return array_map(static fn(array $f): array => [
            'reason' => (string) $f['reason'],
            'points' => (int) $f['points'],
            'created_at' => self::iso($f['created_at']),
        ], $st->fetchAll());
    }

    public function addEvent(int $orderId, string $type, ?string $from, ?string $to, ?string $note, ?int $adminId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $st = $this->pdo->prepare('INSERT INTO order_events (order_id, event_type, from_value, to_value, note, admin_user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([
            $orderId, $type,
            $from === null ? null : mb_substr($from, 0, 255), $to === null ? null : mb_substr($to, 0, 255),
            $note === null ? null : mb_substr($note, 0, 2000), $adminId, $now, $now,
        ]);
    }

    public function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function rowByIdempotencyKey(string $key): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE idempotency_key = ?');
        $st->execute([$key]);
        return $st->fetch() ?: null;
    }

    /** Full order for the detail screen and for the order service's answer. */
    public function view(int $id): ?array
    {
        $o = $this->row($id);
        if ($o === null) {
            return null;
        }
        $items = $this->pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
        $items->execute([$id]);
        $ev = $this->pdo->prepare('SELECT e.*, u.name AS admin_name FROM order_events e LEFT JOIN admin_users u ON u.id = e.admin_user_id WHERE e.order_id = ? ORDER BY e.id');
        $ev->execute([$id]);

        $view = $this->summary($o);
        $view += [
            'public_token' => (string) $o['public_token'],
            'customer_id' => $o['customer_id'] === null ? null : (int) $o['customer_id'],
            'email' => $o['email'],
            'address_line' => (string) $o['address_line'],
            'area' => (string) $o['area'],
            'district' => (string) $o['district'],
            'customer_note' => $o['customer_note'],
            'subtotal' => Money::dec((int) Money::cents($o['subtotal'])),
            'discount_total' => Money::dec((int) Money::cents($o['discount_total'])),
            'delivery_charge' => Money::dec((int) Money::cents($o['delivery_charge'])),
            'coupon_code' => $o['coupon_code'],
            'payment_mode' => (string) $o['payment_mode'],
            'payment_reference' => $o['payment_reference'],
            'payment_sender' => $o['payment_sender'],
            'notification_error' => $o['notification_error'],
            'admin_note' => $o['admin_note'],
            'ip_address' => (string) $o['ip_address'],
            'ip_hash' => $o['ip_hash'],
            'user_agent' => $o['user_agent'],
            'device' => OrderSource::device($o['user_agent']),
            'source' => [
                'channel' => (string) $o['source_channel'],
                'utm_source' => $o['utm_source'],
                'utm_medium' => $o['utm_medium'],
                'utm_campaign' => $o['utm_campaign'],
                'referrer' => $o['referrer'],
            ],
            'updated_at' => self::iso($o['updated_at']),
            'payment_locked' => self::paymentLocked($o),
            'can_edit_details' => StatusFlow::canEditDetails((string) $o['order_status']),
            'next_statuses' => StatusFlow::next((string) $o['order_status']),
            'items' => array_map(static fn(array $i): array => [
                'id' => (int) $i['id'],
                'product_id' => $i['product_id'] === null ? null : (int) $i['product_id'],
                'variant_id' => $i['variant_id'] === null ? null : (int) $i['variant_id'],
                'name' => (string) $i['product_name'],
                'variant_label' => $i['variant_label'],
                'sku' => $i['sku'],
                'unit_price' => Money::dec((int) Money::cents($i['unit_price'])),
                'quantity' => (int) $i['quantity'],
                'line_total' => Money::dec((int) Money::cents($i['line_total'])),
                'thumbnail' => $i['thumbnail_path'],
            ], $items->fetchAll()),
            'events' => array_map(static fn(array $e): array => [
                'id' => (int) $e['id'],
                'type' => (string) $e['event_type'],
                'from' => $e['from_value'],
                'to' => $e['to_value'],
                'note' => $e['note'],
                'admin_user_id' => $e['admin_user_id'] === null ? null : (int) $e['admin_user_id'],
                'admin_name' => $e['admin_name'],
                'created_at' => self::iso($e['created_at']),
            ], $ev->fetchAll()),
            'guard_flags' => $this->flags($id),
        ];
        return $view;
    }

    /** One order by its long public token. Used by the storefront confirmation page, never by an id. */
    public function viewByPublicToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT id FROM orders WHERE public_token = ?');
        $st->execute([$token]);
        $id = $st->fetchColumn();
        return $id === false ? null : $this->view((int) $id);
    }

    /** The short shape used in lists. */
    public function summary(array $o): array
    {
        return [
            'id' => (int) $o['id'],
            'order_number' => (int) $o['order_number'],
            'created_at' => self::iso($o['created_at']),
            'customer_name' => (string) $o['customer_name'],
            'phone' => (string) $o['phone'],
            'total' => Money::dec((int) Money::cents($o['total'])),
            'payment_method' => (string) $o['payment_method'],
            'payment_status' => (string) $o['payment_status'],
            'order_status' => (string) $o['order_status'],
            'notification_status' => (string) $o['notification_status'],
        ];
    }

    /** A payment confirmed by a gateway is the gateway's word, not the admin's. */
    public static function paymentLocked(array $o): bool
    {
        return $o['payment_mode'] === 'gateway' && in_array($o['payment_status'], ['paid', 'refunded'], true);
    }

    // ---------- list ----------

    /**
     * Turns the query string into checked filters. Throws OrderException(422) naming bad fields.
     * @return array{q:string,status:string,payment_status:string,notification_status:string,from:?string,to:?string}
     */
    public static function filters(array $q): array
    {
        $f = ['q' => trim((string) ($q['q'] ?? '')), 'status' => trim((string) ($q['status'] ?? '')),
            'payment_status' => trim((string) ($q['payment_status'] ?? '')), 'notification_status' => trim((string) ($q['notification_status'] ?? '')),
            'from' => null, 'to' => null];
        $bad = [];
        if ($f['status'] !== '' && !in_array($f['status'], StatusFlow::ALL, true)) {
            $bad['status'] = 'Unknown status.';
        }
        if ($f['payment_status'] !== '' && !in_array($f['payment_status'], StatusFlow::PAYMENT_STATUSES, true)) {
            $bad['payment_status'] = 'Unknown payment status.';
        }
        if ($f['notification_status'] !== '' && !in_array($f['notification_status'], self::NOTIFICATION_STATUSES, true)) {
            $bad['notification_status'] = 'Unknown alert status.';
        }
        foreach (['from', 'to'] as $k) {
            $v = trim((string) ($q[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) {
                $bad[$k] = 'Use a date like 2026-11-30.';
            } else {
                $f[$k] = $v;
            }
        }
        if ($bad) {
            throw new OrderException(422, 'validation_failed', 'Please fix the filters.', $bad);
        }
        $f['q'] = mb_substr($f['q'], 0, 100);
        return $f;
    }

    /**
     * WHERE clause for the filters. $withStatus=false is used for the tab counts (they ignore the chosen tab).
     * @return array{0:string,1:array}
     */
    public static function where(array $f, bool $withStatus = true): array
    {
        $w = [];
        $p = [];
        if ($withStatus && $f['status'] !== '') {
            $w[] = 'order_status = ?';
            $p[] = $f['status'];
        }
        if ($f['payment_status'] !== '') {
            $w[] = 'payment_status = ?';
            $p[] = $f['payment_status'];
        }
        if (($f['notification_status'] ?? '') !== '') { // task 13: the dashboard links to orders whose owner alert failed
            $w[] = 'notification_status = ?';
            $p[] = $f['notification_status'];
        }
        $tz = new \DateTimeZone(Env::timezone());
        $utc = new \DateTimeZone('UTC');
        if ($f['from'] !== null) {
            $w[] = 'created_at >= ?';
            $p[] = (new \DateTimeImmutable($f['from'] . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if ($f['to'] !== null) {
            $w[] = 'created_at < ?';
            $p[] = (new \DateTimeImmutable($f['to'] . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if ($f['q'] !== '') {
            $q = ltrim($f['q'], '#');
            $or = [];
            if (preg_match('/^\d{1,12}$/D', $q)) {
                $or[] = 'order_number = ?';
                $p[] = (int) $q;
            }
            $phone = Phone::normalize($f['q']);
            $or[] = 'phone LIKE ? ESCAPE \'!\'';
            $p[] = '%' . self::like($phone ?? $f['q']) . '%';
            $or[] = 'customer_name LIKE ? ESCAPE \'!\'';
            $p[] = '%' . self::like($f['q']) . '%';
            $w[] = '(' . implode(' OR ', $or) . ')';
        }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    }

    /** Escape LIKE wildcards in user text. The escape character is "!" (works the same on MySQL and SQLite). */
    public static function like(string $s): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
    }

    /** @return array{items:array,pagination:array,status_counts:array} */
    public function list(array $f, int $page, int $perPage): array
    {
        [$where, $params] = self::where($f);
        $cnt = $this->pdo->prepare('SELECT COUNT(*) FROM orders' . $where);
        $cnt->execute($params);
        $total = (int) $cnt->fetchColumn();

        $st = $this->pdo->prepare('SELECT * FROM orders' . $where . ' ORDER BY id DESC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage));
        $st->execute($params);
        $items = array_map(fn(array $o): array => $this->summary($o), $st->fetchAll());

        return [
            'items' => $items,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $perPage))],
            'status_counts' => $this->statusCounts($f),
        ];
    }

    /** Count per status for the tabs, using every filter except the status itself. */
    /**
     * The orders a signed-in customer can open, newest first. The public token is included so the
     * storefront can link to /order/<token>; nothing else about the order is exposed here.
     * @return array<int,array{order_number:int,public_token:string,created_at:?string,total:string,order_status:string,payment_status:string}>
     */
    public function forCustomer(int $customerId, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $st = $this->pdo->prepare("SELECT order_number, public_token, created_at, total, order_status, payment_status
             FROM orders WHERE customer_id = ? ORDER BY id DESC LIMIT $limit");
        $st->execute([$customerId]);
        return array_map(static fn (array $r): array => [
            'order_number' => (int) $r['order_number'],
            'public_token' => (string) $r['public_token'],
            'created_at' => self::iso($r['created_at']),
            'total' => \App\Orders\Money::dec((int) \App\Orders\Money::cents($r['total'])),
            'order_status' => (string) $r['order_status'],
            'payment_status' => (string) $r['payment_status'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function statusCounts(array $f): array
    {
        [$where, $params] = self::where($f, false);
        $st = $this->pdo->prepare('SELECT order_status, COUNT(*) AS n FROM orders' . $where . ' GROUP BY order_status');
        $st->execute($params);
        $counts = array_fill_keys(StatusFlow::ALL, 0);
        $all = 0;
        foreach ($st->fetchAll() as $r) {
            $counts[(string) $r['order_status']] = (int) $r['n'];
            $all += (int) $r['n'];
        }
        return ['all' => $all] + $counts;
    }

    /** Data for the printed slip. */
    public function slip(int $id, string $shopName): ?array
    {
        $o = $this->view($id);
        if ($o === null) {
            return null;
        }
        $collect = ($o['payment_method'] === 'cod' && $o['payment_status'] !== 'paid') ? $o['total'] : '0.00';
        $tz = new \DateTimeZone(Env::timezone());
        $when = (new \DateTimeImmutable((string) $o['created_at']))->setTimezone($tz)->format('d M Y, h:i A');
        return [
            'shop_name' => $shopName,
            'order_number' => $o['order_number'],
            'date' => $when,
            'customer_name' => $o['customer_name'],
            'phone' => $o['phone'],
            'address' => trim($o['address_line'] . ', ' . $o['area'] . ', ' . $o['district'], ', '),
            'customer_note' => $o['customer_note'],
            'items' => array_map(static fn(array $i): array => [
                'name' => $i['name'], 'variant_label' => $i['variant_label'], 'sku' => $i['sku'],
                'quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'line_total' => $i['line_total'],
            ], $o['items']),
            'subtotal' => $o['subtotal'], 'discount_total' => $o['discount_total'],
            'delivery_charge' => $o['delivery_charge'], 'total' => $o['total'],
            'payment_method' => $o['payment_method'], 'payment_status' => $o['payment_status'],
            'amount_to_collect' => $collect,
        ];
    }
}

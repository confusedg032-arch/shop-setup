<?php
declare(strict_types=1);

namespace App\Customers;

use App\Orders\Money;
use App\Orders\Phone;
use PDO;

/**
 * Customers are created from orders (by phone). View only in task 06; the storefront login task builds on this table.
 * Totals are always worked out from the orders table, so they cannot drift.
 */
final class Customers
{
    public const SORTS = [
        'last_order' => 'c.last_order_at DESC, c.id DESC',
        'orders' => 'orders_count DESC, c.id DESC',
        'spent' => 'total_spent DESC, c.id DESC',
        'name' => 'c.name ASC, c.id ASC',
        'newest' => 'c.id DESC',
    ];

    /**
     * Called for every new order (hook "created"): find or create the customer by phone, refresh name, email and the
     * order dates, and set orders.customer_id. Safe to call twice for one order. Returns the customer id (null: no valid phone).
     * @param array $order the order view from task 05 (id, phone, customer_name, email, customer_id, created_at)
     */
    public static function recordOrder(PDO $pdo, array $order): ?int
    {
        $orderId = (int) ($order['id'] ?? 0);
        $when = self::dbTime((string) ($order['created_at'] ?? '')) ?? gmdate('Y-m-d H:i:s');
        $name = mb_substr(trim((string) ($order['customer_name'] ?? '')), 0, 150);
        $email = isset($order['email']) && is_string($order['email']) && trim($order['email']) !== '' ? mb_substr(trim($order['email']), 0, 190) : null;

        $row = null;
        if (!empty($order['customer_id'])) { // a later task may pass a logged-in customer
            $st = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
            $st->execute([(int) $order['customer_id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($row === null) {
            $phone = Phone::normalize((string) ($order['phone'] ?? ''));
            if ($phone === null) {
                return null;
            }
            $row = self::byPhone($pdo, $phone);
            if ($row === null) {
                $now = gmdate('Y-m-d H:i:s');
                try {
                    $pdo->prepare('INSERT INTO customers (name, phone, email, is_registered, first_order_at, last_order_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?, ?, ?)')
                        ->execute([$name !== '' ? $name : $phone, $phone, $email, $when, $when, $now, $now]);
                    $id = (int) $pdo->lastInsertId();
                    $pdo->prepare('UPDATE orders SET customer_id = ? WHERE id = ?')->execute([$id, $orderId]);
                    return $id;
                } catch (\PDOException $e) {
                    // two first orders for one phone at once: the other one created it, use that row
                    $row = self::byPhone($pdo, $phone);
                    if ($row === null) {
                        throw $e;
                    }
                }
            }
        }
        $first = $row['first_order_at'] === null || (string) $row['first_order_at'] > $when ? $when : (string) $row['first_order_at'];
        $last = $row['last_order_at'] === null || (string) $row['last_order_at'] < $when ? $when : (string) $row['last_order_at'];
        $pdo->prepare('UPDATE customers SET name = ?, email = ?, first_order_at = ?, last_order_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$name !== '' ? $name : $row['name'], $email ?? $row['email'], $first, $last, gmdate('Y-m-d H:i:s'), (int) $row['id']]);
        $pdo->prepare('UPDATE orders SET customer_id = ? WHERE id = ?')->execute([(int) $row['id'], $orderId]);
        return (int) $row['id'];
    }

    public static function byPhone(PDO $pdo, string $phone): ?array
    {
        $st = $pdo->prepare('SELECT * FROM customers WHERE phone = ?');
        $st->execute([$phone]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{items:array,pagination:array} */
    public static function list(PDO $pdo, array $f, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $args = [];
        $q = isset($f['search']) && is_string($f['search']) ? trim($f['search']) : '';
        if ($q !== '') {
            $like = SearchText::contains($q);
            $where[] = "(c.name LIKE ? ESCAPE '!' OR c.phone LIKE ? ESCAPE '!' OR c.email LIKE ? ESCAPE '!')";
            array_push($args, $like, $like, $like);
        }
        $sort = $f['sort'] ?? 'last_order';
        if (!is_string($sort) || !isset(self::SORTS[$sort])) {
            throw new \App\Http\ApiException(422, 'validation_failed', 'Please fix the highlighted fields.', ['sort' => 'Sort by one of: ' . implode(', ', array_keys(self::SORTS)) . '.']);
        }
        $w = implode(' AND ', $where);
        $st = $pdo->prepare("SELECT COUNT(*) FROM customers c WHERE $w");
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $st = $pdo->prepare(
            "SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS orders_count,
                    (SELECT COALESCE(SUM(o.total), 0) FROM orders o WHERE o.customer_id = c.id AND o.order_status <> 'cancelled') AS total_spent
             FROM customers c WHERE $w ORDER BY " . self::SORTS[$sort] . " LIMIT $perPage OFFSET $offset"
        );
        $st->execute($args);
        return ['items' => array_map([self::class, 'view'], $st->fetchAll(PDO::FETCH_ASSOC)), 'pagination' => self::pagination($page, $perPage, $total)];
    }

    /** Profile, totals and a page of order history; null when the customer does not exist. */
    public static function detail(PDO $pdo, int $id, int $page, int $perPage): ?array
    {
        $st = $pdo->prepare(
            "SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) AS orders_count,
                    (SELECT COALESCE(SUM(o.total), 0) FROM orders o WHERE o.customer_id = c.id AND o.order_status <> 'cancelled') AS total_spent
             FROM customers c WHERE c.id = ?"
        );
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return null;
        }
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $n = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE customer_id = ?');
        $n->execute([$id]);
        $total = (int) $n->fetchColumn();
        $o = $pdo->prepare("SELECT id, order_number, created_at, total, order_status, payment_status FROM orders WHERE customer_id = ? ORDER BY id DESC LIMIT $perPage OFFSET $offset");
        $o->execute([$id]);
        $orders = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'order_number' => (int) $r['order_number'],
            'created_at' => self::iso($r['created_at']),
            'total' => Money::dec((int) Money::cents($r['total'])),
            'order_status' => (string) $r['order_status'],
            'payment_status' => (string) $r['payment_status'],
        ], $o->fetchAll(PDO::FETCH_ASSOC));
        return ['customer' => self::view($c), 'orders' => ['items' => $orders, 'pagination' => self::pagination($page, $perPage, $total)]];
    }

    public static function view(array $c): array
    {
        return [
            'id' => (int) $c['id'],
            'name' => (string) $c['name'],
            'phone' => (string) $c['phone'],
            'email' => $c['email'],
            'is_registered' => (bool) $c['is_registered'],
            'orders_count' => (int) ($c['orders_count'] ?? 0),
            'total_spent' => Money::dec((int) Money::cents($c['total_spent'] ?? 0)),
            'first_order_at' => self::iso($c['first_order_at']),
            'last_order_at' => self::iso($c['last_order_at']),
            'created_at' => self::iso($c['created_at']),
        ];
    }

    private static function pagination(int $page, int $per, int $total): array
    {
        return ['page' => $page, 'per_page' => $per, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $per))];
    }

    /** "2026-11-13T12:00:00Z" or "2026-11-13 12:00:00" -> "2026-11-13 12:00:00" (UTC) */
    private static function dbTime(string $s): ?string
    {
        if ($s === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($s, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function iso(?string $utc): ?string
    {
        $t = $utc === null ? null : self::dbTime($utc);
        return $t === null ? null : str_replace(' ', 'T', $t) . 'Z';
    }
}

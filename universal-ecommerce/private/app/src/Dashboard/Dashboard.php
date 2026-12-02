<?php
declare(strict_types=1);

namespace App\Dashboard;

use App\Catalog\Pricing;
use App\Catalog\Products;
use App\Core\App;
use App\Orders\Money;
use App\Orders\OrderRepository;
use App\Orders\StatusFlow;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * The one dashboard answer (GET /api/v1/admin/dashboard). Definitions are in CONVENTIONS.md ("Dashboard (task 13)").
 * Query budget: about a dozen reads, every one bounded by the date range or by a LIMIT or an index. No table is created or changed here.
 * Nothing in the answer holds a phone number, an address or an email of a customer.
 */
final class Dashboard
{
    public const DEFAULT_TIMEZONE = 'Asia/Dhaka';
    public const TOP_PRODUCTS = 5;
    public const LOW_STOCK = 5;
    public const RECENT_ORDERS = 8;

    /** Number of database reads the last build() made (the acceptance check reports it). */
    public int $queries = 0;

    /**
     * @param ?\Closure():DateTimeImmutable $clock tests give a fixed "now" (UTC)
     * @param ?\Closure(string,array):void $onQuery called with every SELECT and its values (the performance check runs EXPLAIN on them)
     */
    public function __construct(private PDO $pdo, private ?\Closure $clock = null, private ?\Closure $onQuery = null)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /**
     * @param string[] $permissions what the signed-in person may do (decides which addresses are given)
     * @throws \InvalidArgumentException for an unknown range
     */
    public function build(string $rangeKey, array $permissions): array
    {
        $this->queries = 0;
        $settings = $this->settings();
        $tz = new DateTimeZone($this->timezone($settings));
        $range = new Range($rangeKey, $tz, $this->clock ? ($this->clock)() : null);
        $start = Range::utc($range->start);
        $end = Range::utc($range->end);

        // 1. This period, grouped by status: gives sales, revenue, collected and the status counts in one read.
        $rows = $this->all(
            'SELECT order_status, COUNT(*) AS n, COALESCE(SUM(total), 0) AS revenue,
                    COALESCE(SUM(CASE WHEN payment_status = \'paid\' THEN total ELSE 0 END), 0) AS collected
             FROM orders WHERE created_at >= ? AND created_at < ? GROUP BY order_status',
            [$start, $end]
        );
        $byStatus = array_fill_keys(StatusFlow::ALL, 0);
        $orders = 0;
        $revenue = 0;
        $collected = 0;
        foreach ($rows as $r) {
            $status = (string) $r['order_status'];
            if (isset($byStatus[$status])) {
                $byStatus[$status] = (int) $r['n'];
            }
            if ($status !== 'cancelled') { // cancelled orders are not sales
                $orders += (int) $r['n'];
                $revenue += self::cents($r['revenue']);
                $collected += self::cents($r['collected']);
            }
        }

        // 2. The period before, for the change.
        $prev = $this->one(
            'SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS revenue FROM orders
             WHERE created_at >= ? AND created_at < ? AND order_status <> \'cancelled\'',
            [Range::utc($range->prevStart), Range::utc($range->prevEnd)]
        );
        $prevOrders = (int) ($prev['n'] ?? 0);
        $prevRevenue = self::cents($prev['revenue'] ?? 0);

        // 3. New customers in this period.
        $newCustomers = (int) ($this->one('SELECT COUNT(*) AS n FROM customers WHERE created_at >= ? AND created_at < ?', [$start, $end])['n'] ?? 0);

        return [
            'range' => [
                'key' => $range->key,
                'days' => $range->days(),
                'hourly' => $range->hourly(),
                'timezone' => $tz->getName(),
                'from' => OrderRepository::iso($start),
                'to' => OrderRepository::iso($end),
                'previous_from' => OrderRepository::iso(Range::utc($range->prevStart)),
                'previous_to' => OrderRepository::iso(Range::utc($range->prevEnd)),
            ],
            'cards' => [
                'orders' => ['value' => $orders, 'previous' => $prevOrders, 'change' => self::change($orders, $prevOrders)],
                'revenue' => ['value' => Money::dec($revenue), 'previous' => Money::dec($prevRevenue), 'change' => self::change($revenue, $prevRevenue)],
                'collected' => ['value' => Money::dec($collected)],
                'average_order' => ['value' => Money::dec($orders > 0 ? intdiv(2 * $revenue + $orders, 2 * $orders) : 0)],
                'new_customers' => ['value' => $newCustomers],
            ],
            'needs_attention' => $this->attention($permissions),
            'sales_chart' => $this->chart($range, $start, $end),
            'orders_by_status' => array_map(static fn(string $s): array => ['status' => $s, 'count' => $byStatus[$s]], StatusFlow::ALL),
            'top_products' => $this->topProducts($start, $end),
            'low_stock' => $this->lowStock($permissions),
            'recent_orders' => $this->recentOrders(),
            'getting_started' => $this->gettingStarted($settings, $permissions),
        ];
    }

    // ---------- pieces ----------

    /** Counts of things waiting for the owner. They are "right now" numbers, not limited to the chosen range, and each is read from an index. */
    private function attention(array $permissions): array
    {
        $o = $this->one(
            'SELECT (SELECT COUNT(*) FROM orders WHERE order_status = \'new\') AS new_orders,
                    (SELECT COUNT(*) FROM orders WHERE payment_status = \'pending_verification\') AS payments,
                    (SELECT COUNT(*) FROM orders WHERE notification_status = \'failed\') AS notifications',
            []
        );
        // Same stock rules as the products list filters (stock=low, stock=out): Pricing::sqlStockTotal is the one place that adds variants up.
        $total = Pricing::sqlStockTotal('p');
        $s = $this->one(
            "SELECT COALESCE(SUM(CASE WHEN t.total > 0 AND t.total <= t.threshold THEN 1 ELSE 0 END), 0) AS low,
                    COALESCE(SUM(CASE WHEN t.total <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock
             FROM (SELECT p.low_stock_threshold AS threshold, $total AS total FROM products p WHERE p.deleted_at IS NULL AND p.track_stock = 1) t",
            []
        );
        $orders = Checklist::can($permissions, 'orders.manage');
        $products = Checklist::can($permissions, 'products.manage');
        $items = [
            ['key' => 'new_orders', 'count' => (int) $o['new_orders'], 'href' => $orders ? '/orders?status=new' : null],
            ['key' => 'payments_to_check', 'count' => (int) $o['payments'], 'href' => $orders ? '/orders?payment_status=pending_verification' : null],
            ['key' => 'failed_alerts', 'count' => (int) $o['notifications'], 'href' => $orders ? '/orders?notification_status=failed' : null],
            ['key' => 'low_stock', 'count' => (int) $s['low'], 'href' => $products ? '/products?stock=low' : null],
            ['key' => 'out_of_stock', 'count' => (int) $s['out_of_stock'], 'href' => $products ? '/products?stock=out' : null],
        ];
        return ['total' => array_sum(array_column($items, 'count')), 'items' => $items];
    }

    /**
     * Revenue and number of sales per bucket. The bucket number is "how many bucket boundaries are at or before this order", which the
     * database can group by in one read. Empty buckets are filled with zero here, so the chart has no gaps.
     */
    private function chart(Range $range, string $start, string $end): array
    {
        $buckets = $range->buckets();
        $params = [];
        $parts = [];
        foreach (array_slice($buckets, 1) as $b) {
            $parts[] = '(created_at >= ?)';
            $params[] = $b['start'];
        }
        $index = $parts ? implode(' + ', $parts) : '0';
        $rows = $this->all(
            "SELECT $index AS bucket, COUNT(*) AS n, COALESCE(SUM(total), 0) AS revenue FROM orders
             WHERE created_at >= ? AND created_at < ? AND order_status <> 'cancelled' GROUP BY bucket",
            array_merge($params, [$start, $end])
        );
        $found = [];
        foreach ($rows as $r) {
            $found[(int) $r['bucket']] = $r;
        }
        $out = [];
        foreach ($buckets as $i => $b) {
            $out[] = [
                'label' => $b['label'],
                'date' => $b['date'],
                'start' => OrderRepository::iso($b['start']),
                'orders' => isset($found[$i]) ? (int) $found[$i]['n'] : 0,
                'revenue' => Money::dec(isset($found[$i]) ? self::cents($found[$i]['revenue']) : 0),
            ];
        }
        return $out;
    }

    /** Best sellers by units sold. The join starts from the orders in the range, so only their items are read. Names are the ones saved on the order items. */
    private function topProducts(string $start, string $end): array
    {
        $rows = $this->all(
            'SELECT MAX(oi.product_id) AS product_id, MAX(oi.product_name) AS name, SUM(oi.quantity) AS units, COALESCE(SUM(oi.line_total), 0) AS revenue
             FROM orders o JOIN order_items oi ON oi.order_id = o.id
             WHERE o.created_at >= ? AND o.created_at < ? AND o.order_status <> \'cancelled\'
             GROUP BY oi.product_id, CASE WHEN oi.product_id IS NULL THEN oi.product_name END
             ORDER BY units DESC, revenue DESC, name ASC LIMIT ' . self::TOP_PRODUCTS,
            [$start, $end]
        );
        return array_map(static fn(array $r): array => [
            'product_id' => $r['product_id'] === null ? null : (int) $r['product_id'],
            'name' => (string) $r['name'],
            'units' => (int) $r['units'],
            'revenue' => Money::dec(self::cents($r['revenue'])),
        ], $rows);
    }

    /** The products or variants closest to running out (the same list as the Products screen's low-stock view). */
    private function lowStock(array $permissions): array
    {
        $this->queries += 3; // count, rows, option labels
        $canOpen = Checklist::can($permissions, 'products.manage');
        $list = (new Products($this->pdo))->lowStock(1, self::LOW_STOCK);
        return array_map(static fn(array $i): array => [
            'product_id' => $i['product_id'],
            'variant_id' => $i['variant_id'],
            'name' => $i['name'],
            'variant_label' => $i['variant_label'],
            'stock_quantity' => $i['stock_quantity'],
            'low_stock_threshold' => $i['low_stock_threshold'],
            'stock_state' => $i['stock_state'],
            'href' => $canOpen ? '/products/' . $i['product_id'] : null,
        ], $list['items']);
    }

    /** The newest orders, whatever the range. Columns are listed on purpose: no phone, address or email. */
    private function recentOrders(): array
    {
        $rows = $this->all(
            'SELECT id, order_number, customer_name, total, order_status, payment_status, created_at FROM orders ORDER BY id DESC LIMIT ' . self::RECENT_ORDERS,
            []
        );
        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'order_number' => (int) $r['order_number'],
            'customer_name' => (string) $r['customer_name'],
            'total' => Money::dec(self::cents($r['total'])),
            'order_status' => (string) $r['order_status'],
            'payment_status' => (string) $r['payment_status'],
            'created_at' => OrderRepository::iso((string) $r['created_at']),
        ], $rows);
    }

    private function gettingStarted(array $settings, array $permissions): array
    {
        $f = $this->one(
            'SELECT EXISTS (SELECT 1 FROM products WHERE status = \'published\' AND deleted_at IS NULL) AS published,
                    EXISTS (SELECT 1 FROM product_images i JOIN products p ON p.id = i.product_id WHERE p.deleted_at IS NULL) AS photo',
            []
        );
        return Checklist::build($settings, (bool) (int) $f['published'], (bool) (int) $f['photo'], $permissions);
    }

    // ---------- helpers ----------

    /** All the plain settings the dashboard needs, in one read. A key that was never saved is missing from the result. @return array<string,string> */
    private function settings(): array
    {
        $keys = array_merge(['shop_timezone'], Checklist::SETTING_KEYS);
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $out = [];
        foreach ($this->all("SELECT setting_key, setting_value FROM settings WHERE is_secret = 0 AND setting_key IN ($marks)", $keys) as $r) {
            $out[(string) $r['setting_key']] = (string) $r['setting_value'];
        }
        return $out;
    }

    private function timezone(array $settings): string
    {
        $tz = $settings['shop_timezone'] ?? '';
        return in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : self::DEFAULT_TIMEZONE;
    }

    /** Money from the database (a DECIMAL string, or a number on SQLite) to whole paisa. */
    private static function cents(mixed $v): int
    {
        return Money::cents($v) ?? 0;
    }

    /**
     * Change against the previous period. Percent has one decimal, as text, worked out with whole numbers (half rounds away from zero).
     * trend: up, down, same, or new (the earlier period was zero and this one is not, so a percent would mean nothing).
     * @return array{percent:?string,trend:string}
     */
    public static function change(int $now, int $before): array
    {
        if ($before === 0) {
            return $now === 0 ? ['percent' => '0.0', 'trend' => 'same'] : ['percent' => null, 'trend' => 'new'];
        }
        $tenths = intdiv(abs($now - $before) * 2000 + $before, 2 * $before); // |now - before| / before in tenths of a percent, rounded
        $signed = $now < $before ? -$tenths : $tenths;
        return [
            'percent' => ($signed < 0 ? '-' : '') . intdiv($tenths, 10) . '.' . ($tenths % 10),
            'trend' => $signed > 0 ? 'up' : ($signed < 0 ? 'down' : 'same'),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function all(string $sql, array $params): array
    {
        $this->queries++;
        if ($this->onQuery !== null) {
            ($this->onQuery)($sql, $params);
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    private function one(string $sql, array $params): array
    {
        return $this->all($sql, $params)[0] ?? [];
    }
}

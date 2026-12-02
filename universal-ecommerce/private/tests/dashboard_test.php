<?php
declare(strict_types=1);

// Run: php private/tests/dashboard_test.php     (no web server, no MySQL: SQLite in memory)
// Task 13. Runs the REAL migration files through the test translator, seeds a known set of orders and compares every number
// with a hand calculation (the calculations are written next to the seed). It does not prove the SQL runs on MySQL/MariaDB.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Catalog\Products;
use App\Dashboard\{Checklist, Dashboard, Range};
use App\Orders\{DbCatalog, DbStock, OrderActions, OrderService, OrderSettings};

date_default_timezone_set('UTC');
$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}

function newDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $m = dirname(__DIR__) . '/migrations/';
    MysqlToSqlite::apply($pdo, array_map(fn(string $f) => $m . $f, [
        '0200_create_admin_users.sql', '0400_create_categories.sql', '0401_create_products.sql', '0402_create_product_options.sql',
        '0403_create_product_option_values.sql', '0404_create_product_images.sql', '0405_create_product_variants.sql',
        '0406_create_variant_option_values.sql', '0407_create_stock_movements.sql', '0500_create_orders.sql', '0501_create_order_items.sql',
        '0502_create_order_events.sql', '0503_create_order_flags.sql', '0504_add_orders_source_facts.sql', '1501_add_cost_fields.sql', '0602_create_customers.sql', '1300_add_orders_dashboard_index.sql', '1301_add_customers_created_index.sql',
    ]));
    $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT \'general\', updated_by INTEGER, created_at TEXT, updated_at TEXT)');
    return $pdo;
}
function setting(PDO $pdo, string $k, string $v, int $secret = 0): void
{
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value, is_secret, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$k, $v, $secret, '2026-01-01', '2026-01-01']);
}
function product(PDO $pdo, string $name, array $o = []): int
{
    $o += ['status' => 'published', 'track' => 1, 'stock' => 50, 'threshold' => 5, 'variants' => 0, 'deleted' => null];
    $pdo->prepare('INSERT INTO products (name, slug, price, status, track_stock, stock_quantity, low_stock_threshold, has_variants, deleted_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$name, 's-' . bin2hex(random_bytes(5)), '500.00', $o['status'], $o['track'], $o['stock'], $o['threshold'], $o['variants'], $o['deleted'], '2026-01-01 00:00:00', '2026-01-01 00:00:00']);
    return (int) $pdo->lastInsertId();
}
function variant(PDO $pdo, int $pid, int $stock, int $active = 1): void
{
    $pdo->prepare('INSERT INTO product_variants (product_id, stock_quantity, is_active, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$pid, $stock, $active, '2026-01-01', '2026-01-01']);
}
/** One order row with its items. $items = [[product_id|null, name, qty, line_total], ...] */
function order(PDO $pdo, string $utc, string $total, string $status, string $pay, array $items, string $notif = 'not_needed', string $name = 'Customer'): int
{
    $pdo->prepare('INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, total, payment_method, payment_status, order_status, notification_status, created_at, updated_at) VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([bin2hex(random_bytes(16)), $name, '01711111111', 'Secret Road 9', 'Mirpur', 'Dhaka', $total, 'cod', $pay, $status, $notif, $utc, $utc]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('UPDATE orders SET order_number = ? WHERE id = ?')->execute([$id + 1000, $id]);
    foreach ($items as [$pid, $pname, $qty, $line]) {
        $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $pid, $pname, '0.00', $qty, $line, $utc, $utc]);
    }
    return $id;
}
function customer(PDO $pdo, string $utc, int $n): void
{
    $pdo->prepare('INSERT INTO customers (name, phone, created_at, updated_at) VALUES (?,?,?,?)')->execute(["C$n", '0171000000' . $n, $utc, $utc]);
}
function dec(string $a, string $b): bool { return $a === $b; }

$owner = ['dashboard.view', 'products.manage', 'orders.manage', 'coupons.manage', 'customers.view', 'payments.settings', 'notifications.settings', 'chat.settings', 'appearance.manage', 'content.manage', 'settings.manage', 'users.manage'];
$staff = ['dashboard.view', 'products.manage', 'orders.manage', 'coupons.manage', 'customers.view'];

// ============================================================ 1. migrations
echo "\n1. Migrations\n";
$mig = dirname(__DIR__) . '/migrations';
$mine = array_map('basename', glob($mig . '/13*.sql'));
check('two files in range 1300-1399', $mine === ['1300_add_orders_dashboard_index.sql', '1301_add_customers_created_index.sql'], json_encode($mine));
foreach ($mine as $f) {
    $sql = (string) file_get_contents("$mig/$f");
    check("$f: a single CREATE INDEX, no table created or changed", substr_count($sql, 'CREATE INDEX') === 1 && !str_contains($sql, 'CREATE TABLE') && !str_contains($sql, 'ALTER'));
}
$pdo = newDb();
$before = $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn();
MysqlToSqlite::apply($pdo, [$mig . '/1300_add_orders_dashboard_index.sql', $mig . '/1301_add_customers_created_index.sql']);
check('applying them a second time changes nothing (SQLite translation)', $before === $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn());
check('the two indexes exist', (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('idx_orders_dashboard','idx_customers_created')")->fetchColumn() === 2);

// ============================================================ 2. Range maths
echo "\n2. Range and time zones\n";
$utc = new DateTimeZone('UTC');
$dhaka = new DateTimeZone('Asia/Dhaka');
$now = new DateTimeImmutable('2026-11-23 10:00:00', $utc); // 16:00 in Dhaka
$r = new Range('today', $dhaka, $now);
check('today in Dhaka starts at 18:00 UTC the day before', Range::utc($r->start) === '2026-11-22 18:00:00' && Range::utc($r->end) === '2026-11-23 18:00:00');
check('previous period of today is yesterday', Range::utc($r->prevStart) === '2026-11-21 18:00:00' && Range::utc($r->prevEnd) === '2026-11-22 18:00:00');
$r7 = new Range('7d', $dhaka, $now);
check('7d starts six days before today, previous 7d ends where it starts', Range::utc($r7->start) === '2026-11-16 18:00:00' && Range::utc($r7->prevStart) === '2026-11-09 18:00:00' && Range::utc($r7->prevEnd) === '2026-11-16 18:00:00');
$r30 = new Range('30d', $dhaka, $now);
check('30d starts 29 days before today', Range::utc($r30->start) === '2026-10-24 18:00:00' && count($r30->buckets()) === 30);
check('today has 24 hourly buckets labelled from 00:00', count($r->buckets()) === 24 && $r->buckets()[0]['label'] === '00:00' && $r->buckets()[23]['label'] === '23:00');
check('7d has 7 day buckets with local dates', array_column($r7->buckets(), 'date') === ['2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23']);
$late = new Range('today', $dhaka, new DateTimeImmutable('2026-11-22 18:30:00', $utc)); // 00:30 on the 23rd in Dhaka
check('midnight: 18:30 UTC on the 22nd is already the 23rd in Dhaka', Range::utc($late->start) === '2026-11-22 18:00:00');
$ny = new DateTimeZone('America/New_York');
check('a 25-hour day (clock goes back) has 25 hourly buckets', count((new Range('today', $ny, new DateTimeImmutable('2026-11-01 17:00:00', $utc)))->buckets()) === 25);
check('a 23-hour day (clock goes forward) has 23 hourly buckets', count((new Range('today', $ny, new DateTimeImmutable('2026-03-08 17:00:00', $utc)))->buckets()) === 23);
$threw = false;
try { new Range('year', $dhaka); } catch (InvalidArgumentException) { $threw = true; }
check('an unknown range is refused', $threw);

// ============================================================ 3. change maths
echo "\n3. Change against the previous period\n";
check('3 against 2 is up 50.0', Dashboard::change(3, 2) === ['percent' => '50.0', 'trend' => 'up']);
check('165000 against 70000 is up 135.7 (rounded)', Dashboard::change(165000, 70000) === ['percent' => '135.7', 'trend' => 'up']);
check('1 against 3 is down 66.7', Dashboard::change(1, 3) === ['percent' => '-66.7', 'trend' => 'down']);
check('same value is same 0.0', Dashboard::change(5, 5) === ['percent' => '0.0', 'trend' => 'same']);
check('earlier period zero and now something is "new" with no percent', Dashboard::change(4, 0) === ['percent' => null, 'trend' => 'new']);
check('both zero is same 0.0, not "new"', Dashboard::change(0, 0) === ['percent' => '0.0', 'trend' => 'same']);
check('down to zero is down 100.0', Dashboard::change(0, 8) === ['percent' => '-100.0', 'trend' => 'down']);
check('half rounds away from zero: 1 against 8 is -87.5, 1 against 16 is -93.8', Dashboard::change(1, 8)['percent'] === '-87.5' && Dashboard::change(1, 16)['percent'] === '-93.8');

// ============================================================ 4. the seeded shop
echo "\n4. Seeded shop: every number against a hand calculation (now = 2026-11-23 10:00 UTC = 16:00 Dhaka)\n";
$pdo = newDb();
setting($pdo, 'shop_name', 'Test Shop');
$p1 = product($pdo, 'Cotton Shirt', ['stock' => 3]);                 // low (3 <= 5)
$p2 = product($pdo, 'Denim Jeans', ['stock' => 0]);                  // out
$p3 = product($pdo, 'Cap', ['stock' => 50]);                         // in stock
$p4 = product($pdo, 'Zebra Scarf', ['variants' => 1, 'stock' => 0]); // variants 2 + 1 = 3 -> low; the inactive variant is ignored
variant($pdo, $p4, 2); variant($pdo, $p4, 1); variant($pdo, $p4, 100, 0);
product($pdo, 'Untracked Gift', ['track' => 0, 'stock' => 0]);       // does not track stock: never listed
product($pdo, 'Deleted Thing', ['stock' => 0, 'deleted' => '2026-02-01 00:00:00']); // soft deleted: never listed
$p7 = product($pdo, 'Draft Mug', ['status' => 'draft', 'stock' => 1]); // a draft counts like the Products screen does

// Chronological, so ids and created_at agree. Dhaka is UTC+6. [UTC time => Dhaka time]
$K = order($pdo, '2026-10-01 05:00:00', '5000.00', 'delivered', 'paid', [[$p1, 'Cotton Shirt', 5, '5000.00']]);
$L = order($pdo, '2026-11-05 05:00:00', '1200.00', 'delivered', 'paid', [[$p1, 'Cotton Shirt', 2, '1200.00']]);
$I = order($pdo, '2026-11-12 04:00:00', '900.00', 'delivered', 'paid', [[$p1, 'Cotton Shirt', 1, '500.00'], [$p2, 'Denim Jeans', 1, '400.00']]);
$J = order($pdo, '2026-11-15 04:00:00', '100.00', 'new', 'unpaid', [[$p3, 'Cap', 1, '100.00']]);
$H = order($pdo, '2026-11-18 12:00:00', '800.00', 'delivered', 'paid', [[$p2, 'Denim Jeans', 2, '800.00']]);               // 18:00 on the 18th
$F = order($pdo, '2026-11-19 05:00:00', '600.00', 'delivered', 'paid', [[$p1, 'Cotton Shirt', 1, '500.00'], [$p3, 'Cap', 1, '100.00']]);
$G = order($pdo, '2026-11-19 07:00:00', '250.00', 'packed', 'unpaid', [[$p3, 'Cap', 2, '250.00']]);
$M = order($pdo, '2026-11-21 06:00:00', '450.00', 'new', 'pending_verification', [[$p3, 'Cap', 3, '450.00']], 'failed');   // 12:00 on the 21st
$E = order($pdo, '2026-11-22 06:00:00', '400.00', 'delivered', 'paid', [[$p3, 'Cap', 4, '400.00']]);                        // 12:00 on the 22nd
$D = order($pdo, '2026-11-22 17:30:00', '300.00', 'shipped', 'paid', [[$p2, 'Denim Jeans', 1, '300.00']]);                  // 23:30 on the 22nd (before midnight)
$A = order($pdo, '2026-11-22 18:30:00', '1000.00', 'new', 'unpaid', [[$p1, 'Cotton Shirt', 2, '1000.00']], 'not_needed', 'Alice');   // 00:30 on the 23rd (after midnight)
$N = order($pdo, '2026-11-23 08:00:00', '150.00', 'confirmed', 'unpaid', [[null, 'Old Hat', 1, '150.00']]);                  // 14:00; product no longer exists
$B = order($pdo, '2026-11-23 09:00:00', '500.00', 'confirmed', 'paid', [[$p1, 'Cotton Shirt', 1, '500.00']]);                // 15:00
$C = order($pdo, '2026-11-23 09:30:00', '700.00', 'cancelled', 'paid', [[$p2, 'Denim Jeans', 10, '700.00']], 'failed');     // cancelled: not a sale
customer($pdo, '2026-11-23 09:00:00', 1); customer($pdo, '2026-11-22 17:30:00', 2); customer($pdo, '2026-11-19 05:00:00', 3); customer($pdo, '2026-10-01 05:00:00', 4);

$dash = new Dashboard($pdo, fn() => $now);

// ---- today. Sales: A 1000 + B 500 + N 150 = 3 orders, 1650.00. C is cancelled. Collected (paid, not cancelled): B = 500.00.
$t = $dash->build('today', $staff);
check('today: 3 sales orders (the cancelled one is left out)', $t['cards']['orders']['value'] === 3, json_encode($t['cards']['orders']));
check('today: revenue 1650.00', $t['cards']['revenue']['value'] === '1650.00');
check('today: collected 500.00 (paid orders, cancelled excluded)', $t['cards']['collected']['value'] === '500.00');
check('today: average order 550.00', $t['cards']['average_order']['value'] === '550.00');
check('today: previous period is yesterday: D 300 + E 400 = 2 orders, 700.00', $t['cards']['orders']['previous'] === 2 && $t['cards']['revenue']['previous'] === '700.00');
check('today: orders up 50.0, revenue up 135.7', $t['cards']['orders']['change'] === ['percent' => '50.0', 'trend' => 'up'] && $t['cards']['revenue']['change'] === ['percent' => '135.7', 'trend' => 'up']);
check('today: new customers 1 (only the one made after 18:00 UTC yesterday)', $t['cards']['new_customers']['value'] === 1);
$st = array_column($t['orders_by_status'], 'count', 'status');
check('today: status counts new 1, confirmed 2, cancelled 1, others 0', $st === ['new' => 1, 'confirmed' => 2, 'packed' => 0, 'shipped' => 0, 'delivered' => 0, 'cancelled' => 1], json_encode($st));
check('today: statuses come in the order of the flow', array_column($t['orders_by_status'], 'status') === ['new', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled']);
check('today: 24 chart points; A in 00:00, N in 14:00, B in 15:00, all other hours zero',
    count($t['sales_chart']) === 24
    && $t['sales_chart'][0]['orders'] === 1 && $t['sales_chart'][0]['revenue'] === '1000.00'
    && $t['sales_chart'][14]['orders'] === 1 && $t['sales_chart'][14]['revenue'] === '150.00'
    && $t['sales_chart'][15]['orders'] === 1 && $t['sales_chart'][15]['revenue'] === '500.00'
    && array_sum(array_column($t['sales_chart'], 'orders')) === 3 && count(array_filter($t['sales_chart'], fn($p) => $p['orders'] === 0 && $p['revenue'] === '0.00')) === 21);
check('today: top products Cotton Shirt 3 units 1500.00 then Old Hat (deleted product, name from the order item) 1 unit 150.00; the cancelled jeans are not counted',
    $t['top_products'] === [
        ['product_id' => $p1, 'name' => 'Cotton Shirt', 'units' => 3, 'revenue' => '1500.00'],
        ['product_id' => null, 'name' => 'Old Hat', 'units' => 1, 'revenue' => '150.00'],
    ], json_encode($t['top_products']));

// ---- 7 days (17 to 23 Nov Dhaka)
// Sales: H 800 (18th), F 600 + G 250 (19th), M 450 (21st), D 300 + E 400 (22nd), A 1000 + N 150 + B 500 (23rd) = 9 orders, 4450.00. Nothing on the 17th and 20th.
// Collected: B 500 + D 300 + E 400 + F 600 + H 800 = 2600.00 (A, G, N unpaid; M waiting for a check).
// Previous 7 days (10 to 16 Nov): I 900 + J 100 = 2 orders, 1000.00.  Orders (9-2)/2 = 350.0%.  Revenue (4450-1000)/1000 = 345.0%.
$w = $dash->build('7d', $staff);
check('7d: 9 orders, revenue 4450.00, collected 2600.00, average 494.44 (4450/9 rounded)',
    $w['cards']['orders']['value'] === 9 && $w['cards']['revenue']['value'] === '4450.00' && $w['cards']['collected']['value'] === '2600.00' && $w['cards']['average_order']['value'] === '494.44', json_encode($w['cards']));
check('7d: previous 2 orders and 1000.00; up 350.0 and up 345.0', $w['cards']['orders']['previous'] === 2 && $w['cards']['revenue']['previous'] === '1000.00'
    && $w['cards']['orders']['change']['percent'] === '350.0' && $w['cards']['revenue']['change']['percent'] === '345.0');
check('7d: new customers 3 (the 19th, 22nd and 23rd; not the one from October)', $w['cards']['new_customers']['value'] === 3);
$days = array_column($w['sales_chart'], null, 'date');
check('7d: 7 points, a day with no orders is a zero point not a gap (17th and 20th)', count($w['sales_chart']) === 7
    && $days['2026-11-17']['orders'] === 0 && $days['2026-11-17']['revenue'] === '0.00' && $days['2026-11-20']['orders'] === 0 && $days['2026-11-20']['revenue'] === '0.00');
check('7d: per day 18th 1/800, 19th 2/850, 21st 1/450, 22nd 2/700, 23rd 3/1650',
    [$days['2026-11-18']['orders'], $days['2026-11-18']['revenue'], $days['2026-11-19']['orders'], $days['2026-11-19']['revenue'], $days['2026-11-21']['orders'], $days['2026-11-21']['revenue'], $days['2026-11-22']['orders'], $days['2026-11-22']['revenue'], $days['2026-11-23']['orders'], $days['2026-11-23']['revenue']]
    === [1, '800.00', 2, '850.00', 1, '450.00', 2, '700.00', 3, '1650.00']);
// Midnight test: D (23:30 Dhaka, 17:30 UTC on the 22nd) and A (00:30 Dhaka, 18:30 UTC on the 22nd) share a UTC date but not a Dhaka date.
check('midnight: D (23:30) is on the 22nd and A (00:30) on the 23rd although both are 22 Nov in UTC; grouping by UTC date would put 3 orders on the 22nd',
    $days['2026-11-22']['orders'] === 2 && $days['2026-11-23']['orders'] === 3
    && substr((string) $pdo->query("SELECT created_at FROM orders WHERE id = $A")->fetchColumn(), 0, 10) === '2026-11-22'
    && substr((string) $pdo->query("SELECT created_at FROM orders WHERE id = $D")->fetchColumn(), 0, 10) === '2026-11-22');
$st = array_column($w['orders_by_status'], 'count', 'status');
check('7d: status counts new 2, confirmed 2, packed 1, shipped 1, delivered 3, cancelled 1', $st === ['new' => 2, 'confirmed' => 2, 'packed' => 1, 'shipped' => 1, 'delivered' => 3, 'cancelled' => 1], json_encode($st));
// Units: Cap E4 + F1 + G2 + M3 = 10 (1200.00); Cotton Shirt A2 + B1 + F1 = 4 (2000.00); Denim D1 + H2 = 3 (1100.00); Old Hat 1 (150.00). The cancelled 10 jeans are not counted.
check('7d: top products by units: Cap 10, Cotton Shirt 4, Denim Jeans 3, Old Hat 1', array_map(fn($p) => [$p['name'], $p['units'], $p['revenue']], $w['top_products'])
    === [['Cap', 10, '1200.00'], ['Cotton Shirt', 4, '2000.00'], ['Denim Jeans', 3, '1100.00'], ['Old Hat', 1, '150.00']], json_encode($w['top_products']));

// ---- 30 days (25 Oct to 23 Nov): the 7d sales + L 1200 + I 900 + J 100 = 12 orders, 6650.00. Previous 30 days (25 Sep to 24 Oct): K 5000 = 1 order.
$m = $dash->build('30d', $owner);
check('30d: 12 orders, revenue 6650.00, 30 points', $m['cards']['orders']['value'] === 12 && $m['cards']['revenue']['value'] === '6650.00' && count($m['sales_chart']) === 30);
check('30d: previous 1 order and 5000.00; orders up 1100.0, revenue up 33.0', $m['cards']['orders']['previous'] === 1 && $m['cards']['revenue']['previous'] === '5000.00'
    && $m['cards']['orders']['change']['percent'] === '1100.0' && $m['cards']['revenue']['change']['percent'] === '33.0');
check('30d: the chart adds up to the card', array_sum(array_column($m['sales_chart'], 'orders')) === 12 && array_sum(array_map(fn($p) => (int) round((float) $p['revenue'] * 100), $m['sales_chart'])) === 665000);
check('30d: the order from October (K) is in neither this period nor shown as a sale today', $m['cards']['revenue']['value'] !== '11650.00');

// ---- needs attention (all time, not per range)
// new orders: M, J, A = 3.  payment to check: M = 1.  failed alerts: M and C = 2 (counted as they are, a cancelled order too).
// low stock: Cotton Shirt (3), Zebra Scarf (variants 2 + 1 = 3), Draft Mug (1) = 3.  out of stock: Denim Jeans = 1.
$na = array_column($t['needs_attention']['items'], null, 'key');
check('attention: new 3, payments 1, failed alerts 2, low stock 3, out of stock 1, total 10',
    [$na['new_orders']['count'], $na['payments_to_check']['count'], $na['failed_alerts']['count'], $na['low_stock']['count'], $na['out_of_stock']['count'], $t['needs_attention']['total']] === [3, 1, 2, 3, 1, 10], json_encode($na));
check('attention: the same numbers whatever the range', $dash->build('30d', $staff)['needs_attention'] === $t['needs_attention']);
check('attention: each item has the address of the filtered list',
    $na['new_orders']['href'] === '/orders?status=new' && $na['payments_to_check']['href'] === '/orders?payment_status=pending_verification'
    && $na['failed_alerts']['href'] === '/orders?notification_status=failed' && $na['low_stock']['href'] === '/products?stock=low' && $na['out_of_stock']['href'] === '/products?stock=out');
$pl = new Products($pdo);
check('attention counts equal the Products screen filters (stock=low, stock=out)', $pl->list(['stock' => 'low'], 1, 20)['pagination']['total'] === 3 && $pl->list(['stock' => 'out'], 1, 20)['pagination']['total'] === 1);
$repo = new App\Orders\OrderRepository($pdo);
check('attention counts equal the orders list with the same filters (status=new, payment_status, notification_status)',
    $repo->list(App\Orders\OrderRepository::filters(['status' => 'new']), 1, 20)['pagination']['total'] === 3
    && $repo->list(App\Orders\OrderRepository::filters(['payment_status' => 'pending_verification']), 1, 20)['pagination']['total'] === 1
    && $repo->list(App\Orders\OrderRepository::filters(['notification_status' => 'failed']), 1, 20)['pagination']['total'] === 2);
$threw = false;
try { App\Orders\OrderRepository::filters(['notification_status' => 'bogus']); } catch (App\Orders\OrderException $e) { $threw = $e->status === 422; }
check('an unknown notification_status filter is a 422', $threw);

// ---- low stock list: closest to running out first; variants are listed one by one; inactive variants and untracked/deleted products never
$ls = array_map(fn($i) => [$i['name'], $i['variant_label'] === null ? null : 'v', $i['stock_quantity']], $t['low_stock']);
check('low stock list: Denim Jeans 0, Draft Mug 1, Zebra Scarf (variant) 1, Zebra Scarf (variant) 2, Cotton Shirt 3', $ls === [['Denim Jeans', null, 0], ['Draft Mug', null, 1], ['Zebra Scarf', 'v', 1], ['Zebra Scarf', 'v', 2], ['Cotton Shirt', null, 3]] || $ls === [['Denim Jeans', null, 0], ['Draft Mug', null, 1], ['Zebra Scarf', null, 1], ['Zebra Scarf', null, 2], ['Cotton Shirt', null, 3]], json_encode($ls));
check('low stock list: at most five, each with a state and an address', count($t['low_stock']) <= 5 && $t['low_stock'][0]['stock_state'] === 'out' && $t['low_stock'][0]['href'] === '/products/' . $p2);

// ---- recent orders: newest 8 whatever the range, no contact details
$ro = $t['recent_orders'];
check('recent orders: the 8 newest by id: C, B, N, A, D, E, M, G', array_column($ro, 'id') === [$C, $B, $N, $A, $D, $E, $M, $G], json_encode(array_column($ro, 'id')));
check('recent orders: number is id + 1000, name, total, status and an ISO UTC time', $ro[3]['order_number'] === $A + 1000 && $ro[3]['customer_name'] === 'Alice' && $ro[3]['total'] === '1000.00' && $ro[3]['order_status'] === 'new' && $ro[3]['created_at'] === '2026-11-22T18:30:00Z');
check('recent orders are the same in every range', $dash->build('30d', $staff)['recent_orders'] === $ro);

// ---- privacy and shape
$json = json_encode($t);
check('no phone number, street address or email anywhere in the answer', !str_contains($json, '01711111111') && !str_contains($json, 'Secret Road') && !str_contains($json, '"phone"') && !str_contains($json, 'address_line') && !str_contains($json, '"email"'));
check('no secret or token field names in the answer', !preg_match('/token|password|secret/i', $json));
check('money values are strings with two decimals', (bool) preg_match('/^\d+\.\d{2}$/', $t['cards']['revenue']['value']) && (bool) preg_match('/^\d+\.\d{2}$/', $t['cards']['collected']['value']) && is_string($t['sales_chart'][0]['revenue']));
check('query count stays small (at most 20 reads for the biggest range)', $dash->queries <= 20, (string) $dash->queries);
$dash->build('30d', $owner);
echo "     (reads for the 30d answer: {$dash->queries})\n";

// ---- time zone setting is used
setting($pdo, 'shop_timezone', 'UTC');
$u = (new Dashboard($pdo, fn() => $now))->build('today', $staff);
// In UTC "today" is 23 Nov 00:00 to 24 Nov 00:00 UTC: N 150 + B 500 = 2 orders, 650.00 (A is on the 22nd in UTC; C cancelled).
check('shop_timezone UTC changes the day boundaries: today = N + B = 2 orders, 650.00 (the same orders in Dhaka time were 3 and 1650.00)', $u['cards']['orders']['value'] === 2 && $u['cards']['revenue']['value'] === '650.00' && $u['range']['timezone'] === 'UTC');
$pdo->exec("UPDATE settings SET setting_value = 'Mars/Base' WHERE setting_key = 'shop_timezone'");
check('a broken time zone setting falls back to Asia/Dhaka', (new Dashboard($pdo, fn() => $now))->build('today', $staff)['range']['timezone'] === 'Asia/Dhaka');

// ============================================================ 5. empty shop
echo "\n5. Empty shop\n";
$e = newDb();
$ed = (new Dashboard($e, fn() => $now))->build('30d', $staff);
check('zeros everywhere: orders 0, revenue 0.00, collected 0.00, average 0.00, new customers 0',
    $ed['cards']['orders']['value'] === 0 && $ed['cards']['revenue']['value'] === '0.00' && $ed['cards']['collected']['value'] === '0.00' && $ed['cards']['average_order']['value'] === '0.00' && $ed['cards']['new_customers']['value'] === 0);
check('empty: change is "same" (not "new") when both periods are zero', $ed['cards']['orders']['change']['trend'] === 'same' && $ed['cards']['revenue']['change']['trend'] === 'same');
check('empty: 30 zero points, 6 statuses at 0, no top products, no low stock, no recent orders, attention 0',
    count($ed['sales_chart']) === 30 && count(array_filter($ed['sales_chart'], fn($p) => $p['orders'] === 0 && $p['revenue'] === '0.00')) === 30
    && array_sum(array_column($ed['orders_by_status'], 'count')) === 0 && $ed['top_products'] === [] && $ed['low_stock'] === [] && $ed['recent_orders'] === [] && $ed['needs_attention']['total'] === 0);
$miss = array_column(array_filter($ed['getting_started']['items'], fn($i) => !$i['done']), 'key');
check('empty: the checklist is not complete and lists what is missing (cash on delivery is built in, so payment is not missing)',
    $ed['getting_started']['complete'] === false && $miss === ['shop_name', 'delivery', 'published_product', 'product_photo', 'alert_channel', 'chat_links', 'logo', 'owner_email'], json_encode($miss));
check('empty: today also works (24 hourly points)', count((new Dashboard($e, fn() => $now))->build('today', $staff)['sales_chart']) === 24);

// ============================================================ 6. fully set up shop
echo "\n6. Fully set-up shop\n";
$f = newDb();
foreach (['shop_name' => 'Full Shop', 'shop_email' => 'owner@shop.test', 'delivery_charge_default' => '60', 'chat_whatsapp_url' => 'https://wa.me/8801712345678', 'telegram_enabled' => '1',
    'shop_logo' => '{"path":"site/abc.webp","width":300,"height":100}'] as $k => $v) {
    setting($f, $k, $v);
}
$fp = product($f, 'Shirt');
$f->prepare('INSERT INTO product_images (product_id, path_large, path_medium, path_thumb, width, height, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$fp, 'a', 'b', 'c', 1, 1, '2026-01-01', '2026-01-01']);
$fd = (new Dashboard($f, fn() => $now))->build('today', $owner);
check('full: every item is done and the checklist is complete (the screen hides it)', $fd['getting_started']['complete'] === true && $fd['getting_started']['done'] === 9 && $fd['getting_started']['total'] === 9);
$f->exec("UPDATE settings SET setting_value = '' WHERE setting_key = 'shop_logo'");
check('full: removing the logo makes exactly the logo item open again', array_column(array_filter((new Dashboard($f, fn() => $now))->build('today', $owner)['getting_started']['items'], fn($i) => !$i['done']), 'key') === ['logo']);
$f->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'delivery_charge_default'");
check('delivery with charge 0 and no areas is not done; one area (even with 0 charge) makes it done',
    in_array('delivery', array_column(array_filter((new Dashboard($f, fn() => $now))->build('today', $owner)['getting_started']['items'], fn($i) => !$i['done']), 'key'), true)
    && Checklist::build(['delivery_areas' => '[{"key":"all","label":"Everywhere","charge":"0.00"}]'], false, false, [])['items'][1]['done'] === true);
$sw = Checklist::build(['cod_enabled' => '0', 'bkash_enabled' => '0'], false, false, []);
check('payment: once on/off switches exist at least one must be on', array_column($sw['items'], 'done', 'key')['payment_method'] === false && array_column(Checklist::build(['cod_enabled' => '0', 'bkash_enabled' => '1'], false, false, [])['items'], 'done', 'key')['payment_method'] === true);
$ch = array_column(Checklist::build([], false, false, ['settings.manage', 'products.manage'])['items'], 'href', 'key');
check('checklist addresses depend on permission: given only when the person may open the page', $ch['shop_name'] === '/settings' && $ch['published_product'] === '/products/new' && $ch['alert_channel'] === null && $ch['chat_links'] === null && $ch['payment_method'] === null);
$sd = array_column($dash->build('today', $staff)['getting_started']['items'], 'href', 'key');
check('staff get no address for pages they cannot open, and still get 200-style data', $sd['shop_name'] === null && $sd['alert_channel'] === null && $sd['published_product'] === '/products/new');
$od = array_column($dash->build('today', $owner)['getting_started']['items'], 'href', 'key');
check('owner gets every address', !in_array(null, $od, true) && $od['alert_channel'] === '/notifications' && $od['chat_links'] === '/chat-links' && $od['payment_method'] === '/payments');

// ============================================================ 7. cancelling returns stock; the low-stock list follows the real stock
echo "\n7. A cancelled order's stock return\n";
$c = newDb();
$cp = product($c, 'Return Me', ['stock' => 6]);
$svc = new OrderService($c, new DbCatalog($c), new DbStock($c), new OrderSettings(fn(string $k) => null));
$o = $svc->create(['lines' => [['product_id' => $cp, 'quantity' => 2]], 'customer_name' => 'Rahim', 'phone' => '01712345678', 'address_line' => 'Road 1', 'area' => 'Mirpur', 'district' => 'Dhaka', 'payment_method' => 'cod', 'payment_mode' => 'none'])['order'];
$cd = new Dashboard($c);
$d1 = $cd->build('today', $staff);
check('after the sale stock is 4, so the product is low and the sale counts', array_column($d1['needs_attention']['items'], 'count', 'key')['low_stock'] === 1 && $d1['cards']['orders']['value'] === 1 && $d1['low_stock'][0]['stock_quantity'] === 4);
(new OrderActions($c, new DbStock($c)))->changeStatus($o['id'], 'cancelled', 'Customer called', false, null);
$d2 = $cd->build('today', $staff);
check('after cancelling: stock is back to 6 (not low), the order is not a sale, it is still counted under cancelled',
    array_column($d2['needs_attention']['items'], 'count', 'key')['low_stock'] === 0 && $d2['low_stock'] === [] && $d2['cards']['orders']['value'] === 0 && $d2['cards']['revenue']['value'] === '0.00'
    && array_column($d2['orders_by_status'], 'count', 'status')['cancelled'] === 1 && (int) $c->query("SELECT stock_quantity FROM products WHERE id = $cp")->fetchColumn() === 6);
check('cancelling does not make the product look out of stock or low a second time (returned exactly once)', array_column($d2['needs_attention']['items'], 'count', 'key')['out_of_stock'] === 0);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

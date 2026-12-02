<?php
declare(strict_types=1);

// Run: php private/tests/dashboard_perf.php [orders]        (default 20000)
// Task 13, acceptance 6. Generates fake orders, builds the 30-day dashboard answer, reports the number of reads and the time, and runs
// EXPLAIN on every read to show which index it uses. It FAILS if a read scans the whole order_items table.
//
//   SQLite (no server, translated real migrations):     php private/tests/dashboard_perf.php
//   Real MySQL or MariaDB (an EMPTY test database that already has the migrations applied; it writes fake orders into it):
//       PERF_DSN="mysql:host=127.0.0.1;dbname=shop_perf;charset=utf8mb4" PERF_USER=... PERF_PASS=... PERF_CONFIRM=yes php private/tests/dashboard_perf.php
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Dashboard\Dashboard;

date_default_timezone_set('UTC');
$n = max(1000, (int) ($argv[1] ?? 20000));
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$dsn = (string) getenv('PERF_DSN');
if ($dsn !== '') {
    if (getenv('PERF_CONFIRM') !== 'yes') { fwrite(STDERR, "Set PERF_CONFIRM=yes: this writes fake orders into the database named in PERF_DSN.\n"); exit(2); }
    $pdo = new PDO($dsn, (string) getenv('PERF_USER'), (string) getenv('PERF_PASS'), $opts);
    if ((int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() > 0) { fwrite(STDERR, "The orders table is not empty. Use an empty test database.\n"); exit(2); }
} else {
    $pdo = new PDO('sqlite::memory:', null, null, $opts);
    $m = dirname(__DIR__) . '/migrations/';
    MysqlToSqlite::apply($pdo, array_map(fn($f) => $m . $f, ['0400_create_categories.sql', '0401_create_products.sql', '0402_create_product_options.sql', '0403_create_product_option_values.sql', '0404_create_product_images.sql', '0405_create_product_variants.sql', '0500_create_orders.sql', '0501_create_order_items.sql', '0602_create_customers.sql', '1300_add_orders_dashboard_index.sql', '1301_add_customers_created_index.sql']));
    $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT, updated_by INTEGER, created_at TEXT, updated_at TEXT)');
}
$isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
mt_srand(13);
$now = new DateTimeImmutable('2026-11-23 10:00:00', new DateTimeZone('UTC'));
$ts = $now->format('Y-m-d H:i:s');

$pdo->beginTransaction();
for ($i = 1; $i <= 40; $i++) {
    $pdo->prepare('INSERT INTO products (name, slug, price, status, track_stock, stock_quantity, low_stock_threshold, has_variants, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute(["Product $i", "perf-$i", '100.00', 'published', 1, mt_rand(0, 60), 5, 0, $ts, $ts]);
}
$statuses = ['new', 'confirmed', 'packed', 'shipped', 'delivered', 'delivered', 'delivered', 'cancelled'];
$pays = ['paid', 'unpaid', 'paid', 'pending_verification'];
$io = $pdo->prepare('INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, total, payment_method, payment_status, order_status, notification_status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$ii = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)');
$t0 = microtime(true);
$items = 0;
for ($i = 1; $i <= $n; $i++) {
    $at = $now->modify('-' . mt_rand(0, 120 * 24 * 60) . ' minutes')->format('Y-m-d H:i:s'); // spread over 120 days
    $io->execute([1000 + $i, sprintf('%032d', $i), "Customer $i", '01711111111', 'Road 1', 'Mirpur', 'Dhaka', (mt_rand(2, 40) * 50) . '.00', 'cod', $pays[array_rand($pays)], $statuses[array_rand($statuses)], ['sent', 'sent', 'failed', 'not_needed'][mt_rand(0, 3)], $at, $at]);
    $id = (int) $pdo->lastInsertId();
    for ($k = mt_rand(1, 3); $k > 0; $k--) {
        $ii->execute([$id, mt_rand(1, 40), 'Product', '0.00', mt_rand(1, 4), '100.00', $at, $at]);
        $items++;
    }
    if ($i % 2000 === 0) { $pdo->commit(); $pdo->beginTransaction(); }
}
$pdo->commit();
if ($isMysql) { $pdo->exec('ANALYZE TABLE orders, order_items, customers, products'); }
printf("Generated %d orders and %d order items in %.1fs (%s)\n", $n, $items, microtime(true) - $t0, $isMysql ? 'MySQL/MariaDB' : 'SQLite');

$captured = [];
$dash = new Dashboard($pdo, fn() => $now, function (string $sql, array $params) use (&$captured): void { $captured[] = [$sql, $params]; });
$staff = ['dashboard.view', 'products.manage', 'orders.manage'];
foreach (['today', '7d', '30d'] as $range) {
    $captured = [];
    $t = microtime(true);
    $a = $dash->build($range, $staff);
    printf("%-5s %6.1f ms, %d reads, %d orders in range\n", $range, (microtime(true) - $t) * 1000, $dash->queries, $a['cards']['orders']['value']);
}

echo "\nEXPLAIN of every read of the 30d answer\n";
$bad = 0;
foreach ($captured as [$sql, $params]) {
    if (!preg_match('/^\s*SELECT/i', $sql)) { continue; }
    $label = trim(preg_replace('/\s+/', ' ', substr($sql, 0, 70)));
    try {
        $st = $pdo->prepare(($isMysql ? 'EXPLAIN ' : 'EXPLAIN QUERY PLAN ') . $sql);
        $st->execute($params);
        $plan = $st->fetchAll();
    } catch (Throwable $e) {
        echo "- $label ... (no plan: " . $e->getMessage() . ")\n";
        continue;
    }
    echo "- $label ...\n";
    foreach ($plan as $row) {
        if ($isMysql) {
            echo '    ' . ($row['table'] ?? '?') . ': type=' . ($row['type'] ?? '?') . ' key=' . ($row['key'] ?? 'NULL') . ' rows=' . ($row['rows'] ?? '?') . ' ' . ($row['Extra'] ?? '') . "\n";
            if (($row['table'] ?? '') === 'oi' || ($row['table'] ?? '') === 'order_items') {
                if (($row['type'] ?? '') === 'ALL') { $bad++; echo "    !! full scan of order_items\n"; }
            }
        } else {
            $d = (string) $row['detail'];
            echo "    $d\n";
            if (preg_match('/^SCAN (oi|order_items)\b/', $d)) { $bad++; echo "    !! full scan of order_items\n"; }
        }
    }
}
echo $bad === 0 ? "\nNo read scans the whole order_items table.\n" : "\n$bad read(s) scan the whole order_items table.\n";
exit($bad === 0 ? 0 : 1);

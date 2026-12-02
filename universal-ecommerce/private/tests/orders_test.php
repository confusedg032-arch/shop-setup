<?php
declare(strict_types=1);

// Run: php private/tests/orders_test.php     (no web server, no MySQL: SQLite in memory plus one file database for the race)
// Runs the REAL migration files 0200 and 0500-0502 through a small MySQL-to-SQLite translator.
// Product tables are task 04's real migrations (0400 to 0407).
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Core\App;
use App\Core\Logger;
use App\Orders\{CsvExport, DbCatalog, DbStock, Hooks, Money, OrderActions, OrderException, OrderGuards, OrderRepository, OrderService, OrderSettings, OrderSource, Phone, StatusFlow};

date_default_timezone_set('UTC');
Logger::configure(sys_get_temp_dir() . '/orders-test-logs-' . bin2hex(random_bytes(3)));

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}
function throwsOrder(callable $fn, ?string $code = null): bool
{
    try { $fn(); } catch (OrderException $e) { return $code === null || $e->errorCode === $code; }
    return false;
}

function newDb(string $dsn = 'sqlite::memory:'): PDO
{
    $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $mig = dirname(__DIR__) . '/migrations/';
    MysqlToSqlite::apply($pdo, [$mig . '0200_create_admin_users.sql', $mig . '0400_create_categories.sql', $mig . '0401_create_products.sql', $mig . '0402_create_product_options.sql', $mig . '0403_create_product_option_values.sql', $mig . '0404_create_product_images.sql', $mig . '0405_create_product_variants.sql', $mig . '0406_create_variant_option_values.sql', $mig . '0407_create_stock_movements.sql', $mig . '0500_create_orders.sql', $mig . '0501_create_order_items.sql', $mig . '0502_create_order_events.sql', $mig . '0503_create_order_flags.sql', $mig . '0504_add_orders_source_facts.sql', $mig . '1501_add_cost_fields.sql']);
    return $pdo;
}
function seedProduct(PDO $pdo, array $o = []): int
{
    $now = gmdate('Y-m-d H:i:s');
    $o += ['name' => 'Cotton Shirt', 'sku' => null, 'price' => '500.00', 'sale_price' => null, 'status' => 'published', 'track_stock' => 1, 'stock' => 10, 'backorder' => 0, 'variants' => 0, 'deleted_at' => null];
    $pdo->prepare('INSERT INTO products (name, slug, sku, price, sale_price, status, track_stock, stock_quantity, allow_backorder, has_variants, deleted_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$o['name'], 'p-' . bin2hex(random_bytes(6)), $o['sku'], $o['price'], $o['sale_price'], $o['status'], $o['track_stock'], $o['stock'], $o['backorder'], $o['variants'], $o['deleted_at'], $now, $now]);
    return (int) $pdo->lastInsertId();
}
function seedVariant(PDO $pdo, int $pid, array $o = []): int
{
    $now = gmdate('Y-m-d H:i:s');
    $o += ['sku' => null, 'price' => null, 'sale_price' => null, 'stock' => 5, 'active' => 1, 'opts' => []];
    $pdo->prepare('INSERT INTO product_variants (product_id, sku, price, sale_price, stock_quantity, is_active, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$pid, $o['sku'], $o['price'], $o['sale_price'], $o['stock'], $o['active'], $now, $now]);
    $vid = (int) $pdo->lastInsertId();
    foreach ($o['opts'] as $sort => [$oname, $oval]) {
        $pdo->prepare('INSERT INTO product_options (product_id, name, sort_order, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$pid, $oname, $sort, $now, $now]);
        $oid = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO product_option_values (option_id, value, sort_order, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$oid, $oval, 0, $now, $now]);
        $pdo->prepare('INSERT INTO variant_option_values (variant_id, option_value_id, created_at, updated_at) VALUES (?,?,?,?)')->execute([$vid, (int) $pdo->lastInsertId(), $now, $now]);
    }
    return $vid;
}
function stockOf(PDO $pdo, int $pid, ?int $vid = null): int
{
    return (int) ($vid === null
        ? $pdo->query("SELECT stock_quantity FROM products WHERE id = $pid")->fetchColumn()
        : $pdo->query("SELECT stock_quantity FROM product_variants WHERE id = $vid")->fetchColumn());
}
function count_(PDO $pdo, string $table): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}
function input(array $lines, array $over = []): array
{
    return $over + [
        'lines' => $lines, 'customer_name' => 'Rahim Uddin', 'phone' => '01712345678', 'address_line' => 'House 4, Road 2', 'area' => 'Dhanmondi',
        'district' => 'Dhaka', 'payment_method' => 'cod', 'payment_mode' => 'none',
    ];
}
function svc(PDO $pdo, array $settings = []): OrderService
{
    return new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(fn(string $k) => $settings[$k] ?? null));
}
function problemText(array $r): string
{
    return implode(' | ', array_map(fn($p) => $p['message'], $r['problems'] ?? []));
}

// ============================================================ 1. migrations
echo "\n1. Migrations (real files, translated to SQLite)\n";
$migDir = dirname(__DIR__) . '/migrations';
$files = array_map('basename', glob($migDir . '/05*.sql'));
check('five files in range 0500-0599', $files === ['0500_create_orders.sql', '0501_create_order_items.sql', '0502_create_order_events.sql', '0503_create_order_flags.sql', '0504_add_orders_source_facts.sql']);
foreach ($files as $f) {
    $sql = (string) file_get_contents("$migDir/$f");
    if (str_contains($sql, 'ALTER TABLE')) {
        check("$f: one ALTER TABLE, seven plain columns", substr_count($sql, 'ALTER TABLE') === 1 && substr_count($sql, 'ADD COLUMN') === 7);
        continue;
    }
    check("$f: one table, IF NOT EXISTS, InnoDB utf8mb4, id + created_at + updated_at", substr_count($sql, 'CREATE TABLE') === 1 && str_contains($sql, 'IF NOT EXISTS')
        && str_contains($sql, 'InnoDB') && str_contains($sql, 'utf8mb4') && str_contains($sql, 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT')
        && str_contains($sql, 'created_at DATETIME NOT NULL') && str_contains($sql, 'updated_at DATETIME NOT NULL'));
    check("$f: every money column is DECIMAL(12,2)", !preg_match('/(subtotal|total|charge|price)\s+(?!DECIMAL\(12,2\))/', $sql));
}
$pdo = newDb();
foreach (['orders' => '0500_create_orders', 'order_items' => '0501_create_order_items', 'order_events' => '0502_create_order_events'] as $t => $f) {
    $want = MysqlToSqlite::columnsOf((string) file_get_contents("$migDir/$f.sql"));
    $got = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
    check("table $t starts with the columns its migration declares", array_slice($got, 0, count($want)) === $want, json_encode(array_diff($want, $got)));
}
$sourceCols = ['source_channel', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer', 'user_agent', 'ip_hash'];
$orderCols = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
check('0504 added the source and device columns to orders', array_values(array_intersect($orderCols, $sourceCols)) === $sourceCols, json_encode(array_diff($sourceCols, $orderCols)));
$before = $pdo->query("SELECT group_concat(sql) FROM sqlite_master")->fetchColumn();
MysqlToSqlite::apply($pdo, [$migDir . '/0500_create_orders.sql', $migDir . '/0501_create_order_items.sql', $migDir . '/0502_create_order_events.sql', $migDir . '/0503_create_order_flags.sql', $migDir . '/0504_add_orders_source_facts.sql']);
check('applying them a second time changes nothing', $before === $pdo->query("SELECT group_concat(sql) FROM sqlite_master")->fetchColumn());

// ============================================================ 2. order service
echo "\n2. Order service: totals, tampering, validation\n";
$shirt = seedProduct($pdo, ['name' => 'Cotton Shirt', 'sku' => 'SH-1', 'price' => '500.00', 'stock' => 10]);
$tee = seedProduct($pdo, ['name' => 'Tee', 'price' => '700.00', 'variants' => 1, 'stock' => 0]);
$teeM = seedVariant($pdo, $tee, ['sku' => 'TEE-M', 'price' => '900.00', 'sale_price' => '800.00', 'stock' => 5, 'opts' => [['Size', 'M']]]);
$sv = svc($pdo, ['delivery_charge_default' => '60']);
$r = $sv->create(input([['product_id' => $shirt, 'quantity' => 2, 'price' => '1.00', 'unit_price' => '1', 'line_total' => '2'], ['product_id' => $tee, 'variant_id' => $teeM, 'quantity' => 1]], ['total' => '1', 'subtotal' => '1', 'delivery_charge' => '0']));
$o = $r['order'] ?? [];
check('order created', $r['ok'] === true, problemText($r));
check('order number starts at 1001', ($o['order_number'] ?? 0) === 1001);
check('subtotal = 2 x 500 + 800 (variant sale price) = 1800.00', ($o['subtotal'] ?? '') === '1800.00', $o['subtotal'] ?? '');
check('delivery 60.00 from settings, total 1860.00 (hand calculation)', ($o['delivery_charge'] ?? '') === '60.00' && ($o['total'] ?? '') === '1860.00');
check('tampered price, total and delivery in the input are ignored', ($o['items'][0]['unit_price'] ?? '') === '500.00' && ($o['items'][0]['line_total'] ?? '') === '1000.00');
check('item copies name, variant label, sku', ($o['items'][1]['name'] ?? '') === 'Tee' && ($o['items'][1]['variant_label'] ?? '') === 'Size: M' && ($o['items'][1]['sku'] ?? '') === 'TEE-M' && ($o['items'][0]['sku'] ?? '') === 'SH-1');
check('stock reserved (10 -> 8, variant 5 -> 4)', stockOf($pdo, $shirt) === 8 && stockOf($pdo, $tee, $teeM) === 4);
check('public token is 32 hex characters', preg_match('/^[a-f0-9]{32}$/', $o['public_token'] ?? '') === 1);
check('COD starts unpaid, status new, first timeline event "created"', ($o['payment_status'] ?? '') === 'unpaid' && ($o['order_status'] ?? '') === 'new' && ($o['events'][0]['type'] ?? '') === 'created');
check('notification status is pending after commit', ($o['notification_status'] ?? '') === 'pending');
$r2 = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]]));
check('next order number is 1002', ($r2['order']['order_number'] ?? 0) === 1002);

// product sale price and price override rules
$sale = seedProduct($pdo, ['name' => 'Sale item', 'price' => '300.00', 'sale_price' => '250.00', 'stock' => 3]);
check('product sale price is the unit price', (svc($pdo)->create(input([['product_id' => $sale, 'quantity' => 2]]))['order']['subtotal'] ?? '') === '500.00');
$badSale = seedProduct($pdo, ['name' => 'Bad sale', 'price' => '300.00', 'sale_price' => '350.00', 'stock' => 3]);
check('a sale price not below the price is ignored', (svc($pdo)->create(input([['product_id' => $badSale, 'quantity' => 1]]))['order']['subtotal'] ?? '') === '300.00');

// availability
$draft = seedProduct($pdo, ['status' => 'draft']);
$arch = seedProduct($pdo, ['status' => 'archived']);
$del = seedProduct($pdo, ['deleted_at' => '2026-01-01 00:00:00']);
$inactiveV = seedVariant($pdo, $tee, ['active' => 0]);
foreach (['draft' => $draft, 'archived' => $arch, 'deleted' => $del] as $label => $pid) {
    $x = $sv->create(input([['product_id' => $pid, 'quantity' => 1]]));
    check("$label product is rejected", $x['ok'] === false && ($x['problems'][0]['line'] ?? null) === 0);
}
check('inactive variant is rejected', $sv->create(input([['product_id' => $tee, 'variant_id' => $inactiveV, 'quantity' => 1]]))['ok'] === false);
check('variant product without a variant is rejected', $sv->create(input([['product_id' => $tee, 'quantity' => 1]]))['ok'] === false);
check('variant from another product is rejected', $sv->create(input([['product_id' => $shirt, 'variant_id' => $teeM, 'quantity' => 1]]))['ok'] === false);
check('unknown product is rejected', $sv->create(input([['product_id' => 99999, 'quantity' => 1]]))['ok'] === false);

// quantities and lines
foreach ([0, 21, '1.5', 1.5, -1, 'abc', null, true] as $q) {
    check('quantity ' . json_encode($q) . ' is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => $q]]))['ok'] === false);
}
check('quantity 20 is accepted (stock allowing)', svc($pdo)->create(input([['product_id' => seedProduct($pdo, ['stock' => 50]), 'quantity' => 20]]))['ok'] === true);
check('quantity "3" as a digit string is accepted', $sv->create(input([['product_id' => $shirt, 'quantity' => '3']]))['ok'] === true);
check('empty cart is rejected', $sv->create(input([]))['ok'] === false);
$many = array_fill(0, 31, ['product_id' => $shirt, 'quantity' => 1]);
check('31 lines are rejected', $sv->create(input($many))['ok'] === false);
check('same product twice is merged, and over 20 in total is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => 15], ['product_id' => $shirt, 'quantity' => 10]]))['ok'] === false);

// customer fields
foreach (['customer_name' => '', 'phone' => '12345', 'address_line' => '', 'area' => '', 'district' => '', 'email' => 'not-an-email', 'payment_method' => 'paypal'] as $f => $v) {
    $x = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], [$f => $v]));
    $named = array_column($x['problems'] ?? [], 'field');
    check("bad $f is rejected and named", $x['ok'] === false && in_array($f, $named, true), json_encode($named));
}

// payment rules
$st1 = stockOf($pdo, $shirt);
$m = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['payment_method' => 'bkash', 'payment_mode' => 'manual', 'payment_sender' => '+8801811122233', 'payment_reference' => 'AB12CD34EF']));
check('manual bKash: pending_verification, sender normalised, reference saved', ($m['order']['payment_status'] ?? '') === 'pending_verification' && ($m['order']['payment_sender'] ?? '') === '01811122233' && ($m['order']['payment_reference'] ?? '') === 'AB12CD34EF');
check('manual bKash without transaction ID is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['payment_method' => 'bkash', 'payment_mode' => 'manual', 'payment_sender' => '01811122233']))['ok'] === false);
check('manual bKash without sender number is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['payment_method' => 'nagad', 'payment_mode' => 'manual', 'payment_reference' => 'AB12CD34EF']))['ok'] === false);
$g = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['payment_method' => 'nagad', 'payment_mode' => 'gateway']));
check('gateway order is unpaid until the payment task confirms', ($g['order']['payment_status'] ?? '') === 'unpaid' && ($g['order']['payment_mode'] ?? '') === 'gateway');
check('COD with a gateway mode is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['payment_mode' => 'gateway']))['ok'] === false);
check('failed validation reserves nothing', stockOf($pdo, $shirt) === $st1 - 2);

// delivery settings, discount hook
$areas = json_encode([['key' => 'dhaka-city', 'label' => 'Dhaka City', 'charge' => '60'], ['key' => 'outside', 'label' => 'Outside Dhaka', 'charge' => '120.50']]);
$cfg = ['delivery_charge_default' => '100', 'delivery_free_over' => '2000', 'delivery_areas' => $areas];
$p1 = seedProduct($pdo, ['price' => '1000.00', 'stock' => 50]);
$a = svc($pdo, $cfg)->create(input([['product_id' => $p1, 'quantity' => 1]], ['area' => 'Outside Dhaka']));
check('delivery area charge matched by label (120.50)', ($a['order']['delivery_charge'] ?? '') === '120.50' && ($a['order']['total'] ?? '') === '1120.50');
$b = svc($pdo, $cfg)->create(input([['product_id' => $p1, 'quantity' => 1]], ['area' => 'dhaka-city']));
check('delivery area matched by key (60.00)', ($b['order']['delivery_charge'] ?? '') === '60.00');
$c = svc($pdo, $cfg)->create(input([['product_id' => $p1, 'quantity' => 1]], ['area' => 'Somewhere']));
check('unknown area uses the default charge (100.00)', ($c['order']['delivery_charge'] ?? '') === '100.00');
$d = svc($pdo, $cfg)->create(input([['product_id' => $p1, 'quantity' => 2]], ['area' => 'Outside Dhaka']));
check('free delivery when the subtotal reaches the free-over limit', ($d['order']['delivery_charge'] ?? '') === '0.00' && ($d['order']['total'] ?? '') === '2000.00');
$e = svc($pdo, ['delivery_areas' => 'not json'])->create(input([['product_id' => $p1, 'quantity' => 1]]));
check('broken settings fall back to delivery 0 and the order still works', ($e['order']['delivery_charge'] ?? '') === '0.00');
check('default discount hook does nothing', ($e['order']['discount_total'] ?? '') === '0.00');

Hooks::setDiscountResolver(fn(string $sub, string $phone, ?string $code) => ['amount' => '150.00', 'code' => $code, 'message' => 'Code applied']);
$h = svc($pdo)->create(input([['product_id' => $p1, 'quantity' => 1]], ['coupon_code' => 'EID150']));
check('discount hook: amount, code and message used, total = 1000 - 150', ($h['order']['discount_total'] ?? '') === '150.00' && ($h['order']['coupon_code'] ?? '') === 'EID150' && ($h['order']['total'] ?? '') === '850.00' && ($h['discount_message'] ?? '') === 'Code applied');
Hooks::setDiscountResolver(fn() => ['amount' => '99999', 'code' => 'BIG']);
$h = svc($pdo)->create(input([['product_id' => $p1, 'quantity' => 1]], ['coupon_code' => 'BIG']));
check('a discount larger than the subtotal is capped, total never below zero', ($h['order']['discount_total'] ?? '') === '1000.00' && ($h['order']['total'] ?? '') === '0.00');
Hooks::setDiscountResolver(function () { throw new RuntimeException('coupon module down'); });
$stBefore = stockOf($pdo, $p1);
$h = svc($pdo)->create(input([['product_id' => $p1, 'quantity' => 1]], ['coupon_code' => 'X']));
check('a failing discount hook with a coupon rejects the order, nothing reserved', $h['ok'] === false && stockOf($pdo, $p1) === $stBefore);
$h = svc($pdo)->create(input([['product_id' => $p1, 'quantity' => 1]]));
check('a failing discount hook without a coupon does not block the order', $h['ok'] === true && ($h['order']['discount_total'] ?? '') === '0.00');
Hooks::reset();

// ============================================================ 3. last unit, no partial data
echo "\n3. Stock: last unit and all-or-nothing\n";
$last = seedProduct($pdo, ['name' => 'Last One', 'stock' => 1]);
$other = seedProduct($pdo, ['name' => 'Other', 'stock' => 5]);
$o1 = $sv->create(input([['product_id' => $last, 'quantity' => 1]]));
$orders0 = count_($pdo, 'orders'); $items0 = count_($pdo, 'order_items'); $ev0 = count_($pdo, 'order_events'); $mv0 = count_($pdo, 'stock_movements');
$o2 = $sv->create(input([['product_id' => $last, 'quantity' => 1]], ['customer_name' => 'Second Buyer']));
check('first order for the last unit succeeds', $o1['ok'] === true && stockOf($pdo, $last) === 0);
check('second order fails with a clear message naming the item', $o2['ok'] === false && str_contains(problemText($o2), 'Last One') && str_contains(problemText($o2), 'out of stock'), problemText($o2));
check('failed order left no order, item, event or stock movement', count_($pdo, 'orders') === $orders0 && count_($pdo, 'order_items') === $items0 && count_($pdo, 'order_events') === $ev0 && count_($pdo, 'stock_movements') === $mv0);
$o3 = $sv->create(input([['product_id' => $other, 'quantity' => 2], ['product_id' => $last, 'quantity' => 1]]));
check('two lines, one short: whole order fails, names only the short line', $o3['ok'] === false && ($o3['problems'][0]['line'] ?? null) === 1 && count($o3['problems']) === 1, problemText($o3));
check('the line that could be reserved was rolled back (stock still 5)', stockOf($pdo, $other) === 5);
$two = seedProduct($pdo, ['name' => 'Pair', 'stock' => 2]);
check('asking for more than is left says how many are left', str_contains(problemText($sv->create(input([['product_id' => $two, 'quantity' => 3]]))), 'Only 2 left'));
$bo = seedProduct($pdo, ['name' => 'Backorder', 'stock' => 1, 'backorder' => 1]);
$bor = $sv->create(input([['product_id' => $bo, 'quantity' => 3]]));
check('backorder product may go below zero', $bor['ok'] === true && stockOf($pdo, $bo) === -2, problemText($bor) . ' stock=' . stockOf($pdo, $bo));
$nt = seedProduct($pdo, ['name' => 'Untracked', 'stock' => 0, 'track_stock' => 0]);
$mvN = count_($pdo, 'stock_movements');
check('product that does not track stock can be ordered, no movement written', $sv->create(input([['product_id' => $nt, 'quantity' => 4]]))['ok'] === true && count_($pdo, 'stock_movements') === $mvN);
$vlast = seedProduct($pdo, ['name' => 'VarLast', 'variants' => 1, 'price' => '100.00']);
$vv = seedVariant($pdo, $vlast, ['stock' => 1, 'opts' => [['Colour', 'Red']]]);
check('variant: last unit goes to the first buyer only', $sv->create(input([['product_id' => $vlast, 'variant_id' => $vv, 'quantity' => 1]]))['ok'] === true
    && $sv->create(input([['product_id' => $vlast, 'variant_id' => $vv, 'quantity' => 1]]))['ok'] === false && stockOf($pdo, $vlast, $vv) === 0);
$mvs = $pdo->query("SELECT reason, quantity_change FROM stock_movements WHERE product_id = $last")->fetchAll();
check('the reserve wrote a stock movement with reason "order" and the order id', $mvs === [['reason' => 'order', 'quantity_change' => -1]]
    && (int) $pdo->query("SELECT order_id FROM stock_movements WHERE product_id = $last")->fetchColumn() === ($o1['order']['id'] ?? -1));

// real race: two PHP processes, one file database, started together
$dbFile = sys_get_temp_dir() . '/orders-race-' . bin2hex(random_bytes(4)) . '.sqlite';
$rp = newDb('sqlite:' . $dbFile);
$racePid = seedProduct($rp, ['name' => 'Race item', 'stock' => 1]);
$go = $dbFile . '.go';
$procs = [];
for ($i = 1; $i <= 2; $i++) {
    $cmd = [PHP_BINARY, __DIR__ . '/support/race_worker.php', $dbFile, (string) $racePid, "Racer $i", $go];
    $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
usleep(400000);
touch($go);
$results = [];
foreach ($procs as $i => $proc) {
    $results[$i] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
    proc_close($proc);
}
$won = count(array_filter($results, fn($x) => str_starts_with($x, 'OK')));
$lost = count(array_filter($results, fn($x) => str_starts_with($x, 'SHORT')));
check('race: two processes buy the last item at the same moment, exactly one wins', $won === 1 && $lost === 1, json_encode($results));
check('race: stock is 0 (not negative), one order, one movement', stockOf($rp, $racePid) === 0 && count_($rp, 'orders') === 1 && count_($rp, 'stock_movements') === 1);
foreach ([$dbFile, $go] as $f) { @unlink($f); }

// ============================================================ 4. idempotency
echo "\n4. Idempotency\n";
$k = bin2hex(random_bytes(8));
$cnt0 = count_($pdo, 'orders'); $stk0 = stockOf($pdo, $shirt);
$i1 = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['idempotency_key' => $k]));
$i2 = $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['idempotency_key' => $k]));
check('same key twice gives one order', $i1['ok'] && $i2['ok'] && $i1['order']['id'] === $i2['order']['id'] && $i2['duplicate'] === true && $i1['duplicate'] === false && count_($pdo, 'orders') === $cnt0 + 1);
check('and takes stock once', stockOf($pdo, $shirt) === $stk0 - 1);
check('a different key makes a new order', $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['idempotency_key' => $k . 'z']))['duplicate'] === false);
check('a badly formed key is rejected', $sv->create(input([['product_id' => $shirt, 'quantity' => 1]], ['idempotency_key' => 'short']))['ok'] === false);
// the unique index is the last line of defence when two requests slip past the first lookup
$pdo->prepare("UPDATE orders SET idempotency_key = ? WHERE id = ?")->execute(['reserved-key-123', $i1['order']['id']]);
$stubRepo = new class($pdo) extends OrderRepository { public int $calls = 0; public function rowByIdempotencyKey(string $key): ?array { return $this->calls++ === 0 ? null : parent::rowByIdempotencyKey($key); } };
$racy = new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(fn() => null));
(function () use ($stubRepo) { $this->repo = $stubRepo; })->call($racy);
$stk1 = stockOf($pdo, $shirt);
$rr = $racy->create(input([['product_id' => $shirt, 'quantity' => 1]], ['idempotency_key' => 'reserved-key-123']));
check('unique-index collision after the first lookup still returns the first order and gives the stock back', $rr['ok'] && $rr['duplicate'] && $rr['order']['id'] === $i1['order']['id'] && stockOf($pdo, $shirt) === $stk1);

// ============================================================ 5. status flow
echo "\n5. Status flow\n";
$allowed = ['new>confirmed', 'new>cancelled', 'confirmed>packed', 'confirmed>cancelled', 'packed>shipped', 'packed>cancelled', 'shipped>delivered', 'shipped>cancelled'];
$bad = [];
foreach (StatusFlow::ALL as $from) {
    foreach (StatusFlow::ALL as $to) {
        if (StatusFlow::canMove($from, $to) !== in_array("$from>$to", $allowed, true)) { $bad[] = "$from>$to"; }
    }
}
check('StatusFlow allows exactly the 8 moves in the task and refuses the other 28', $bad === [], implode(',', $bad));
check('delivered and cancelled are final', StatusFlow::isFinal('delivered') && StatusFlow::isFinal('cancelled') && !StatusFlow::isFinal('new'));

$act = new OrderActions($pdo, new DbStock($pdo));
$fresh = fn(array $over = []) => svc($pdo)->create(input([['product_id' => seedProduct($pdo, ['stock' => 5, 'price' => '200.00']), 'quantity' => 2]], $over))['order'];
$walk = $fresh();
foreach (['confirmed', 'packed', 'shipped', 'delivered'] as $s) {
    $walk = $act->changeStatus($walk['id'], $s, null, false, null);
}
check('walk new > confirmed > packed > shipped > delivered works', $walk['order_status'] === 'delivered' && $walk['next_statuses'] === []);
check('every step is on the timeline (created + 4 status events)', count($walk['events']) === 5);
foreach (['new', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'] as $from) {
    $ord = $fresh();
    $path = ['new' => [], 'confirmed' => ['confirmed'], 'packed' => ['confirmed', 'packed'], 'shipped' => ['confirmed', 'packed', 'shipped'], 'delivered' => ['confirmed', 'packed', 'shipped', 'delivered'], 'cancelled' => ['cancelled']][$from];
    foreach ($path as $s) { $ord = $act->changeStatus($ord['id'], $s, 'ok', false, null); }
    $refused = 0;
    foreach (StatusFlow::ALL as $to) {
        if (in_array("$from>$to", $allowed, true)) { continue; }
        $refused += throwsOrder(fn() => $act->changeStatus($ord['id'], $to, 'x', false, null), 'invalid_transition') ? 1 : 0;
    }
    $expectRefused = count(StatusFlow::ALL) - count(StatusFlow::next($from));
    check("from $from: all $expectRefused other moves are refused", $refused === $expectRefused, "$refused");
}
check('unknown status is a validation error', throwsOrder(fn() => $act->changeStatus($fresh()['id'], 'teleported', null, false, null), 'validation_failed'));
check('unknown order is 404', throwsOrder(fn() => $act->changeStatus(999999, 'confirmed', null, false, null), 'not_found'));

// cancel returns stock exactly once
$cp = seedProduct($pdo, ['name' => 'Cancel me', 'stock' => 5, 'price' => '100.00']);
$cv = seedProduct($pdo, ['name' => 'Cancel var', 'variants' => 1]);
$cvv = seedVariant($pdo, $cv, ['stock' => 4, 'price' => '50.00']);
$co = svc($pdo)->create(input([['product_id' => $cp, 'quantity' => 3], ['product_id' => $cv, 'variant_id' => $cvv, 'quantity' => 2]]))['order'];
check('stock taken (5 > 2, 4 > 2)', stockOf($pdo, $cp) === 2 && stockOf($pdo, $cv, $cvv) === 2);
$admin = (function () use ($pdo) { $n = gmdate('Y-m-d H:i:s'); $pdo->prepare("INSERT INTO admin_users (name, email, password_hash, role, created_at, updated_at) VALUES ('Staff One','s1@example.test','x','staff',?,?)")->execute([$n, $n]); return (int) $pdo->lastInsertId(); })();
$c1 = $act->changeStatus($co['id'], 'cancelled', 'Customer called', false, $admin);
check('cancel gives the stock back (5 and 4)', stockOf($pdo, $cp) === 5 && stockOf($pdo, $cv, $cvv) === 4 && $c1['order_status'] === 'cancelled');
check('cancel wrote movements with reason "cancel" for the order', (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE reason = 'cancel' AND order_id = {$co['id']}")->fetchColumn() === 2);
check('timeline shows who did it and a stock event', ($c1['events'][1]['admin_name'] ?? '') === 'Staff One' && in_array('stock', array_column($c1['events'], 'type'), true));
check('second cancel is refused', throwsOrder(fn() => $act->changeStatus($co['id'], 'cancelled', 'again', false, $admin), 'invalid_transition'));
check('stock is still 5 and 4 after the repeated cancel (returned exactly once)', stockOf($pdo, $cp) === 5 && stockOf($pdo, $cv, $cvv) === 4);
check('nothing is held for the order any more', (new DbStock($pdo))->heldForOrder($co['id']) === []);
// a stale second cancel that slipped past the status check (two clicks at once) still cannot double-return
$stale = $pdo->prepare("UPDATE orders SET order_status = 'new' WHERE id = ?");
$stale->execute([$co['id']]);
$act->changeStatus($co['id'], 'cancelled', 'forced replay', false, null);
check('even a replayed cancel cannot return stock twice (movement sum guards it)', stockOf($pdo, $cp) === 5 && stockOf($pdo, $cv, $cvv) === 4);

$sh = $fresh();
foreach (['confirmed', 'packed', 'shipped'] as $s) { $sh = $act->changeStatus($sh['id'], $s, null, false, null); }
check('cancelling a shipped order needs a note', throwsOrder(fn() => $act->changeStatus($sh['id'], 'cancelled', '  ', false, null), 'validation_failed'));
check('cancelling a shipped order with a note works', $act->changeStatus($sh['id'], 'cancelled', 'Lost in transit', false, null)['order_status'] === 'cancelled');

// COD paid on delivered only when confirmed
$cod1 = $fresh(); foreach (['confirmed', 'packed', 'shipped'] as $s) { $cod1 = $act->changeStatus($cod1['id'], $s, null, false, null); }
$d1 = $act->changeStatus($cod1['id'], 'delivered', null, false, null);
check('COD delivered without the confirm flag stays unpaid', $d1['payment_status'] === 'unpaid');
$cod2 = $fresh(); foreach (['confirmed', 'packed', 'shipped'] as $s) { $cod2 = $act->changeStatus($cod2['id'], $s, null, false, null); }
$d2 = $act->changeStatus($cod2['id'], 'delivered', null, true, $admin);
check('COD delivered with the confirm flag becomes paid and is on the timeline', $d2['payment_status'] === 'paid' && in_array('payment', array_column($d2['events'], 'type'), true));
$bk = $fresh(['payment_method' => 'bkash', 'payment_mode' => 'manual', 'payment_sender' => '01811122233', 'payment_reference' => 'TX99887766']);
foreach (['confirmed', 'packed', 'shipped'] as $s) { $bk = $act->changeStatus($bk['id'], $s, null, false, null); }
check('the confirm flag does nothing for a bKash order', $act->changeStatus($bk['id'], 'delivered', null, true, null)['payment_status'] === 'pending_verification');

// listeners
echo "\n6. Hooks and listeners\n";
Hooks::listen('created', function (array $o) { throw new RuntimeException('telegram is down'); });
$seen = [];
Hooks::listen('created', function (array $o) use (&$seen) { $seen[] = $o['order_number']; });
$cnt = count_($pdo, 'orders');
$lr = $sv->create(input([['product_id' => seedProduct($pdo, ['stock' => 20]), 'quantity' => 1]]));
check('a throwing order-created listener does not stop the order being saved', $lr['ok'] === true && count_($pdo, 'orders') === $cnt + 1, problemText($lr));
check('the next listener still ran', $seen === [$lr['order']['order_number']]);
check('the saved order is readable and notification status is pending', ($pdo->query("SELECT notification_status FROM orders WHERE id = {$lr['order']['id']}")->fetchColumn()) === 'pending');
$logs = (string) @file_get_contents(glob(sys_get_temp_dir() . '/orders-test-logs-*/app-*.log')[0] ?? '/dev/null');
check('the listener failure was logged', str_contains($logs, 'Order event listener failed'));
$sc = [];
Hooks::listen('status_changed', function (array $o, string $f, string $t) use (&$sc) { $sc[] = "$f>$t"; });
$act->changeStatus($lr['order']['id'], 'confirmed', null, false, null);
check('status_changed listeners receive from and to', $sc === ['new>confirmed']);
Hooks::listen('status_changed', function () { throw new RuntimeException('boom'); });
check('a throwing status listener does not undo the status change', $act->changeStatus($lr['order']['id'], 'packed', null, false, null)['order_status'] === 'packed');
check('unknown event name is refused', (function () { try { Hooks::listen('nope', fn() => null); } catch (InvalidArgumentException) { return true; } return false; })());
Hooks::reset();

// phones
echo "\n7. Phone numbers\n";
foreach (['01712345678' => '01712345678', '8801712345678' => '01712345678', '+8801712345678' => '01712345678', '+880 1712-345 678' => '01712345678', '০১৭১২৩৪৫৬৭৮' => '01712345678'] as $in => $out) {
    check("accepts $in", Phone::normalize((string) $in) === $out);
}
foreach (['1712345678', '0171234567', '017123456789', '+8801712', '02-1234567', '+8811712345678', 'abc', '', '8701712345678'] as $in) {
    check('rejects ' . json_encode($in), Phone::normalize($in) === null);
}
$stored = $sv->create(input([['product_id' => $p1, 'quantity' => 1]], ['phone' => '+8801912345678']));
check('+880 form is stored as 01XXXXXXXXX', ($stored['order']['phone'] ?? '') === '01912345678');

// payment edits, details edits, notes
echo "\n8. Admin actions\n";
$po = $fresh(['payment_method' => 'bkash', 'payment_mode' => 'manual', 'payment_sender' => '01811122233', 'payment_reference' => 'TX12345678']);
check('payment change without a note is refused', throwsOrder(fn() => $act->updatePayment($po['id'], 'paid', null, '', $admin), 'validation_failed'));
check('bad payment status is refused', throwsOrder(fn() => $act->updatePayment($po['id'], 'refunded', null, 'x', $admin), 'validation_failed'));
$pp = $act->updatePayment($po['id'], 'paid', 'TX-777.AA', 'Checked bKash app', $admin);
check('mark paid with reference and note works, event written', $pp['payment_status'] === 'paid' && $pp['payment_reference'] === 'TX-777.AA' && end($pp['events'])['type'] === 'payment' && end($pp['events'])['note'] === 'Checked bKash app');
check('setting the same payment status again is refused (no silent no-op)', throwsOrder(fn() => $act->updatePayment($po['id'], 'paid', null, 'again', $admin), 'validation_failed'));
$gw = $fresh(['payment_method' => 'bkash', 'payment_mode' => 'gateway']);
$pdo->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$gw['id']]);
check('gateway-confirmed payment cannot be edited', throwsOrder(fn() => $act->updatePayment($gw['id'], 'failed', null, 'try', $admin), 'payment_locked'));
$gw2 = $fresh(['payment_method' => 'bkash', 'payment_mode' => 'gateway']);
check('an unconfirmed gateway order can still be marked failed by hand', $act->updatePayment($gw2['id'], 'failed', null, 'Gateway reported failure', $admin)['payment_status'] === 'failed');

$ed = $fresh();
$e1 = $act->editDetails($ed['id'], ['customer_name' => 'New Name', 'phone' => '+8801511122233', 'total' => '1', 'order_status' => 'delivered'], $admin);
check('edit changes name and normalises phone, ignores money and status fields', $e1['customer_name'] === 'New Name' && $e1['phone'] === '01511122233' && $e1['total'] === $ed['total'] && $e1['order_status'] === 'new');
check('edit wrote an "edit" event listing what changed', end($e1['events'])['type'] === 'edit' && str_contains((string) end($e1['events'])['note'], 'customer_name'));
check('bad phone in edit is a field error', (function () use ($act, $ed) { try { $act->editDetails($ed['id'], ['phone' => '123'], null); } catch (OrderException $e) { return isset($e->fields['phone']); } return false; })());
$evN = count($e1['events']);
check('an edit that changes nothing writes no event', count($act->editDetails($ed['id'], ['customer_name' => 'New Name'], null)['events']) === $evN);
$shipped = $fresh(); foreach (['confirmed', 'packed', 'shipped'] as $s) { $shipped = $act->changeStatus($shipped['id'], $s, null, false, null); }
check('edit after shipping is refused', throwsOrder(fn() => $act->editDetails($shipped['id'], ['area' => 'Elsewhere'], null), 'not_editable'));
$nn = $act->setNote($ed['id'], 'Call before delivery', $admin);
check('internal note saved and on the timeline', $nn['admin_note'] === 'Call before delivery' && end($nn['events'])['type'] === 'note');

// list, search, counts, slip
echo "\n9. List, search, counts, slip\n";
$repo = new OrderRepository($pdo);
$listAll = $repo->list(OrderRepository::filters([]), 1, 5);
check('list answer has items, pagination and status_counts', isset($listAll['items'], $listAll['pagination']['total_pages'], $listAll['status_counts']['all']) && count($listAll['items']) === 5);
check('newest first', $listAll['items'][0]['id'] > $listAll['items'][1]['id']);
check('status counts add up to all', array_sum(array_diff_key($listAll['status_counts'], ['all' => 1])) === $listAll['status_counts']['all']);
$tabs = $repo->list(OrderRepository::filters(['status' => 'cancelled']), 1, 100);
check('status filter returns only that status, counts still show every tab', count($tabs['items']) === $tabs['status_counts']['cancelled'] && $tabs['status_counts']['new'] > 0);
check('search by order number (with #)', ($repo->list(OrderRepository::filters(['q' => '#1001']), 1, 20)['items'][0]['order_number'] ?? 0) === 1001);
$uniq = $fresh(['customer_name' => 'Zubayer Unique', 'phone' => '01399887766']);
check('search by name', ($repo->list(OrderRepository::filters(['q' => 'zubayer']), 1, 20)['items'][0]['id'] ?? 0) === $uniq['id']);
check('search by phone in +880 form', ($repo->list(OrderRepository::filters(['q' => '+8801399887766']), 1, 20)['items'][0]['id'] ?? 0) === $uniq['id']);
check('search by part of a phone', ($repo->list(OrderRepository::filters(['q' => '9988']), 1, 20)['pagination']['total'] ?? 0) === 1);
check('"%" in search is not a wildcard', $repo->list(OrderRepository::filters(['q' => '%']), 1, 20)['pagination']['total'] === 0);
check('"_" in search is not a wildcard', $repo->list(OrderRepository::filters(['q' => 'Zubayer_Unique']), 1, 20)['pagination']['total'] === 0);
check('payment status filter', $repo->list(OrderRepository::filters(['payment_status' => 'pending_verification']), 1, 100)['pagination']['total'] >= 1);
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d');
check('date range of today finds today\'s orders', $repo->list(OrderRepository::filters(['from' => $today, 'to' => $today]), 1, 1)['pagination']['total'] === count_($pdo, 'orders'));
check('a past date range finds none', $repo->list(OrderRepository::filters(['from' => '2020-01-01', 'to' => '2020-01-31']), 1, 1)['pagination']['total'] === 0);
$pdo->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute(['2026-03-10 18:30:00', $uniq['id']]); // 00:30 on 11 March in Dhaka
check('date filter uses Dhaka days (18:30 UTC on the 10th is the 11th in Dhaka)', $repo->list(OrderRepository::filters(['from' => '2026-03-11', 'to' => '2026-03-11', 'q' => 'zubayer']), 1, 1)['pagination']['total'] === 1
    && $repo->list(OrderRepository::filters(['from' => '2026-03-10', 'to' => '2026-03-10', 'q' => 'zubayer']), 1, 1)['pagination']['total'] === 0);
check('bad filter values give a validation error with field names', (function () { try { OrderRepository::filters(['status' => 'x', 'from' => '2026-13-45']); } catch (OrderException $e) { return isset($e->fields['status'], $e->fields['from']); } return false; })());

$slip = $repo->slip($uniq['id'], 'Test Shop');
check('slip: shop, number, items, address, amount to collect = total for unpaid COD', $slip['shop_name'] === 'Test Shop' && $slip['order_number'] === $uniq['order_number'] && count($slip['items']) === 1
    && str_contains($slip['address'], 'Dhanmondi') && $slip['amount_to_collect'] === $uniq['total'] && $slip['date'] === '11 Mar 2026, 12:30 AM', $slip['date']);
check('slip: nothing to collect for a paid order', $repo->slip($d2['id'], 'S')['amount_to_collect'] === '0.00');
check('slip: nothing to collect for bKash', $repo->slip($bk['id'], 'S')['amount_to_collect'] === '0.00');
check('settings default shop name', (new OrderSettings(fn() => null))->shopName() === 'Shop');

// ============================================================ CSV
echo "\n10. CSV export\n";
$evil = ['=HYPERLINK("http://x","y")', '+1+1', '-2+3', '@SUM(A1)', 'Normal, "quoted" Name'];
foreach ($evil as $n) { svc($pdo)->create(input([['product_id' => $p1, 'quantity' => 1]], ['customer_name' => $n, 'customer_note' => $n === '=HYPERLINK("http://x","y")' ? '=1+1' : null])); }
$buf = '';
$sent = (new CsvExport($pdo))->stream(OrderRepository::filters(['q' => 'SUM']), function (string $c) use (&$buf) { $buf .= $c; });
$rows = array_map('str_getcsv', array_filter(explode("\r\n", substr($buf, 3))));
check('CSV starts with a UTF-8 BOM and the header row', str_starts_with($buf, "\xEF\xBB\xBF") && $rows[0][0] === 'Order number' && $rows[0][2] === 'Customer');
check('name starting with @ gets a leading apostrophe', $sent === 1 && $rows[1][2] === "'@SUM(A1)", json_encode($rows[1] ?? null));
$buf = '';
(new CsvExport($pdo))->stream(OrderRepository::filters([]), function (string $c) use (&$buf) { $buf .= $c; });
$cells = [];
foreach (array_filter(explode("\r\n", substr($buf, 3))) as $line) { $cells[] = str_getcsv($line)[2] ?? ''; }
check('name starting with = is exported as \'=...', in_array("'=HYPERLINK(\"http://x\",\"y\")", $cells, true));
check('names starting with + - @ and tab are all neutralised', in_array("'+1+1", $cells, true) && in_array("'-2+3", $cells, true) && in_array("'@SUM(A1)", $cells, true) && CsvExport::safeCell("\tcmd") === "'\tcmd" && CsvExport::safeCell("\rcmd") === "'\rcmd");
check('no exported customer cell begins with = + - @', count(array_filter($cells, fn($c) => $c !== 'Customer' && $c !== '' && strpbrk($c[0], '=+-@') !== false)) === 0);
check('a normal name with comma and quotes round-trips', in_array('Normal, "quoted" Name', $cells, true));
check('the customer note is neutralised too', str_contains($buf, '"\'=1+1"'));
check('phone and date columns are plain (phone has no leading +)', preg_match('/"01712345678"/', $buf) === 1);
check('CSV safeCell leaves numbers alone', CsvExport::safeCell('1200.00') === '1200.00' && CsvExport::safeCell(null) === '' && CsvExport::safeCell('=A1') === "'=A1");
// limit and chunking
$n = count_($pdo, 'orders');
$buf = ''; $got = (new CsvExport($pdo, 7, 3))->stream(OrderRepository::filters([]), function (string $c) use (&$buf) { $buf .= $c; });
check('row limit is respected across chunks (limit 7, chunk 3)', $got === 7 && count(array_filter(explode("\r\n", $buf))) === 8);
$buf = ''; $got = (new CsvExport($pdo, 100000, 50))->stream(OrderRepository::filters([]), function (string $c) use (&$buf) { $buf .= $c; });
check("chunked read returns every order exactly once ($n)", $got === $n);
$ids = []; foreach (array_slice(array_filter(explode("\r\n", substr($buf, 3))), 1) as $l) { $ids[] = str_getcsv($l)[0]; }
check('no duplicate rows across chunk boundaries', count($ids) === count(array_unique($ids)));
check('export count honours the filter', (new CsvExport($pdo))->count(OrderRepository::filters(['status' => 'cancelled'])) === $repo->statusCounts(OrderRepository::filters([]))['cancelled']);
$mem0 = memory_get_usage();
for ($i = 0; $i < 600; $i++) { $pdo->exec("INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, payment_method, order_status, created_at, updated_at) VALUES (" . (5000 + $i) . ", 'tok$i', 'Bulk $i', '01700000000', 'a', 'b', 'c', 'cod', 'new', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"); }
$bytes = 0; $peak0 = memory_get_peak_usage();
(new CsvExport($pdo, 5000, 100))->stream(OrderRepository::filters([]), function (string $c) use (&$bytes) { $bytes += strlen($c); });
check('streaming does not hold the whole file in memory', memory_get_peak_usage() - $peak0 < max(2_000_000, $bytes), 'extra ' . (memory_get_peak_usage() - $peak0) . ' of ' . $bytes);

// guard pipeline (foundation F1)
echo "\n10b. Order guards (flag / block)\n";
$guardProduct = seedProduct($pdo, ['name' => 'Guard Item', 'price' => '100.00', 'stock' => 20]);
$gsvc = svc($pdo);
OrderGuards::reset();
$r = $gsvc->create(input([['product_id' => $guardProduct, 'quantity' => 1]], ['idempotency_key' => 'guard-none']));
check('guards: no guards registered, the order is saved with no flags', $r['ok'] === true && ($r['order']['guard_flags'] ?? null) === [], problemText($r));

OrderGuards::reset();
$phoneGuard = fn (array $clean, array $lines, PDO $pdo) => ['action' => 'flag', 'reason' => 'high risk phone', 'points' => 7];
OrderGuards::register('high-risk-phone', $phoneGuard);
OrderGuards::register('high-risk-phone', $phoneGuard); // same name again replaces, it does not double up
$r = $gsvc->create(input([['product_id' => $guardProduct, 'quantity' => 1]], ['idempotency_key' => 'guard-flag']));
$flags = $r['order']['guard_flags'] ?? [];
check('guards: a flag is saved with the order (reason and points)', $r['ok'] === true && count($flags) === 1
    && $flags[0]['reason'] === 'high risk phone' && $flags[0]['points'] === 7, problemText($r) . ' ' . json_encode($flags));

OrderGuards::reset();
OrderGuards::register('blocker', fn (array $clean, array $lines, PDO $pdo) => ['action' => 'block', 'message' => 'We could not accept this order.']);
$ordersBefore = count_($pdo, 'orders');
$r = $gsvc->create(input([['product_id' => $guardProduct, 'quantity' => 1]], ['idempotency_key' => 'guard-block']));
check('guards: a block refuses the order with a customer-safe message', $r['ok'] === false && str_contains(problemText($r), 'We could not accept this order.'), problemText($r));
check('guards: a blocked order is not saved', count_($pdo, 'orders') === $ordersBefore);
OrderGuards::reset();

// source and device facts (foundation F2)
echo "\n10c. Order source and device facts\n";
$sourceProduct = seedProduct($pdo, ['name' => 'Source Item', 'price' => '100.00', 'stock' => 20]);
$srcSvc = svc($pdo);
$r = $srcSvc->create(input([['product_id' => $sourceProduct, 'quantity' => 1]], ['idempotency_key' => 'source-default']));
$o = $r['order'] ?? [];
check('source: an order with no tracking facts is a plain storefront order', $r['ok'] === true
    && $o['source']['channel'] === 'storefront' && $o['source']['utm_source'] === null && $o['source']['referrer'] === null
    && $o['user_agent'] === null && $o['device'] === 'unknown' && $o['ip_hash'] === null, problemText($r) . ' ' . json_encode($o['source'] ?? null));

$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
$r = $srcSvc->create(input([['product_id' => $sourceProduct, 'quantity' => 1]], [
    'idempotency_key' => 'source-landing', 'ip' => '203.0.113.9', 'user_agent' => $iphone,
    'source' => ['channel' => 'landing', 'utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'eid-2026', 'referrer' => 'https://example.com/ads'],
]));
$o = $r['order'] ?? [];
check('source: channel, campaign and referrer are saved with the order', $r['ok'] === true
    && $o['source'] === ['channel' => 'landing', 'utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'eid-2026', 'referrer' => 'https://example.com/ads'], json_encode($o['source'] ?? null));
check('source: the user agent is saved and read back as a phone', $o['user_agent'] === $iphone && $o['device'] === 'phone', (string) $o['device']);
check('source: ip_hash is a 64-character HMAC, not the address', strlen((string) $o['ip_hash']) === 64
    && preg_match('/^[a-f0-9]{64}$/', (string) $o['ip_hash']) === 1 && !str_contains((string) $o['ip_hash'], '203.0.113.9'));

$r2 = $srcSvc->create(input([['product_id' => $sourceProduct, 'quantity' => 1]], ['idempotency_key' => 'source-same-ip', 'ip' => '203.0.113.9']));
check('source: one address always hashes to the same value', ($r2['order']['ip_hash'] ?? 'x') === $o['ip_hash']);

$r = $srcSvc->create(input([['product_id' => $sourceProduct, 'quantity' => 1]], [
    'idempotency_key' => 'source-unknown',
    'source' => ['channel' => 'affiliate', 'utm_source' => str_repeat('a', 150), 'referrer' => 'javascript:alert(1)'],
]));
$src = $r['order']['source'] ?? [];
check('source: an unknown channel falls back to storefront and bad values are dropped', ($src['channel'] ?? null) === 'storefront'
    && array_key_exists('referrer', $src) && $src['referrer'] === null && mb_strlen((string) ($src['utm_source'] ?? '')) === 100, json_encode($src));

check('source: devices are read from the user agent, bots included', OrderSource::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64)') === 'desktop'
    && OrderSource::device('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)') === 'tablet'
    && OrderSource::device('Googlebot/2.1 (+http://www.google.com/bot.html)') === 'bot'
    && OrderSource::device('') === 'unknown');

// hooks cannot be reached from outside; routes
echo "\n11. Route protection (registry)\n";
$router = new \App\Http\Router();
foreach (glob(dirname(__DIR__) . '/app/routes/*.php') as $file) { $reg = require $file; if (is_callable($reg)) { $reg($router); } }
$mine = array_values(array_filter(\App\Auth\Guard::registry(), fn($r) => str_starts_with($r['pattern'], '/api/v1/admin/orders') && !str_contains($r['pattern'], '/payment/') && !str_contains($r['pattern'], '/payments'))); // task 10's payment routes have their own test (payments_test.php)
check('9 order routes registered (8 from task 05, retry-notification from task 08)', count($mine) === 9, (string) count($mine));
$allProtected = true; $csrfOk = true; $permOk = true;
foreach ($mine as $r) {
    $allProtected = $allProtected && $r['public'] === false;
    $permOk = $permOk && $r['permission'] === 'orders.manage';
    if (in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) { $csrfOk = $csrfOk && $r['csrf'] === true; }
}
check('every order route needs login', $allProtected);
check('every order route needs orders.manage', $permOk);
check('every write route needs the CSRF header', $csrfOk);
check('staff and owner both hold orders.manage', \App\Auth\Guard::roleAllowed('staff', 'orders.manage') && \App\Auth\Guard::roleAllowed('owner', 'orders.manage'));
check('there is no DELETE route for orders', count(array_filter($mine, fn($r) => $r['method'] === 'DELETE')) === 0);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

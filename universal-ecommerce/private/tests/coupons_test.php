<?php
declare(strict_types=1);

// Run: php private/tests/coupons_test.php   (no web server, no MySQL: SQLite; real migration files through the test translator)
// Task 06 Part A: coupon rules, hook wiring, atomic redemption, release, customers, admin services.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Core\{App, Logger};
use App\Coupons\{CouponRules, Coupons, Preview, Redemption, Wiring};
use App\Customers\Customers;
use App\Http\ApiException;
use App\Orders\{DbCatalog, DbStock, Hooks, OrderActions, OrderService, OrderSettings};

date_default_timezone_set('UTC');
Logger::configure(sys_get_temp_dir() . '/coupons-test-logs-' . bin2hex(random_bytes(3)));
$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}
function api(callable $fn): ?ApiException
{
    try { $fn(); } catch (ApiException $e) { return $e; }
    return null;
}
$mig = dirname(__DIR__) . '/migrations/';
function base(string $dsn = 'sqlite::memory:', bool $withCoupons = true): PDO
{
    global $mig;
    $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 15000');
    $files = ['0200_create_admin_users.sql', '0400_create_categories.sql', '0401_create_products.sql', '0402_create_product_options.sql', '0403_create_product_option_values.sql', '0404_create_product_images.sql', '0405_create_product_variants.sql', '0406_create_variant_option_values.sql', '0407_create_stock_movements.sql', '0500_create_orders.sql', '0501_create_order_items.sql', '0502_create_order_events.sql', '0503_create_order_flags.sql', '0504_add_orders_source_facts.sql', '1501_add_cost_fields.sql'];
    if ($withCoupons) {
        array_push($files, '0600_create_coupons.sql', '0601_create_coupon_redemptions.sql', '0602_create_customers.sql', '0603_backfill_customers_from_orders.sql', '0604_add_orders_customer_foreign_key.sql');
    }
    MysqlToSqlite::apply($pdo, array_map(fn($f) => $mig . $f, $files));
    return $pdo;
}
function product(PDO $pdo, string $price = '1000.00', int $stock = 50): int
{
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO products (name, slug, price, status, track_stock, stock_quantity, created_at, updated_at) VALUES ('Shirt', ?, ?, 'published', 1, ?, ?, ?)")->execute(['shirt-' . bin2hex(random_bytes(4)), $price, $stock, $now, $now]);
    return (int) $pdo->lastInsertId();
}
function coupon(PDO $pdo, array $o = []): int
{
    $now = gmdate('Y-m-d H:i:s');
    $o += ['code' => 'SAVE10', 'type' => 'percent', 'value' => '10.00', 'min' => null, 'max' => null, 'limit' => null, 'per' => null, 'used' => 0, 'starts' => null, 'ends' => null, 'active' => 1];
    $pdo->prepare('INSERT INTO coupons (code, discount_type, discount_value, min_subtotal, max_discount, usage_limit, per_customer_limit, used_count, starts_at, ends_at, is_active, description, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$o['code'], $o['type'], $o['value'], $o['min'], $o['max'], $o['limit'], $o['per'], $o['used'], $o['starts'], $o['ends'], $o['active'], '', $now, $now]);
    return (int) $pdo->lastInsertId();
}
function svc(PDO $pdo): OrderService
{
    return new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(fn(string $k) => $k === 'delivery_charge_default' ? '60' : null));
}
function order(OrderService $s, int $pid, array $o = [], int $qty = 1): array
{
    return $s->create($o + ['lines' => [['product_id' => $pid, 'quantity' => $qty]], 'customer_name' => 'Rahim', 'phone' => '01712345678',
        'address_line' => 'Road 1', 'area' => 'Mirpur', 'district' => 'Dhaka', 'payment_method' => 'cod', 'payment_mode' => 'none']);
}
function n(PDO $pdo, string $sql): int { return (int) $pdo->query($sql)->fetchColumn(); }
function used(PDO $pdo, string $code): int { return n($pdo, "SELECT used_count FROM coupons WHERE code = '$code'"); }
$future = gmdate('Y-m-d H:i:s', time() + 86400);
$past = gmdate('Y-m-d H:i:s', time() - 86400);

// =========================================================== 1. migrations
echo "\n1. Migrations\n";
$files = array_map('basename', glob($mig . '06*.sql'));
check('five files in 0600-0699', $files === ['0600_create_coupons.sql', '0601_create_coupon_redemptions.sql', '0602_create_customers.sql', '0603_backfill_customers_from_orders.sql', '0604_add_orders_customer_foreign_key.sql'], json_encode($files));
foreach (['0600_create_coupons', '0601_create_coupon_redemptions', '0602_create_customers'] as $f) {
    $sql = (string) file_get_contents($mig . $f . '.sql');
    check("$f: one table, IF NOT EXISTS, InnoDB utf8mb4, id/created_at/updated_at", substr_count($sql, 'CREATE TABLE') === 1 && str_contains($sql, 'IF NOT EXISTS') && str_contains($sql, 'InnoDB') && str_contains($sql, 'utf8mb4')
        && str_contains($sql, 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT') && str_contains($sql, 'created_at DATETIME NOT NULL') && str_contains($sql, 'updated_at DATETIME NOT NULL'));
}
check('money columns are DECIMAL(12,2)', substr_count((string) file_get_contents($mig . '0600_create_coupons.sql'), 'DECIMAL(12,2)') === 3 && str_contains((string) file_get_contents($mig . '0601_create_coupon_redemptions.sql'), 'discount_amount DECIMAL(12,2)'));
check('coupon_redemptions is unique on coupon plus order', str_contains((string) file_get_contents($mig . '0601_create_coupon_redemptions.sql'), 'UNIQUE KEY uq_coupon_redemptions_order (coupon_id, order_id)'));
check('customers phone is unique', str_contains((string) file_get_contents($mig . '0602_create_customers.sql'), 'UNIQUE KEY uq_customers_phone (phone)'));
foreach (['coupons' => '0600_create_coupons', 'coupon_redemptions' => '0601_create_coupon_redemptions', 'customers' => '0602_create_customers'] as $t => $f) {
    $pdo = base();
    $want = MysqlToSqlite::columnsOf((string) file_get_contents($mig . $f . '.sql'));
    $got = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
    check("table $t has exactly the columns the migration declares", $want === $got, json_encode(array_diff($want, $got)));
}
$before = $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn();
MysqlToSqlite::apply($pdo, array_map(fn($f) => $mig . $f, ['0600_create_coupons.sql', '0601_create_coupon_redemptions.sql', '0602_create_customers.sql']));
check('applying the table files twice changes nothing', $before === $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn());

echo "\n1b. Backfill on a database that already has orders\n";
$old = base('sqlite::memory:', false);
$ins = function (string $phone, string $name, ?string $email, string $when, ?int $cid = null) use ($old): int {
    $old->prepare("INSERT INTO orders (public_token, customer_id, customer_name, phone, email, address_line, area, district, payment_method, created_at, updated_at) VALUES (?,?,?,?,?,'x','y','z','cod',?,?)")
        ->execute([bin2hex(random_bytes(16)), $cid, $name, $phone, $email, $when, $when]);
    return (int) $old->lastInsertId();
};
$a1 = $ins('01711111111', 'Old Name', null, '2026-01-01 10:00:00');
$a2 = $ins('01711111111', 'New Name', 'new@example.test', '2026-03-01 10:00:00');
$a3 = $ins('01722222222', 'Karim', null, '2026-02-01 10:00:00');
$a4 = $ins('01733333333', 'Bogus Link', null, '2026-02-02 10:00:00', 999);
MysqlToSqlite::apply($old, array_map(fn($f) => $mig . $f, ['0600_create_coupons.sql', '0601_create_coupon_redemptions.sql', '0602_create_customers.sql', '0603_backfill_customers_from_orders.sql', '0604_add_orders_customer_foreign_key.sql']));
check('one customer per distinct phone (3 phones, 4 orders)', n($old, 'SELECT COUNT(*) FROM customers') === 3);
$c1 = $old->query("SELECT * FROM customers WHERE phone = '01711111111'")->fetch();
check('name and email come from the newest order, first/last order times are right', $c1['name'] === 'New Name' && $c1['email'] === 'new@example.test' && $c1['first_order_at'] === '2026-01-01 10:00:00' && $c1['last_order_at'] === '2026-03-01 10:00:00');
check('every order is linked to its customer', n($old, 'SELECT COUNT(*) FROM orders WHERE customer_id IS NULL') === 0 && n($old, "SELECT COUNT(*) FROM orders o JOIN customers c ON c.id = o.customer_id WHERE o.phone = c.phone") === 4);
check('a customer_id that pointed at nothing was repaired (no dangling link)', n($old, 'SELECT COUNT(*) FROM orders o WHERE NOT EXISTS (SELECT 1 FROM customers c WHERE c.id = o.customer_id)') === 0);
$snap = json_encode([$old->query('SELECT * FROM customers ORDER BY id')->fetchAll(), $old->query('SELECT id, customer_id FROM orders ORDER BY id')->fetchAll()]);
MysqlToSqlite::apply($old, [$mig . '0603_backfill_customers_from_orders.sql']);
check('running the backfill a second time by hand changes nothing', $snap === json_encode([$old->query('SELECT * FROM customers ORDER BY id')->fetchAll(), $old->query('SELECT id, customer_id FROM orders ORDER BY id')->fetchAll()]));
$empty = base();
check('backfill works on a database with no orders', n($empty, 'SELECT COUNT(*) FROM customers') === 0);
$fk = (string) file_get_contents($mig . '0604_add_orders_customer_foreign_key.sql');
check('foreign key file: ON DELETE SET NULL, no second index (idx_orders_customer already exists)', str_contains($fk, 'ON DELETE SET NULL') && !str_contains(strtoupper($fk), 'ADD INDEX') && str_contains((string) file_get_contents($mig . '0500_create_orders.sql'), 'idx_orders_customer'));

// =========================================================== 2. discount calculation
echo "\n2. Discount calculation (hand-calculated)\n";
$pdo = base();
$row = fn(string $type, string $value, ?string $max = null) => ['discount_type' => $type, 'discount_value' => $value, 'max_discount' => $max];
$d = fn(array $c, string $sub) => CouponRules::discount($c, (int) round(((float) $sub) * 100));
check('10% of 1500.00 = 150.00', $d($row('percent', '10.00'), '1500.00') === 15000);
check('15% of 333.33 = 49.9995 -> 50.00 (half up)', $d($row('percent', '15.00'), '333.33') === 5000);
check('12.5% of 100.10 = 12.5125 -> 12.51', $d($row('percent', '12.50'), '100.10') === 1251);
check('exactly half rounds up: 10% of 0.05 = 0.005 -> 0.01', $d($row('percent', '10.00'), '0.05') === 1);
check('exactly half rounds up: 50% of 0.01 = 0.005 -> 0.01', $d($row('percent', '50.00'), '0.01') === 1);
check('just under half rounds down: 33% of 0.01 -> 0.00', $d($row('percent', '33.00'), '0.01') === 0);
check('percent respects the maximum: 20% of 2000 = 400 but max 250 -> 250.00', $d($row('percent', '20.00', '250.00'), '2000.00') === 25000);
check('percent under the maximum is untouched', $d($row('percent', '10.00', '250.00'), '1000.00') === 10000);
check('100% is the whole subtotal, never more', $d($row('percent', '100.00'), '777.77') === 77777);
check('fixed 100 off 1500 = 100.00', $d($row('fixed', '100.00'), '1500.00') === 10000);
check('fixed 500 on a 300 subtotal is capped at 300.00', $d($row('fixed', '500.00'), '300.00') === 30000);
check('fixed with decimals: 99.99 off', $d($row('fixed', '99.99'), '1000.00') === 9999);
check('zero subtotal gives zero', $d($row('fixed', '100.00'), '0') === 0);
check('taka text: whole and decimal', CouponRules::taka(150000) === '1500' && CouponRules::taka(150050) === '1500.50');
check('code normalising: case, length, characters', CouponRules::normalizeCode(' eid-50_x ') === 'EID-50_X' && CouponRules::normalizeCode('ab') === null && CouponRules::normalizeCode(str_repeat('a', 31)) === null && CouponRules::normalizeCode('a b c') === null && CouponRules::normalizeCode('é-code') === null && CouponRules::normalizeCode(str_repeat('a', 30)) !== null);

// =========================================================== 3. usable or not
echo "\n3. When a code is usable\n";
coupon($pdo, ['code' => 'ACTIVE10']);
coupon($pdo, ['code' => 'INACTIVE', 'active' => 0]);
coupon($pdo, ['code' => 'FUTURE', 'starts' => $future]);
coupon($pdo, ['code' => 'EXPIRED', 'ends' => $past]);
coupon($pdo, ['code' => 'MIN1500', 'min' => '1500.00']);
coupon($pdo, ['code' => 'ONLYONE', 'limit' => 1]);
coupon($pdo, ['code' => 'PERCUST', 'per' => 1]);
$ev = fn(string $code, string $sub = '2000.00', string $phone = '01712345678') => CouponRules::evaluate($pdo, $code, (int) round(((float) $sub) * 100), $phone);
$msgs = [$ev('NOSUCHCODE')['message'], $ev('INACTIVE')['message'], $ev('FUTURE')['message'], $ev('EXPIRED')['message'], $ev('x')['message'], $ev('bad code!')['message']];
check('unknown, inactive, not started, expired and malformed all give the same message', count(array_unique($msgs)) === 1 && $msgs[0] === 'This code is not valid', json_encode($msgs));
check('case does not matter', $ev('active10')['ok'] && $ev('Active10')['code'] === 'ACTIVE10' && $ev(' ACTIVE10 ')['discount'] === 20000);
check('empty code: fine, no discount, no message', $ev('')['ok'] && $ev('')['discount'] === 0 && $ev('')['message'] === null && $ev('')['code'] === null);
$m = $ev('MIN1500', '1499.99');
check('below the minimum: "Minimum order is 1500 taka"', !$m['ok'] && $m['message'] === 'Minimum order is 1500 taka');
check('exactly the minimum is fine', $ev('MIN1500', '1500.00')['ok']);
$pdo->exec("UPDATE coupons SET used_count = 1 WHERE code = 'ONLYONE'");
check('total limit used up gives a specific message', $ev('ONLYONE')['reason'] === 'limit_reached');
// per-customer with phone spellings
$cid = (int) $pdo->query("SELECT id FROM coupons WHERE code='PERCUST'")->fetchColumn();
$pdo->prepare("INSERT INTO coupon_redemptions (coupon_id, order_id, customer_phone, discount_amount, created_at, updated_at) VALUES (?, 1, '01712345678', '10.00', ?, ?)")->execute([$cid, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
foreach (['01712345678', '8801712345678', '+8801712345678', '+88 01712-345 678', '০১৭১২৩৪৫৬৭৮'] as $spelling) {
    check("per-customer limit holds for the spelling \"$spelling\"", $ev('PERCUST', '2000.00', $spelling)['reason'] === 'customer_limit');
}
check('another phone can still use it', $ev('PERCUST', '2000.00', '01899999999')['ok']);
check('per-customer code needs a phone', $ev('PERCUST', '2000.00', '')['reason'] === 'phone_needed' && $ev('PERCUST', '2000.00', 'abc')['reason'] === 'phone_needed');
$pdo->exec('UPDATE coupon_redemptions SET released_at = CURRENT_TIMESTAMP');
check('a released use does not count against the customer', $ev('PERCUST')['ok']);
check('start and end are inclusive and use UTC', CouponRules::evaluate($pdo, 'FUTURE', 1000, null, $future)['ok'] && !CouponRules::evaluate($pdo, 'FUTURE', 1000, null, $past)['ok'] && CouponRules::evaluate($pdo, 'EXPIRED', 1000, null, $past)['ok'] && !CouponRules::evaluate($pdo, 'EXPIRED', 1000, null, $future)['ok']);

// =========================================================== 4. preview equals the real check
echo "\n4. Preview\n";
$pv = Preview::check('active10', '1800.00', '01712345678', $pdo);
check('preview: valid, code, discount, subtotal', $pv === ['valid' => true, 'code' => 'ACTIVE10', 'discount' => '180.00', 'subtotal' => '1800.00', 'message' => null], json_encode($pv));
check('preview of a bad code', Preview::check('NOPE', '1800.00', '01712345678', $pdo)['message'] === 'This code is not valid' && Preview::check('NOPE', '1800.00', '', $pdo)['valid'] === false);
$same = true;
foreach (['ACTIVE10', 'INACTIVE', 'FUTURE', 'EXPIRED', 'MIN1500', 'ONLYONE', 'PERCUST', 'NOPE', ''] as $code) {
    foreach (['1000.00', '1500.00', '2000.00'] as $sub) {
        $p = Preview::check($code, $sub, '01712345678', $pdo);
        $r = CouponRules::evaluate($pdo, $code, (int) round(((float) $sub) * 100), '01712345678');
        $same = $same && $p['message'] === $r['message'] && $p['discount'] === \App\Orders\Money::dec($r['discount']);
    }
}
check('preview and the real check agree on 27 combinations', $same);

// =========================================================== 5. orders with coupons
echo "\n5. Orders: discount, tampering, redemption\n";
Hooks::reset();
$pdo = base();
Wiring::register($pdo, true);
$pid = product($pdo, '1000.00', 100);
coupon($pdo, ['code' => 'EID10', 'limit' => 5, 'per' => 2]);
$s = svc($pdo);
$r = order($s, $pid, ['coupon_code' => 'eid10', 'discount_total' => '9999.00', 'total' => '1.00'], 2);
$o = $r['order'];
check('order with a coupon: subtotal 2000, 10% = 200, delivery 60, total 1860.00', $r['ok'] && $o['subtotal'] === '2000.00' && $o['discount_total'] === '200.00' && $o['total'] === '1860.00' && $o['coupon_code'] === 'EID10', json_encode([$o['subtotal'], $o['discount_total'], $o['total']]));
check('tampered discount/total in the input is ignored', $o['discount_total'] === '200.00');
check('used count raised and a redemption row written', used($pdo, 'EID10') === 1 && n($pdo, 'SELECT COUNT(*) FROM coupon_redemptions') === 1);
$red = $pdo->query('SELECT * FROM coupon_redemptions')->fetch();
check('redemption row: order, phone, amount, not released', (int) $red['order_id'] === $o['id'] && $red['customer_phone'] === '01712345678' && (float) $red['discount_amount'] === 200.0 && $red['released_at'] === null);
$r2 = order($s, $pid, ['coupon_code' => 'NOPE-CODE']);
check('a bad code does not stop the order: no discount, customer message returned', $r2['ok'] && $r2['order']['discount_total'] === '0.00' && $r2['discount_message'] === 'This code is not valid' && $r2['order']['coupon_code'] === null);
check('a bad code leaves the redemption table alone', n($pdo, 'SELECT COUNT(*) FROM coupon_redemptions') === 1);
$r3 = order($s, $pid, ['coupon_code' => 'EID10', 'phone' => '+88 01712-345678']);
check('second use by the same person (other spelling) is allowed (limit 2)', $r3['ok'] && used($pdo, 'EID10') === 2);
$stockBefore = n($pdo, "SELECT stock_quantity FROM products WHERE id = $pid");
$ordersBefore = n($pdo, 'SELECT COUNT(*) FROM orders');
$r4 = order($s, $pid, ['coupon_code' => 'EID10', 'phone' => '8801712345678']);
check('third use by the same person: refused at the check, no discount but order goes ahead with the message', $r4['ok'] && $r4['order']['discount_total'] === '0.00' && $r4['discount_message'] === 'You have already used this code', json_encode($r4['discount_message']));
$r4b = order($s, $pid, ['coupon_code' => 'EID10', 'phone' => '01899999999']);
check('another person can still use it', $r4b['ok'] && $r4b['order']['discount_total'] === '100.00' && used($pdo, 'EID10') === 3);
check('percent coupon on delivery: delivery is never discounted', $r4b['order']['delivery_charge'] === '60.00' && $r4b['order']['total'] === '960.00');

// =========================================================== 6. atomic redemption
echo "\n6. Atomic redemption\n";
$pdo = base();
Hooks::reset();
Wiring::register($pdo, true);
$pid = product($pdo, '500.00', 10);
coupon($pdo, ['code' => 'LAST1', 'limit' => 1]);
$s = svc($pdo);
$a = order($s, $pid, ['coupon_code' => 'LAST1', 'phone' => '01711111111']);
check('first order gets the discount', $a['ok'] && $a['order']['discount_total'] === '50.00' && used($pdo, 'LAST1') === 1);
// A second order that decided "valid" earlier (stale check): the resolver says yes, the redemption step must still say no.
Hooks::setDiscountResolver(fn(string $sub, string $phone, ?string $code) => ['amount' => '50.00', 'code' => 'LAST1', 'message' => null]);
$stock0 = n($pdo, "SELECT stock_quantity FROM products WHERE id = $pid");
$ord0 = n($pdo, 'SELECT COUNT(*) FROM orders');
$items0 = n($pdo, 'SELECT COUNT(*) FROM order_items');
$ev0 = n($pdo, 'SELECT COUNT(*) FROM order_events');
$mv0 = n($pdo, 'SELECT COUNT(*) FROM stock_movements');
$b = order($s, $pid, ['coupon_code' => 'LAST1', 'phone' => '01722222222']);
check('second order (stale check) fails with a clear message', !$b['ok'] && $b['problems'][0]['field'] === 'coupon_code' && $b['problems'][0]['message'] === 'This code has just reached its limit', json_encode($b['problems'] ?? []));
check('... and leaves no partial data: orders, items, events, stock, movements, redemptions, used count', n($pdo, 'SELECT COUNT(*) FROM orders') === $ord0 && n($pdo, 'SELECT COUNT(*) FROM order_items') === $items0 && n($pdo, 'SELECT COUNT(*) FROM order_events') === $ev0
    && n($pdo, "SELECT stock_quantity FROM products WHERE id = $pid") === $stock0 && n($pdo, 'SELECT COUNT(*) FROM stock_movements') === $mv0 && n($pdo, 'SELECT COUNT(*) FROM coupon_redemptions') === 1 && used($pdo, 'LAST1') === 1);
// per-customer stale
coupon($pdo, ['code' => 'ONEEACH', 'per' => 1]);
Hooks::setDiscountResolver(fn(string $sub, string $phone, ?string $code) => ['amount' => '10.00', 'code' => 'ONEEACH', 'message' => null]);
$c1 = order($s, $pid, ['coupon_code' => 'ONEEACH', 'phone' => '01733333333']);
$c2 = order($s, $pid, ['coupon_code' => 'ONEEACH', 'phone' => '+8801733333333']);
check('per-customer limit also holds inside the transaction (stale check, other phone spelling)', $c1['ok'] && !$c2['ok'] && $c2['problems'][0]['message'] === 'You have already used this code' && used($pdo, 'ONEEACH') === 1 && n($pdo, "SELECT COUNT(*) FROM coupon_redemptions WHERE customer_phone = '01733333333'") === 1);
// deactivated between check and save
coupon($pdo, ['code' => 'GONE', 'active' => 0]);
Hooks::setDiscountResolver(fn(string $sub, string $phone, ?string $code) => ['amount' => '10.00', 'code' => 'GONE', 'message' => null]);
$g = order($s, $pid, ['coupon_code' => 'GONE', 'phone' => '01744444444']);
check('a code switched off after the check is refused at save with the "not valid" message', !$g['ok'] && $g['problems'][0]['message'] === 'This code is not valid' && used($pdo, 'GONE') === 0);
// no hook registered: orders work as before
Hooks::reset();
$plain = order($s, $pid, ['coupon_code' => 'LAST1', 'phone' => '01755555555']);
check('without task 06 registered, orders behave as in task 05 (no discount, no redemption step)', $plain['ok'] && $plain['order']['discount_total'] === '0.00');
Wiring::register($pdo, true);

echo "\n6b. Two orders at the same moment (real processes, one SQLite file)\n";
$dbFile = sys_get_temp_dir() . '/coupons-race-' . bin2hex(random_bytes(4)) . '.sqlite';
$rp = base('sqlite:' . $dbFile);
$rp->exec('PRAGMA journal_mode = WAL');
$racePid = product($rp, '500.00', 20);
coupon($rp, ['code' => 'RACE1', 'limit' => 1]);
$rounds = 0;
$allGood = true;
for ($round = 0; $round < 3; $round++) {
    $rp->exec("UPDATE coupons SET used_count = 0 WHERE code = 'RACE1'");
    $rp->exec('DELETE FROM coupon_redemptions');
    $rp->exec('DELETE FROM order_events');
    $rp->exec('DELETE FROM order_items');
    $rp->exec('DELETE FROM orders');
    $rp->exec("UPDATE products SET stock_quantity = 20 WHERE id = $racePid");
    $rp->exec('DELETE FROM stock_movements');
    $go = sys_get_temp_dir() . '/coupon-go-' . bin2hex(random_bytes(4));
    $procs = [];
    foreach (['01711000001', '01711000002', '01711000003', '01711000004'] as $phone) {
        $pipes = [];
        $procs[] = [proc_open([PHP_BINARY, __DIR__ . '/support/coupon_race_worker.php', $dbFile, (string) $racePid, $phone, 'RACE1', $go], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
    }
    usleep(400000);
    touch($go);
    $out = [];
    foreach ($procs as [$h, $pipes]) {
        $out[] = trim((string) stream_get_contents($pipes[1]));
        proc_close($h);
    }
    @unlink($go);
    $ok = 0;
    $limit = 0;
    $err = 0;
    foreach ($out as $t) {
        $ok += $t === 'OK' ? 1 : 0;
        $limit += str_contains($t, 'just reached its limit') ? 1 : 0;
        $err += str_starts_with($t, 'ERROR') ? 1 : 0;
    }
    // Every order that got the discount holds it; others either lost the race cleanly or (stale check, same moment) have no coupon.
    $withDiscount = n($rp, "SELECT COUNT(*) FROM orders WHERE coupon_code = 'RACE1'");
    $good = $withDiscount === 1 && used($rp, 'RACE1') === 1 && n($rp, 'SELECT COUNT(*) FROM coupon_redemptions') === 1 && $err === 0
        && n($rp, 'SELECT COUNT(*) FROM orders') === $ok && n($rp, 'SELECT COUNT(*) FROM order_items') === $ok && n($rp, "SELECT COALESCE(SUM(-quantity_change),0) FROM stock_movements WHERE reason = 'order'") === $ok;
    $allGood = $allGood && $good;
    echo "     round $round: " . json_encode($out) . ($good ? '' : '  <-- not clean') . "\n";
}
check('4 processes, limit 1, 3 rounds: exactly one order holds the coupon, used count 1, no partial data, no errors', $allGood);
@unlink($dbFile); @unlink($dbFile . '-wal'); @unlink($dbFile . '-shm');

// =========================================================== 7. cancel releases once
echo "\n7. Cancelling releases the use, once\n";
$pdo = base();
Hooks::reset();
Wiring::register($pdo, true);
$pid = product($pdo, '1000.00', 20);
coupon($pdo, ['code' => 'REL1', 'limit' => 1, 'per' => 1]);
$s = svc($pdo);
$o1 = order($s, $pid, ['coupon_code' => 'REL1'])['order'];
check('used once', used($pdo, 'REL1') === 1);
$sec = order($s, $pid, ['coupon_code' => 'REL1', 'phone' => '01899999999']);
check('limit 1 blocks a second order (at the check)', $sec['order']['discount_total'] === '0.00');
$act = new OrderActions($pdo, new DbStock($pdo), new \App\Orders\OrderRepository($pdo));
$act->changeStatus($o1['id'], 'cancelled', null, false, null);
check('cancelling releases: used count 0, released time set', used($pdo, 'REL1') === 0 && n($pdo, 'SELECT COUNT(*) FROM coupon_redemptions WHERE released_at IS NOT NULL') === 1);
$view = (new \App\Orders\OrderRepository($pdo))->view($o1['id']);
Hooks::dispatch('status_changed', $view, 'new', 'cancelled');
Hooks::dispatch('status_changed', $view, 'new', 'cancelled');
check('the cancel event sent twice more does not release again (used count stays 0, never negative)', used($pdo, 'REL1') === 0);
$pdo->exec("UPDATE coupons SET used_count = 1 WHERE code = 'REL1'");
Hooks::dispatch('status_changed', $view, 'new', 'cancelled');
check('a replayed event does not touch a count that belongs to someone else', used($pdo, 'REL1') === 1);
$pdo->exec("UPDATE coupons SET used_count = 0 WHERE code = 'REL1'");
check('Redemption::release called directly twice: second call releases nothing', Redemption::release($pdo, $o1['id']) === 0);
$again = order($s, $pid, ['coupon_code' => 'REL1', 'phone' => '01712345678']);
check('after the release the same customer can use the code again (per-customer and total limits both freed)', $again['ok'] && $again['order']['discount_total'] === '100.00' && used($pdo, 'REL1') === 1);
$other = order($s, $pid, ['phone' => '01600000000'])['order'];
$act->changeStatus($other['id'], 'cancelled', null, false, null);
check('cancelling an order without a coupon is harmless', used($pdo, 'REL1') === 1);
$noop = Redemption::release($pdo, 424242);
check('releasing an unknown order is harmless', $noop === 0);
$pdo->exec("UPDATE coupons SET used_count = 0 WHERE code='REL1'");
$pdo->exec("UPDATE coupon_redemptions SET released_at = NULL");
Redemption::release($pdo, $again['order']['id']);
check('a counter already at 0 never goes negative', used($pdo, 'REL1') === 0);

// =========================================================== 8. customers
echo "\n8. Customers from orders\n";
$pdo = base();
Hooks::reset();
Wiring::register($pdo, true);
$pid = product($pdo, '300.00', 50);
$s = svc($pdo);
$a = order($s, $pid, ['customer_name' => 'Rahim', 'phone' => '01712345678', 'email' => 'r@example.test'])['order'];
check('first order for a phone creates a customer and links the order', n($pdo, 'SELECT COUNT(*) FROM customers') === 1 && n($pdo, "SELECT customer_id FROM orders WHERE id = {$a['id']}") === 1);
$cu = $pdo->query('SELECT * FROM customers')->fetch();
check('customer: name, phone, email, not registered, no password, first = last order time', $cu['name'] === 'Rahim' && $cu['phone'] === '01712345678' && $cu['email'] === 'r@example.test' && (int) $cu['is_registered'] === 0 && $cu['password_hash'] === null && $cu['first_order_at'] === $cu['last_order_at'] && $cu['first_order_at'] !== null);
$b = order($s, $pid, ['customer_name' => 'Rahim Uddin', 'phone' => '+8801712345678'])['order'];
check('second order (other spelling) links to the same customer', n($pdo, 'SELECT COUNT(*) FROM customers') === 1 && n($pdo, "SELECT customer_id FROM orders WHERE id = {$b['id']}") === 1);
$cu = $pdo->query('SELECT * FROM customers')->fetch();
check('name updated, email kept when the new order has none', $cu['name'] === 'Rahim Uddin' && $cu['email'] === 'r@example.test');
foreach (['8801712345678', '01712 345 678', '০১৭১২৩৪৫৬৭৮', '+88-01712-345678'] as $sp) { order($s, $pid, ['phone' => $sp]); }
check('five spellings of one number: still one customer, six orders linked', n($pdo, 'SELECT COUNT(*) FROM customers') === 1 && n($pdo, 'SELECT COUNT(*) FROM orders WHERE customer_id = 1') === 6);
order($s, $pid, ['phone' => '01811111111', 'customer_name' => 'Other']);
check('a different phone is a different customer', n($pdo, 'SELECT COUNT(*) FROM customers') === 2);
Customers::recordOrder($pdo, (new \App\Orders\OrderRepository($pdo))->view($a['id']));
Customers::recordOrder($pdo, (new \App\Orders\OrderRepository($pdo))->view($a['id']));
check('recording the same order again changes nothing (no duplicates)', n($pdo, 'SELECT COUNT(*) FROM customers') === 2);
check('last_order_at moves forward, first_order_at stays', $pdo->query("SELECT first_order_at <= last_order_at FROM customers WHERE id = 1")->fetchColumn() == 1);
// failing customer step
$pdo->exec('ALTER TABLE customers RENAME TO customers_off');
$ordersBefore = n($pdo, 'SELECT COUNT(*) FROM orders');
$f = order($s, $pid, ['phone' => '01933333333']);
check('a failing customer step does not stop the order (saved, items, event, stock reserved)', $f['ok'] && n($pdo, 'SELECT COUNT(*) FROM orders') === $ordersBefore + 1 && n($pdo, "SELECT COUNT(*) FROM order_items WHERE order_id = {$f['order']['id']}") === 1 && n($pdo, "SELECT customer_id IS NULL FROM orders WHERE id = {$f['order']['id']}") === 1);
$pdo->exec('ALTER TABLE customers_off RENAME TO customers');
$logs = (string) @file_get_contents(glob(sys_get_temp_dir() . '/coupons-test-logs-*/app-*.log')[0] ?? '/dev/null');
check('... and the failure was logged', str_contains($logs, 'Could not link order to a customer'));
// stored phone is always the normalised form
check('customers.phone is always 01XXXXXXXXX', n($pdo, "SELECT COUNT(*) FROM customers WHERE phone NOT LIKE '01%' OR LENGTH(phone) <> 11") === 0);

echo "\n8b. Customer list and detail\n";
$cancel = order($s, $pid, ['phone' => '01712345678', 'customer_name' => 'Rahim Uddin'], 2)['order']; // 600 + 60
$act = new OrderActions($pdo, new DbStock($pdo), new \App\Orders\OrderRepository($pdo));
$act->changeStatus($cancel['id'], 'cancelled', null, false, null);
$det = Customers::detail($pdo, 1, 1, 20);
check('detail: orders count includes every order, total spent excludes cancelled', $det['customer']['orders_count'] === 7 && $det['customer']['total_spent'] === \App\Orders\Money::dec(6 * (30000 + 6000)), json_encode($det['customer']));
check('detail: paged history with number, date, total, status', count($det['orders']['items']) === 7 && $det['orders']['items'][0]['order_status'] === 'cancelled' && isset($det['orders']['items'][0]['order_number'], $det['orders']['items'][0]['total'], $det['orders']['items'][0]['created_at']) && $det['orders']['pagination']['total'] === 7);
check('history paging', count(Customers::detail($pdo, 1, 2, 3)['orders']['items']) === 3 && Customers::detail($pdo, 1, 3, 3)['orders']['pagination']['total_pages'] === 3);
check('unknown customer gives null', Customers::detail($pdo, 999, 1, 20) === null);
$list = Customers::list($pdo, [], 1, 20);
check('list answer shape', count($list['items']) === 2 && isset($list['pagination']['total_pages']));
check('list: search by name, phone, email', count(Customers::list($pdo, ['search' => 'Other'], 1, 20)['items']) === 1 && count(Customers::list($pdo, ['search' => '0181'], 1, 20)['items']) === 1 && count(Customers::list($pdo, ['search' => 'r@example'], 1, 20)['items']) === 1);
check('list: wildcards in search are literal', Customers::list($pdo, ['search' => '%'], 1, 20)['pagination']['total'] === 0 && Customers::list($pdo, ['search' => '_'], 1, 20)['pagination']['total'] === 0);
check('list: sort by orders count', Customers::list($pdo, ['sort' => 'orders'], 1, 20)['items'][0]['id'] === 1);
check('list: sort by total spent', Customers::list($pdo, ['sort' => 'spent'], 1, 20)['items'][0]['id'] === 1);
$pdo->exec("UPDATE customers SET last_order_at = '2020-01-01 00:00:00' WHERE id = 1");
$pdo->exec("UPDATE customers SET last_order_at = '2026-06-01 00:00:00' WHERE id = 2");
check('list: sort by last order puts the newest order first', Customers::list($pdo, ['sort' => 'last_order'], 1, 20)['items'][0]['id'] === 2);
check('list: bad sort is a 422', api(fn() => Customers::list($pdo, ['sort' => 'drop'], 1, 20))?->status === 422);
check('list does not expose password hashes', !str_contains(json_encode($list), 'password'));

// =========================================================== 9. admin coupon service
echo "\n9. Admin coupon service\n";
$pdo = base();
$cs = new Coupons($pdo);
$c = $cs->create(['code' => 'new-year', 'type' => 'percent', 'value' => '15', 'min_subtotal' => '1000', 'max_discount' => '300', 'usage_limit' => 50, 'per_customer_limit' => 1,
    'starts_at' => '2026-12-31 18:00', 'ends_at' => '2027-01-05T23:59', 'description' => 'New year']);
check('create: code upper-cased, values as decimal strings, Dhaka time converted to UTC', $c['code'] === 'NEW-YEAR' && $c['value'] === '15.00' && $c['min_subtotal'] === '1000.00' && $c['max_discount'] === '300.00' && $c['starts_at'] === '2026-12-31T12:00:00Z' && $c['ends_at'] === '2027-01-05T17:59:00Z' && $c['used_count'] === 0 && $c['status'] === 'scheduled', json_encode($c));
check('ISO time with an offset or Z is exact', Coupons::parseTime('2026-12-01T10:00:00Z') === '2026-12-01 10:00:00' && Coupons::parseTime('2026-12-01T16:00:00+06:00') === '2026-12-01 10:00:00' && Coupons::parseTime('nonsense') === null && Coupons::parseTime('2026-13-45') === null);
$bad = api(fn() => $cs->create(['code' => 'a', 'type' => 'x', 'value' => '-5']));
check('create: field errors for code, type, value', $bad?->status === 422 && isset($bad->fields['code'], $bad->fields['type'], $bad->fields['value']), json_encode($bad?->fields));
check('code with spaces or symbols refused', isset(api(fn() => $cs->create(['code' => 'two words', 'type' => 'fixed', 'value' => '5']))?->fields['code']) && isset(api(fn() => $cs->create(['code' => 'a$b', 'type' => 'fixed', 'value' => '5']))?->fields['code']));
check('duplicate code (any case) refused', isset(api(fn() => $cs->create(['code' => 'New-Year', 'type' => 'fixed', 'value' => '5']))?->fields['code']));
check('percent must be 1 to 100', isset(api(fn() => $cs->create(['code' => 'P101', 'type' => 'percent', 'value' => '101']))?->fields['value']) && isset(api(fn() => $cs->create(['code' => 'P0', 'type' => 'percent', 'value' => '0.5']))?->fields['value']) && $cs->create(['code' => 'P100', 'type' => 'percent', 'value' => '100'])['value'] === '100.00');
check('fixed must be above 0', isset(api(fn() => $cs->create(['code' => 'F0', 'type' => 'fixed', 'value' => '0']))?->fields['value']));
check('maximum discount only for percent', isset(api(fn() => $cs->create(['code' => 'FMAX', 'type' => 'fixed', 'value' => '50', 'max_discount' => '10']))?->fields['max_discount']));
check('end must be after start', isset(api(fn() => $cs->create(['code' => 'BADEND', 'type' => 'fixed', 'value' => '5', 'starts_at' => '2026-12-02 10:00', 'ends_at' => '2026-12-01 10:00']))?->fields['ends_at']));
check('limits must be whole numbers of 1 or more', isset(api(fn() => $cs->create(['code' => 'LIM0', 'type' => 'fixed', 'value' => '5', 'usage_limit' => 0]))?->fields['usage_limit']) && isset(api(fn() => $cs->create(['code' => 'LIM1', 'type' => 'fixed', 'value' => '5', 'per_customer_limit' => 'x']))?->fields['per_customer_limit']));
check('amounts with more than two decimals refused', isset(api(fn() => $cs->create(['code' => 'DEC3', 'type' => 'fixed', 'value' => '5.123']))?->fields['value']));
$u = $cs->update($c['id'], ['value' => '20', 'description' => 'Changed', 'usage_limit' => null]);
check('update: partial change, limit cleared', $u['value'] === '20.00' && $u['description'] === 'Changed' && $u['usage_limit'] === null && $u['code'] === 'NEW-YEAR');
check('update of a missing coupon is 404', api(fn() => $cs->update(9999, ['value' => '5']))?->status === 404);
check('update with nothing to change is refused', api(fn() => $cs->update($c['id'], []))?->status === 422);
check('switching to fixed drops the percent cap', $cs->update($c['id'], ['type' => 'fixed', 'value' => '75'])['max_discount'] === null);
$deact = $cs->setActive($c['id'], false);
check('deactivate and activate', $deact['is_active'] === false && $deact['status'] === 'inactive' && $cs->setActive($c['id'], true)['is_active'] === true);
// code immutability after redemption
Hooks::reset();
Wiring::register($pdo, true);
$pid = product($pdo, '2000.00', 20);
$live = $cs->create(['code' => 'LIVE15', 'type' => 'percent', 'value' => '15']);
check('code can be changed while unused', $cs->update($live['id'], ['code' => 'LIVE16'])['code'] === 'LIVE16');
$ord = order(svc($pdo), $pid, ['coupon_code' => 'live16']);
check('order used the coupon', $ord['order']['discount_total'] === '300.00');
check('code cannot be changed once redeemed', isset(api(fn() => $cs->update($live['id'], ['code' => 'LIVE17']))?->fields['code']) && $cs->get($live['id'])['code'] === 'LIVE16');
check('... but sending the same code is fine and other fields can change', $cs->update($live['id'], ['code' => 'live16', 'description' => 'ok'])['description'] === 'ok');
check('limit cannot be set below the uses so far', isset(api(fn() => $cs->update($live['id'], ['usage_limit' => 1]))?->fields['usage_limit']) === false && $cs->update($live['id'], ['usage_limit' => 1])['usage_limit'] === 1);
$det = $cs->get($live['id']);
check('get: usage count and total discount given', $det['used_count'] === 1 && $det['redemptions_count'] === 1 && $det['discount_given_total'] === '300.00', json_encode($det));
$rl = $cs->redemptions($live['id'], 1, 20);
check('redemptions list: order number, phone, amount, date, released flag', $rl['pagination']['total'] === 1 && $rl['items'][0]['order_number'] === $ord['order']['order_number'] && $rl['items'][0]['customer_phone'] === '01712345678' && $rl['items'][0]['discount_amount'] === '300.00' && $rl['items'][0]['released'] === false && $rl['items'][0]['created_at'] !== null);
(new OrderActions($pdo, new DbStock($pdo), new \App\Orders\OrderRepository($pdo)))->changeStatus($ord['order']['id'], 'cancelled', null, false, null);
check('after cancel: released true, total given 0.00, used 0', $cs->redemptions($live['id'], 1, 20)['items'][0]['released'] === true && $cs->get($live['id'])['discount_given_total'] === '0.00' && $cs->get($live['id'])['used_count'] === 0);
$del = api(fn() => $cs->delete($live['id']));
check('delete is refused once redeemed (even released), with the suggestion to deactivate', $del?->status === 409 && $del->errorCode === 'coupon_used' && str_contains($del->getMessage(), 'Deactivate'), (string) $del?->getMessage());
$unused = $cs->create(['code' => 'DELME', 'type' => 'fixed', 'value' => '10']);
check('an unused coupon can be deleted', $cs->delete($unused['id']) === 'DELME' && $cs->get($unused['id']) === null);
check('delete of a missing coupon is 404', api(fn() => $cs->delete(9999))?->status === 404);
check('redemptions of a missing coupon is null', $cs->redemptions(9999, 1, 20) === null);
// list filters
$pdo2 = base();
$cl = new Coupons($pdo2);
coupon($pdo2, ['code' => 'A-ACTIVE']);
coupon($pdo2, ['code' => 'B-SCHED', 'starts' => $future]);
coupon($pdo2, ['code' => 'C-EXPIRED', 'ends' => $past]);
coupon($pdo2, ['code' => 'D-OFF', 'active' => 0]);
coupon($pdo2, ['code' => 'E-OFF-EXPIRED', 'active' => 0, 'ends' => $past]);
coupon($pdo2, ['code' => 'F_100%', 'active' => 1]);
$codes = fn(array $f) => array_column($cl->list($f, 1, 50)['items'], 'code');
check('filter active', $codes(['status' => 'active']) === ['F_100%', 'A-ACTIVE']);
check('filter scheduled', $codes(['status' => 'scheduled']) === ['B-SCHED']);
check('filter expired', $codes(['status' => 'expired']) === ['C-EXPIRED']);
check('filter inactive (switched off wins over expired)', $codes(['status' => 'inactive']) === ['E-OFF-EXPIRED', 'D-OFF']);
check('every item shows a status', array_column($cl->list([], 1, 50)['items'], 'status') === ['active', 'inactive', 'inactive', 'expired', 'scheduled', 'active']);
check('search by code (case-insensitive, wildcards literal)', $codes(['search' => 'sched']) === ['B-SCHED'] && $codes(['search' => '%']) === ['F_100%'] && $codes(['search' => '_']) === ['F_100%'] && $codes(['search' => 'zzz']) === []);
check('bad status filter is a 422', api(fn() => $cl->list(['status' => 'weird'], 1, 20))?->status === 422);
check('list paging and shape', $cl->list([], 2, 4)['pagination'] === ['page' => 2, 'per_page' => 4, 'total' => 6, 'total_pages' => 2] && count($cl->list([], 2, 4)['items']) === 2);

echo $fails === 0 ? "\nAll coupon checks passed.\n" : "\n$fails FAILED.\n";
exit($fails === 0 ? 0 : 1);

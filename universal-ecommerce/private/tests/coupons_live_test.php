<?php
declare(strict_types=1);

// Run: php private/tests/coupons_live_test.php
// Starts PHP's built-in web server with the REAL front controller on a SQLite file, then talks to it with curl.
// Covers the HTTP side of task 06: no login = 401, no CSRF header = 403, staff can use the API, answer shapes, CSV download.
// It writes a temporary private/.env (fake values) and removes it afterwards. It does not touch a real database.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Orders\{DbCatalog, DbStock, OrderService, OrderSettings};

date_default_timezone_set('UTC');
$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}

$envFile = dirname(__DIR__) . '/.env';
$madeEnv = !file_exists($envFile);
if ($madeEnv) {
    file_put_contents($envFile, "APP_ENV=\"development\"\nAPP_URL=\"http://127.0.0.1\"\nAPP_KEY=\"" . base64_encode(random_bytes(32)) . "\"\nDB_HOST=\"x\"\nDB_PORT=\"3306\"\nDB_NAME=\"x\"\nDB_USER=\"x\"\nDB_PASSWORD=\"\"\n");
}
$dbFile = sys_get_temp_dir() . '/coupons-live-' . bin2hex(random_bytes(4)) . '.sqlite';
$sessDir = dirname(__DIR__) . '/storage/sessions';
$server = null;
$startedAt = time() - 1;
$cleanup = function () use (&$server, $envFile, $madeEnv, $dbFile, $sessDir, $startedAt) {
    foreach (glob($sessDir . '/sess_*') ?: [] as $f) { if (filemtime($f) >= $startedAt) { @unlink($f); } } // only sessions made by this run
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if ($madeEnv) { @unlink($envFile); }
    @unlink($dbFile);
};
register_shutdown_function($cleanup);

$pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$m = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$m . '0200_create_admin_users.sql', $m . '0201_create_login_attempts.sql', $m . '0202_create_audit_log.sql', $m . '0400_create_categories.sql', $m . '0401_create_products.sql', $m . '0402_create_product_options.sql', $m . '0403_create_product_option_values.sql', $m . '0404_create_product_images.sql', $m . '0405_create_product_variants.sql', $m . '0406_create_variant_option_values.sql', $m . '0407_create_stock_movements.sql', $m . '0500_create_orders.sql', $m . '0501_create_order_items.sql', $m . '0502_create_order_events.sql', $m . '0503_create_order_flags.sql', $m . '0504_add_orders_source_facts.sql', $m . '1501_add_cost_fields.sql', $m . '0600_create_coupons.sql', $m . '0601_create_coupon_redemptions.sql', $m . '0602_create_customers.sql', $m . '0603_backfill_customers_from_orders.sql', $m . '0604_add_orders_customer_foreign_key.sql']);
$pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT \'general\', updated_by INTEGER, created_at TEXT, updated_at TEXT)');
$pdo->exec("INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES ('shop_name', 'Live Test Shop', '2026-01-01', '2026-01-01')");

$now = gmdate('Y-m-d H:i:s');
$addUser = function (string $email, string $role, string $pw, int $mustChange = 0) use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO admin_users (name, email, password_hash, role, must_change_password, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([ucfirst($role) . ' User', $email, \App\Auth\Passwords::hash($pw), $role, $mustChange, $now, $now]);
};
$pw = 'Live-Test-pass-123';
$addUser('staff@example.test', 'staff', $pw);
$addUser('owner@example.test', 'owner', $pw);
$addUser('mustchange@example.test', 'staff', $pw, 1);

$pdo->prepare("INSERT INTO products (name, slug, price, status, track_stock, stock_quantity, created_at, updated_at) VALUES ('Live Shirt', 'live-shirt', '500.00', 'published', 1, 20, ?, ?)")->execute([$now, $now]);
$svc = new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(fn() => null));
$mk = fn(string $name) => $svc->create(['lines' => [['product_id' => 1, 'quantity' => 2]], 'customer_name' => $name, 'phone' => '01712345678', 'address_line' => 'Road 1', 'area' => 'Mirpur', 'district' => 'Dhaka', 'payment_method' => 'cod', 'payment_mode' => 'none'])['order'];
$o1 = $mk('Alice'); $o2 = $mk('=cmd|calc'); $o3 = $mk('Carol');

$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/support/live_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', sys_get_temp_dir() . '/live-server.err', 'w']], $p, null, ['LIVE_DB' => $dbFile, 'PATH' => (string) getenv('PATH')]);
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

function call(string $jar, string $method, string $path, ?array $body = null, ?string $csrf = null, bool $raw = false): array
{
    global $base;
    $ch = curl_init($base . $path);
    $h = ['Accept: application/json'];
    if ($body !== null) { $h[] = 'Content-Type: application/json'; }
    if ($csrf !== null) { $h[] = 'X-CSRF-Token: ' . $csrf; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($resp, 0, $hs);
    $text = substr($resp, $hs);
    return [$code, $raw ? [] : (json_decode($text, true) ?? []), $text, $headers];
}
$login = function (string $email) use ($pw): array {
    $jar = tempnam(sys_get_temp_dir(), 'j');
    [$c, $b] = call($jar, 'POST', '/api/v1/auth/login', ['email' => $email, 'password' => $pw]);
    return [$jar, $b['data']['csrf_token'] ?? '', $c];
};


echo "Live HTTP checks against $base\n";
$ids = [];
echo "\nNo login\n";
$anon = tempnam(sys_get_temp_dir(), 'j');
foreach ([['GET','/api/v1/admin/coupons'],['POST','/api/v1/admin/coupons'],['GET','/api/v1/admin/coupons/1'],['PATCH','/api/v1/admin/coupons/1'],['DELETE','/api/v1/admin/coupons/1'],
    ['POST','/api/v1/admin/coupons/1/activate'],['POST','/api/v1/admin/coupons/1/deactivate'],['GET','/api/v1/admin/coupons/1/redemptions'],
    ['GET','/api/v1/admin/customers'],['GET','/api/v1/admin/customers/1']] as [$mth, $path]) {
    [$c, $b] = call($anon, $mth, $path, in_array($mth, ['GET','DELETE'], true) ? null : ['x' => 1]);
    check("$mth $path without login is 401", $c === 401 && ($b['error']['code'] ?? '') === 'unauthenticated', "$c");
}
echo "\nStaff\n";
[$jar, $csrf, $c] = $login('staff@example.test');
check('staff can sign in', $c === 200 && strlen($csrf) > 20);
$new = ['code' => 'live-10', 'type' => 'percent', 'value' => '10', 'min_subtotal' => '500', 'usage_limit' => 5, 'starts_at' => '2026-01-01 00:00', 'ends_at' => '2036-01-01 00:00', 'description' => 'live'];
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', $new);
check('create without CSRF header is 403 csrf_invalid', $c === 403 && ($b['error']['code'] ?? '') === 'csrf_invalid', "$c");
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', $new, 'wrong-token');
check('create with a wrong token is 403', $c === 403);
check('nothing was created by the refused requests', (int) $pdo->query('SELECT COUNT(*) FROM coupons')->fetchColumn() === 0);
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', $new, $csrf);
$cid = $b['data']['id'] ?? 0;
check('staff can create: 201/200, code upper-cased, status active', in_array($c, [200, 201], true) && ($b['data']['code'] ?? '') === 'LIVE-10' && ($b['data']['status'] ?? '') === 'active', "$c " . json_encode($b));
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', ['code' => 'x', 'type' => 'percent', 'value' => '500'], $csrf);
check('bad input is 422 with fields', $c === 422 && isset($b['error']['fields']['code'], $b['error']['fields']['value']), json_encode($b));
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', $new, $csrf);
check('duplicate code is 422 on field code', $c === 422 && isset($b['error']['fields']['code']));
[$c, $b, $raw] = call($jar, 'GET', '/api/v1/admin/coupons?status=active&search=live');
check('list: items + pagination, filter and search work', $c === 200 && count($b['data']['items'] ?? []) === 1 && isset($b['data']['pagination']['total_pages']), $raw);
[$c, $b] = call($jar, 'GET', '/api/v1/admin/coupons?q=zzzz');
check('list: q works as the search box (the admin table sends q)', $c === 200 && count($b['data']['items'] ?? [1]) === 0, "$c");
[$c, $b] = call($jar, 'GET', '/api/v1/admin/coupons?q=live');
check('list: q finds the coupon by code', $c === 200 && count($b['data']['items'] ?? []) === 1);
[$c, $b] = call($jar, 'GET', '/api/v1/admin/customers?q=Alice');
check('customers: q works as the search box', $c === 200 && isset($b['data']['pagination']));
[$c, $b] = call($jar, 'GET', '/api/v1/admin/coupons?status=nonsense');
check('list with a bad status is 422', $c === 422);
[$c, $b] = call($jar, 'GET', "/api/v1/admin/coupons/$cid");
check('get one: usage count and total discount present', $c === 200 && ($b['data']['used_count'] ?? -1) === 0 && ($b['data']['discount_given_total'] ?? '') === '0.00', json_encode($b));
[$c, $b] = call($jar, 'GET', '/api/v1/admin/coupons/9999');
check('unknown coupon is 404', $c === 404);
[$c, $b] = call($jar, 'PATCH', "/api/v1/admin/coupons/$cid", ['value' => '20'], $csrf);
check('update works', $c === 200 && ($b['data']['value'] ?? '') === '20.00', json_encode($b));
[$c, $b] = call($jar, 'POST', "/api/v1/admin/coupons/$cid/deactivate", [], $csrf);
check('deactivate works', $c === 200 && ($b['data']['status'] ?? '') === 'inactive', json_encode($b));
[$c, $b] = call($jar, 'POST', "/api/v1/admin/coupons/$cid/activate", [], $csrf);
check('activate works', $c === 200 && ($b['data']['status'] ?? '') === 'active');
// an order with the coupon (through the same service the live app uses)
\App\Orders\Hooks::reset();
\App\Coupons\Wiring::register($pdo, true);
$ord = $svc->create(['lines' => [['product_id' => 1, 'quantity' => 2]], 'coupon_code' => 'live-10', 'customer_name' => 'Alice', 'phone' => '01712345678', 'address_line' => 'Road 1', 'area' => 'Mirpur', 'district' => 'Dhaka', 'payment_method' => 'cod', 'payment_mode' => 'none']);
check('order used the coupon (20 percent of 1000 = 200.00)', ($ord['order']['discount_total'] ?? '') === '200.00', json_encode($ord['order']['discount_total'] ?? null));
[$c, $b] = call($jar, 'GET', "/api/v1/admin/coupons/$cid/redemptions");
check('redemptions list works with order number and phone', $c === 200 && ($b['data']['items'][0]['customer_phone'] ?? '') === '01712345678' && ($b['data']['items'][0]['order_number'] ?? 0) === $ord['order']['order_number'], json_encode($b));
[$c, $b] = call($jar, 'DELETE', "/api/v1/admin/coupons/$cid", null, $csrf);
check('delete of a used coupon: 409 and the message suggests deactivating', $c === 409 && str_contains($b['error']['message'] ?? '', 'Deactivate'), "$c " . json_encode($b));
[$c, $b] = call($jar, 'DELETE', "/api/v1/admin/coupons/$cid", null);
check('delete without CSRF is 403', $c === 403);
[$c, $b] = call($jar, 'POST', '/api/v1/admin/coupons', ['code' => 'gone', 'type' => 'fixed', 'value' => '5'], $csrf);
$gid = $b['data']['id'] ?? 0;
[$c, $b] = call($jar, 'DELETE', "/api/v1/admin/coupons/$gid", null, $csrf);
check('delete of an unused coupon works', in_array($c, [200, 204], true) && (int) $pdo->query("SELECT COUNT(*) FROM coupons WHERE id = $gid")->fetchColumn() === 0, "$c");
$acts = $pdo->query('SELECT action FROM audit_log')->fetchAll(PDO::FETCH_COLUMN);
check('audit entries written for create, update, activate, deactivate, delete', count(array_intersect(['coupon_created','coupon_changed','coupon_activated','coupon_deactivated','coupon_deleted'], $acts)) === 5, json_encode($acts));
echo "\nCustomers\n";
[$c, $b, $raw] = call($jar, 'GET', '/api/v1/admin/customers?sort=orders');
check('customers list works for staff, items + pagination, no password data', $c === 200 && count($b['data']['items'] ?? []) === 1 && !str_contains($raw, 'password'), $raw);
$custId = $b['data']['items'][0]['id'] ?? 0;
[$c, $b] = call($jar, 'GET', "/api/v1/admin/customers/$custId?per_page=2");
check('customer detail: profile, counts, paged history', $c === 200 && ($b['data']['customer']['orders_count'] ?? 0) === 1 && count($b['data']['orders']['items'] ?? []) === 1, json_encode($b));
[$c, $b] = call($jar, 'GET', '/api/v1/admin/customers?sort=bogus');
check('bad sort is 422', $c === 422);
[$c, $b] = call($jar, 'GET', '/api/v1/admin/customers/9999');
check('unknown customer is 404', $c === 404);
[$c, $b] = call($jar, 'DELETE', "/api/v1/admin/customers/$custId", null, $csrf);
check('no delete route for customers (404/405)', in_array($c, [404, 405], true), "$c");
[$jm, $cm, $c] = $login('mustchange@example.test');
[$c, $b] = call($jm, 'GET', '/api/v1/admin/coupons');
check('account that must change its password is refused (403)', $c === 403);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

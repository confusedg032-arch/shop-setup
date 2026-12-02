<?php
declare(strict_types=1);

// Run: php private/tests/dashboard_live_test.php
// Starts PHP's built-in web server with the REAL front controller on a SQLite file, then talks to it with curl.
// Task 13, HTTP side of the dashboard: no login = 401, staff and owner = 200, bad range = 422, no customer contact details in the answer.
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
$dbFile = sys_get_temp_dir() . '/dashboard-live-' . bin2hex(random_bytes(4)) . '.sqlite';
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
MysqlToSqlite::apply($pdo, [$m . '0200_create_admin_users.sql', $m . '0201_create_login_attempts.sql', $m . '0202_create_audit_log.sql', $m . '0400_create_categories.sql', $m . '0401_create_products.sql', $m . '0402_create_product_options.sql', $m . '0403_create_product_option_values.sql', $m . '0404_create_product_images.sql', $m . '0405_create_product_variants.sql', $m . '0406_create_variant_option_values.sql', $m . '0407_create_stock_movements.sql', $m . '0500_create_orders.sql', $m . '0501_create_order_items.sql', $m . '0502_create_order_events.sql', $m . '0503_create_order_flags.sql', $m . '0504_add_orders_source_facts.sql', $m . '1501_add_cost_fields.sql', $m . '0602_create_customers.sql', $m . '1300_add_orders_dashboard_index.sql', $m . '1301_add_customers_created_index.sql']);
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
$anon = tempnam(sys_get_temp_dir(), 'j');
[$c, $b] = call($anon, 'GET', '/api/v1/admin/dashboard');
check('no login: 401 unauthenticated', $c === 401 && ($b['error']['code'] ?? '') === 'unauthenticated', "$c");
[$c, $b] = call($anon, 'GET', '/api/v1/admin/dashboard?range=30d');
check('no login with a range: still 401', $c === 401);

[$jar, $csrf, $c] = $login('staff@example.test');
check('staff can sign in', $c === 200);
foreach (['', '?range=today', '?range=7d', '?range=30d'] as $q) {
    [$c, $b, $raw, $hdr] = call($jar, 'GET', '/api/v1/admin/dashboard' . $q);
    check("staff GET dashboard$q: 200 and the standard envelope", $c === 200 && ($b['ok'] ?? false) === true && isset($b['data']['cards']['orders'], $b['data']['sales_chart'], $b['data']['getting_started']), "$c " . substr($raw, 0, 200));
}
[$c, $b, $raw, $hdr] = call($jar, 'GET', '/api/v1/admin/dashboard?range=30d');
check('3 orders of 1000.00 each (500.00 x 2): orders 3, revenue 3000.00 (they were just made, so they are today)', ($b['data']['cards']['orders']['value'] ?? -1) === 3 && ($b['data']['cards']['revenue']['value'] ?? '') === '3000.00', json_encode($b['data']['cards'] ?? null));
check('the answer is not cached and is noindex', stripos($hdr, 'no-store') !== false && stripos($hdr, 'noindex') !== false);
check('no phone number, address, token or password in the answer', !str_contains($raw, '01712345678') && !str_contains($raw, 'Road 1') && !str_contains($raw, 'public_token') && !str_contains($raw, 'password'));
check('staff see addresses only for pages they may open', array_key_exists('href', $b['data']['getting_started']['items'][0]) && $b['data']['getting_started']['items'][0]['href'] === null && ($b['data']['needs_attention']['items'][0]['href'] ?? '') === '/orders?status=new');
[$c, $b] = call($jar, 'GET', '/api/v1/admin/dashboard?range=year');
check('bad range: 422 validation_failed with a range field', $c === 422 && isset($b['error']['fields']['range']), "$c");
[$c, $b] = call($jar, 'POST', '/api/v1/admin/dashboard', ['x' => 1], $csrf);
check('the route is read only (POST is refused)', $c === 404 || $c === 405, "$c");

[$jar2, $csrf2, $c] = $login('owner@example.test');
[$c, $b] = call($jar2, 'GET', '/api/v1/admin/dashboard?range=7d');
check('owner: 200 and addresses for every page', $c === 200 && ($b['data']['getting_started']['items'][0]['href'] ?? '') === '/settings', "$c");
[$jar3, , $c] = $login('mustchange@example.test');
[$c, $b] = call($jar3, 'GET', '/api/v1/admin/dashboard');
check('an account that must change its password gets 403, not data', $c === 403, "$c");

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

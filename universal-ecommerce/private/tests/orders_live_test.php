<?php
declare(strict_types=1);

// Run: php private/tests/orders_live_test.php
// Starts PHP's built-in web server with the REAL front controller on a SQLite file, then talks to it with curl.
// Covers the HTTP side of task 05: no login = 401, no CSRF header = 403, staff can use the API, answer shapes, CSV download.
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
$dbFile = sys_get_temp_dir() . '/orders-live-' . bin2hex(random_bytes(4)) . '.sqlite';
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
MysqlToSqlite::apply($pdo, [$m . '0200_create_admin_users.sql', $m . '0201_create_login_attempts.sql', $m . '0202_create_audit_log.sql', $m . '0400_create_categories.sql', $m . '0401_create_products.sql', $m . '0402_create_product_options.sql', $m . '0403_create_product_option_values.sql', $m . '0404_create_product_images.sql', $m . '0405_create_product_variants.sql', $m . '0406_create_variant_option_values.sql', $m . '0407_create_stock_movements.sql', $m . '0500_create_orders.sql', $m . '0501_create_order_items.sql', $m . '0502_create_order_events.sql', $m . '0503_create_order_flags.sql', $m . '0504_add_orders_source_facts.sql', $m . '1501_add_cost_fields.sql']);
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
[$c, $b] = call(tempnam(sys_get_temp_dir(), 'j'), 'GET', '/api/v1/no-such-route');
check('server is up and the real front controller answers in the JSON envelope', $c === 404 && ($b['ok'] ?? null) === false, "status $c");

echo "\nNo login\n";
$anon = tempnam(sys_get_temp_dir(), 'j');
foreach ([['GET', '/api/v1/admin/orders'], ['GET', '/api/v1/admin/orders/1'], ['GET', '/api/v1/admin/orders/export'], ['GET', '/api/v1/admin/orders/1/slip'],
    ['POST', '/api/v1/admin/orders/1/status'], ['POST', '/api/v1/admin/orders/1/payment'], ['POST', '/api/v1/admin/orders/1/note'], ['PATCH', '/api/v1/admin/orders/1']] as [$mth, $path]) {
    [$c, $b] = call($anon, $mth, $path, $mth === 'GET' ? null : ['status' => 'confirmed']);
    check("$mth $path without login is 401 unauthenticated", $c === 401 && ($b['error']['code'] ?? '') === 'unauthenticated', "$c " . json_encode($b));
}

echo "\nStaff account\n";
[$jar, $csrf, $c] = $login('staff@example.test');
check('staff can sign in', $c === 200 && strlen($csrf) > 20);
[$c, $b, $raw, $hdr] = call($jar, 'GET', '/api/v1/admin/orders?per_page=2');
check('staff list works: 200, envelope, items + pagination + status_counts', $c === 200 && ($b['ok'] ?? false) === true && count($b['data']['items'] ?? []) === 2 && ($b['data']['pagination']['total'] ?? 0) === 3 && ($b['data']['status_counts']['new'] ?? 0) === 3, $raw);
check('list is not cached and is noindex', stripos($hdr, 'no-store') !== false && stripos($hdr, 'noindex') !== false);
check('list item has no secrets or token', !str_contains($raw, 'public_token') && !str_contains($raw, 'password'));
[$c, $b] = call($jar, 'GET', '/api/v1/admin/orders?status=bogus');
check('bad filter is 422 validation_failed with field', $c === 422 && isset($b['error']['fields']['status']));
[$c, $b] = call($jar, 'GET', "/api/v1/admin/orders/{$o1['id']}");
check('staff detail: items and timeline', $c === 200 && count($b['data']['items'] ?? []) === 1 && ($b['data']['events'][0]['type'] ?? '') === 'created' && ($b['data']['next_statuses'] ?? []) === ['confirmed', 'cancelled']);
[$c, $b] = call($jar, 'GET', '/api/v1/admin/orders/9999');
check('unknown order is 404 not_found', $c === 404 && ($b['error']['code'] ?? '') === 'not_found');
[$c, $b] = call($jar, 'GET', "/api/v1/admin/orders/{$o1['id']}/slip");
check('slip data: shop name from settings and amount to collect', $c === 200 && ($b['data']['shop_name'] ?? '') === 'Live Test Shop' && ($b['data']['amount_to_collect'] ?? '') === '1000.00', json_encode($b));

echo "\nCSRF\n";
$before = $pdo->query("SELECT order_status FROM orders WHERE id = {$o1['id']}")->fetchColumn();
foreach ([['POST', "/api/v1/admin/orders/{$o1['id']}/status", ['status' => 'confirmed']], ['POST', "/api/v1/admin/orders/{$o1['id']}/payment", ['payment_status' => 'paid', 'note' => 'x']],
    ['POST', "/api/v1/admin/orders/{$o1['id']}/note", ['note' => 'x']], ['PATCH', "/api/v1/admin/orders/{$o1['id']}", ['area' => 'X']]] as [$mth, $path, $body]) {
    [$c, $b] = call($jar, $mth, $path, $body);
    check("$mth $path without the CSRF header is 403 csrf_invalid", $c === 403 && ($b['error']['code'] ?? '') === 'csrf_invalid', "$c");
    [$c, $b] = call($jar, $mth, $path, $body, 'wrong-token-value');
    check("$mth $path with a wrong token is 403 csrf_invalid", $c === 403 && ($b['error']['code'] ?? '') === 'csrf_invalid', "$c");
}
check('nothing changed after the refused requests', $pdo->query("SELECT order_status FROM orders WHERE id = {$o1['id']}")->fetchColumn() === $before && (int) $pdo->query('SELECT COUNT(*) FROM order_events WHERE event_type <> \'created\'')->fetchColumn() === 0);

echo "\nWrites with the token\n";
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o1['id']}/status", ['status' => 'confirmed', 'note' => 'Called customer'], $csrf);
check('status change works: 200 and new status', $c === 200 && ($b['data']['order_status'] ?? '') === 'confirmed' && ($b['data']['events'][1]['admin_name'] ?? '') === 'Staff User', json_encode($b));
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o1['id']}/status", ['status' => 'delivered'], $csrf);
check('skipping a step is 409 invalid_transition', $c === 409 && ($b['error']['code'] ?? '') === 'invalid_transition', "$c " . json_encode($b));
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o1['id']}/payment", ['payment_status' => 'paid'], $csrf);
check('payment change without a note is 422 with a field error', $c === 422 && isset($b['error']['fields']['note']));
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o1['id']}/payment", ['payment_status' => 'pending_verification', 'reference' => 'TX778899', 'note' => 'Waiting for statement'], $csrf);
check('payment change works', $c === 200 && ($b['data']['payment_status'] ?? '') === 'pending_verification');
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o1['id']}/note", ['note' => 'Fragile'], $csrf);
check('internal note works', $c === 200 && ($b['data']['admin_note'] ?? '') === 'Fragile');
[$c, $b] = call($jar, 'PATCH', "/api/v1/admin/orders/{$o1['id']}", ['area' => 'Uttara', 'total' => '1'], $csrf);
check('edit details works and ignores a sent total', $c === 200 && ($b['data']['area'] ?? '') === 'Uttara' && ($b['data']['total'] ?? '') === '1000.00');
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o3['id']}/status", ['status' => 'cancelled'], $csrf);
check('cancel works and stock comes back (20 - 6 + 2 = 16)', $c === 200 && (int) $pdo->query('SELECT stock_quantity FROM products WHERE id = 1')->fetchColumn() === 16, "$c");
[$c, $b] = call($jar, 'POST', "/api/v1/admin/orders/{$o3['id']}/status", ['status' => 'cancelled'], $csrf);
check('cancel again is refused and stock stays 16', $c === 409 && (int) $pdo->query('SELECT stock_quantity FROM products WHERE id = 1')->fetchColumn() === 16);
[$c, $b] = call($jar, 'DELETE', "/api/v1/admin/orders/{$o1['id']}", null, $csrf);
check('there is no way to delete an order over HTTP', in_array($c, [404, 405], true) && (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 3, "$c");

echo "\nCSV over HTTP\n";
[$c, , $raw, $hdr] = call($jar, 'GET', '/api/v1/admin/orders/export', null, null, true);
check('export: 200, text/csv, attachment, row count header', $c === 200 && stripos($hdr, 'text/csv') !== false && stripos($hdr, 'attachment; filename="orders-') !== false && stripos($hdr, 'X-Export-Rows: 3') !== false, $hdr);
check('export body starts with BOM and header row, has 3 data rows', str_starts_with($raw, "\xEF\xBB\xBF\"Order number\"") && count(array_filter(explode("\r\n", $raw))) === 4);
check("export: a customer named =cmd|calc comes out as '=cmd|calc", str_contains($raw, "\"'=cmd|calc\"") && !str_contains($raw, ",\"=cmd"));
[$c, , $raw] = call($jar, 'GET', '/api/v1/admin/orders/export?status=cancelled', null, null, true);
check('export respects the filter (only the cancelled order)', $c === 200 && count(array_filter(explode("\r\n", $raw))) === 2);
[$c, $b] = call($jar, 'GET', '/api/v1/admin/orders/export?from=nope');
check('export with a bad filter is a normal JSON 422', $c === 422 && isset($b['error']['fields']['from']));

echo "\nOwner and forced password change\n";
[$jarO, $csrfO, $c] = $login('owner@example.test');
[$c, $b] = call($jarO, 'GET', '/api/v1/admin/orders');
check('owner can use the orders API too', $c === 200);
[$jarM, , $c] = $login('mustchange@example.test');
[$c, $b] = call($jarM, 'GET', '/api/v1/admin/orders');
check('an account that must change its password gets 403 password_change_required', $c === 403 && ($b['error']['code'] ?? '') === 'password_change_required', "$c");

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
$cleanup();
exit($fails === 0 ? 0 : 1);

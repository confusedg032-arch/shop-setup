<?php
declare(strict_types=1);

// Task 04 HTTP checks against a real PHP web server (php -S) with the real routes, Guard, CSRF and sessions.
//   php private/tests/catalog_http_test.php
// The server uses a SQLite copy of the schema (see support/TestDb.php). Apache .htaccess rules are NOT exercised.
if (PHP_SAPI !== 'cli') {
    exit;
}
$src = dirname(__DIR__, 2);
require $src . '/private/app/bootstrap.php';
require $src . '/private/app/Auth/bootstrap.php';
require __DIR__ . '/support/TestDb.php';
require __DIR__ . '/support/img.php';

$fails = 0;
function check(string $n, bool $ok, string $x = ''): void
{
    global $fails;
    echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok || $x === '' ? '' : " ($x)") . "\n";
    $fails += $ok ? 0 : 1;
}

// copy of the tree so sessions/uploads do not touch the real one
$root = sys_get_temp_dir() . '/shop-http-' . bin2hex(random_bytes(4));
mkdir($root);
exec('cp -r ' . escapeshellarg($src . '/private') . ' ' . escapeshellarg($root . '/private') . ' && cp -r ' . escapeshellarg($src . '/public_html') . ' ' . escapeshellarg($root . '/public_html'));
file_put_contents($root . '/private/.env', "APP_ENV=\"development\"\nAPP_URL=\"http://127.0.0.1\"\nAPP_KEY=\"" . base64_encode(random_bytes(32)) . "\"\nDB_HOST=\"x\"\nDB_PORT=\"3306\"\nDB_NAME=\"x\"\nDB_USER=\"x\"\nDB_PASSWORD=\"\"\n");
$idx = (string) file_get_contents($root . '/public_html/api/index.php');
$idx = str_replace('\\App\\Http\\Kernel::handle();', "require_once \$private . '/tests/support/TestDb.php';\n\\App\\Core\\App::useForTesting(TestDb::open(" . var_export($root . '/test.sqlite', true) . "));\n\\App\\Http\\Kernel::handle();", $idx);
file_put_contents($root . '/public_html/api/index.php', $idx);
@mkdir($root . '/private/storage/sessions', 0700, true);
@mkdir($root . '/private/storage/logs', 0700, true);
$dbFile = $root . '/test.sqlite';
$pdo = TestDb::open($dbFile);
$pdo->exec('CREATE TABLE schema_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
(new App\Core\Migrator($pdo, TestDb::translatedDir($src . '/private/migrations')))->run();
\App\Core\App::useForTesting($pdo);
App\Auth\Users::insert('Owner', 'owner@example.test', 'Owner-pass-12345', 'owner', false);
App\Auth\Users::insert('Staff', 'staff@example.test', 'Staff-pass-12345', 'staff', false);

$port = random_int(20000, 40000);
$proc = proc_open(['php', '-S', "127.0.0.1:$port", $root . '/private/tests/support/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $root . '/server.log', 'w']], $pipes,
    $root, ['SHOP_TEST_ROOT' => $root, 'SHOP_TEST_DB' => $dbFile, 'PATH' => getenv('PATH')]);
register_shutdown_function(static function () use ($proc, $root) {
    proc_terminate($proc);
    exec('rm -rf ' . escapeshellarg($root));
});
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port)) {
        break;
    }
    usleep(100000);
}

function call(string $jar, string $method, string $path, $body = null, ?string $csrf = null, bool $multipart = false): array
{
    global $base;
    $ch = curl_init($base . $path);
    $h = ['Accept: application/json'];
    if (!$multipart) {
        $h[] = 'Content-Type: application/json';
    }
    if ($csrf !== null) {
        $h[] = 'X-CSRF-Token: ' . $csrf;
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $body : json_encode($body));
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($raw, true) ?? [], $raw];
}
function login(string $jar, string $email, string $pw): string
{
    [$c, $b] = call($jar, 'POST', '/api/v1/auth/login', ['email' => $email, 'password' => $pw]);
    return (string) ($b['data']['csrf_token'] ?? '');
}

$none = tempnam(sys_get_temp_dir(), 'j');
if (getenv('DEBUG_HTTP')) { [$c, , $raw] = call($none, 'GET', '/api/v1/admin/products'); echo $raw, "\n", @file_get_contents($root . '/server.log'), @implode("\n", array_map('file_get_contents', glob($root . '/private/storage/logs/*.log'))), "\n"; }
echo "\nAuthentication and CSRF\n";
foreach ([['GET', '/api/v1/admin/products'], ['GET', '/api/v1/admin/categories'], ['POST', '/api/v1/admin/products'], ['GET', '/api/v1/admin/stock/low'], ['POST', '/api/v1/admin/products/1/images']] as [$m, $p]) {
    [$c, $b] = call($none, $m, $p, $m === 'POST' ? [] : null);
    check("$m $p without login gives 401", $c === 401 && ($b['error']['code'] ?? '') === 'unauthenticated', (string) $c);
}
$jar = tempnam(sys_get_temp_dir(), 'o');
$csrf = login($jar, 'owner@example.test', 'Owner-pass-12345');
check('owner login works', $csrf !== '');
[$c, $b] = call($jar, 'POST', '/api/v1/admin/categories', ['name' => 'Tops']);
check('POST without the CSRF header gives 403 csrf_invalid', $c === 403 && ($b['error']['code'] ?? '') === 'csrf_invalid', (string) $c);
[$c, $b] = call($jar, 'POST', '/api/v1/admin/categories', ['name' => 'Tops'], 'wrong-token');
check('POST with a wrong CSRF token gives 403', $c === 403);
foreach ([['PATCH', '/api/v1/admin/products/1', []], ['DELETE', '/api/v1/admin/products/1', null], ['PUT', '/api/v1/admin/products/1/variants', []], ['POST', '/api/v1/admin/products/1/stock', []], ['POST', '/api/v1/admin/products/1/images', []]] as [$m, $p, $bd]) {
    [$c] = call($jar, $m, $p, $bd);
    check("$m $p without CSRF gives 403", $c === 403, (string) $c);
}
[$c, $b] = call($jar, 'POST', '/api/v1/admin/categories', ['name' => 'Tops'], $csrf);
check('category create (owner)', $c === 201 && $b['data']['slug'] === 'tops', (string) $c);
$catId = $b['data']['id'];

echo "\nStaff account\n";
$sj = tempnam(sys_get_temp_dir(), 's');
$scsrf = login($sj, 'staff@example.test', 'Staff-pass-12345');
check('staff login works', $scsrf !== '');
[$c, $b] = call($sj, 'POST', '/api/v1/admin/products', ['name' => 'Staff Tee', 'price' => '250', 'category_id' => $catId, 'stock_quantity' => 4, 'status' => 'published'], $scsrf);
check('staff can create a product', $c === 201 && $b['data']['slug'] === 'staff-tee', (string) $c . substr(json_encode($b), 0, 200));
$pid = $b['data']['id'];
[$c, $b] = call($sj, 'GET', '/api/v1/admin/products?search=staff&per_page=5');
check('staff can list with search; answer shape', $c === 200 && isset($b['data']['items'], $b['data']['pagination']['total_pages']) && count($b['data']['items']) === 1);
[$c, $b] = call($sj, 'GET', "/api/v1/admin/products/$pid");
check('staff can get one product with options, variants, images', $c === 200 && array_key_exists('options', $b['data']) && array_key_exists('variants', $b['data']) && array_key_exists('images', $b['data']));
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/stock", ['change' => 3, 'reason' => 'manual', 'note' => 'Delivery'], $scsrf);
check('stock adjust', $c === 200 && $b['data']['quantity_after'] === 7);
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/stock", ['change' => -50, 'reason' => 'manual', 'note' => 'x'], $scsrf);
check('stock below zero: 422 with a field error', $c === 422 && isset($b['error']['fields']['change']));
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/stock", ['change' => 1, 'reason' => 'manual', 'note' => ''], $scsrf);
check('stock adjust needs a note', $c === 422 && isset($b['error']['fields']['note']));
[$c, $b] = call($sj, 'PUT', "/api/v1/admin/products/$pid/variants", ['options' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => [['values' => ['S'], 'stock_quantity' => 2]]], $scsrf);
check('variants endpoint', $c === 200 && count($b['data']['variants']) === 2);
[$c, $b] = call($sj, 'GET', '/api/v1/admin/stock/low');
check('low stock endpoint', $c === 200 && isset($b['data']['items']));
[$c, $b] = call($sj, 'POST', '/api/v1/admin/products', ['name' => '', 'price' => '-1'], $scsrf);
check('validation answer: 422 validation_failed with fields', $c === 422 && $b['error']['code'] === 'validation_failed' && isset($b['error']['fields']['name'], $b['error']['fields']['price']));
[$c, $b] = call($sj, 'GET', '/api/v1/admin/users');
check('staff still cannot use admin users (403)', $c === 403);
[$c, $b] = call($sj, 'GET', '/api/v1/admin/products/999999');
check('unknown product: 404 envelope', $c === 404 && $b['ok'] === false);

echo "\nUpload through HTTP\n";
$tmp = Img::tmp(Img::photo(2000, 1200), 'My Holiday.jpg');
$post = ['image' => new CURLFile($tmp, 'image/jpeg', 'My Holiday.jpg'), 'alt_text' => 'Front view'];
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/images", $post, $scsrf, true);
check('multipart upload accepted (201)', $c === 201 && $b['data']['is_primary'] === true && $b['data']['alt_text'] === 'Front view', (string) $c . substr(json_encode($b), 0, 200));
$urls = $b['data']['urls'] ?? [];
$imgId = $b['data']['id'] ?? 0;
foreach ($urls as $k => $u) {
    $raw = (string) @file_get_contents($base . $u);
    check("$k picture is served as an image", strlen($raw) > 100 && str_starts_with((string) (getimagesizefromstring($raw)['mime'] ?? ''), 'image/') && !str_contains($u, 'Holiday'));
}
$noise = imagecreatetruecolor(1000, 1000);
for ($y = 0; $y < 1000; $y += 2) { for ($x = 0; $x < 1000; $x += 2) { imagesetpixel($noise, $x, $y, random_int(0, 0xFFFFFF)); imagesetpixel($noise, $x + 1, $y, random_int(0, 0xFFFFFF)); } }
ob_start(); imagejpeg($noise, null, 90); $nj = (string) ob_get_clean();
$mb = strlen($nj) / 1048576;
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/images", ['image' => new CURLFile(Img::tmp($nj, 'noise.jpg'), 'image/jpeg', 'noise.jpg')], $scsrf, true);
check(sprintf('a valid %.1f MB photo (over the 1 MB JSON limit) is accepted', $mb), ($mb > 1.2 && $mb < 5) ? $c === 201 : true, (string) $c . substr(json_encode($b), 0, 120) . " size=$mb");
$php = Img::tmp('<?php echo "x";', 'evil.jpg');
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/images", ['image' => new CURLFile($php, 'image/jpeg', 'evil.jpg')], $scsrf, true);
check('PHP renamed .jpg rejected over HTTP (422, field image)', $c === 422 && isset($b['error']['fields']['image']));
$big = Img::tmp(Img::photo(300, 300) . str_repeat("\0", 5347737), 'big.jpg');
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/images", ['image' => new CURLFile($big, 'image/jpeg', 'big.jpg')], $scsrf, true);
check('5.1 MB file rejected over HTTP', $c === 422, (string) $c . substr(json_encode($b), 0, 160));
[$c, $b] = call($sj, 'POST', "/api/v1/admin/products/$pid/images", [], $scsrf, true);
check('no file: clear 422', $c === 422 && isset($b['error']['fields']['image']));
[$c, $b] = call($sj, 'PATCH', "/api/v1/admin/products/$pid/images/$imgId", ['alt_text' => 'Changed'], $scsrf);
check('alt text edit', $c === 200 && $b['data']['alt_text'] === 'Changed');
[$c, $b] = call($sj, 'DELETE', "/api/v1/admin/products/$pid/images/$imgId", null, $scsrf);
check('delete photo', $c === 200);
check('files gone after delete', @file_get_contents($base . ($urls['large'] ?? '/x')) === false);

echo "\nAudit log\n";
$acts = $pdo->query('SELECT action FROM audit_log')->fetchAll(PDO::FETCH_COLUMN);
foreach (['category_created', 'product_created', 'stock_adjusted', 'product_changed'] as $a) {
    check("audit has $a", in_array($a, $acts, true));
}
[$c] = call($sj, 'DELETE', "/api/v1/admin/products/$pid", null, $scsrf);
[$c2] = call($owner = $jar, 'DELETE', "/api/v1/admin/categories/$catId", null, $csrf);
$acts = $pdo->query('SELECT action FROM audit_log')->fetchAll(PDO::FETCH_COLUMN);
check('product delete and category delete are audited', $c === 200 && $c2 === 200 && in_array('product_deleted', $acts, true) && in_array('category_deleted', $acts, true), "$c $c2");
$d = (string) $pdo->query("SELECT group_concat(detail, ' | ') FROM audit_log")->fetchColumn();
check('audit text has no secrets', !str_contains($d, 'pass') && !str_contains($d, 'token'));

echo $fails === 0 ? "\nAll HTTP checks passed\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

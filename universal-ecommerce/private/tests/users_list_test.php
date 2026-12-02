<?php
declare(strict_types=1);

// Run: php private/tests/users_list_test.php
// Task 15 Part A. Starts PHP's built-in server with the REAL front controller on a SQLite file and checks
// GET /api/v1/admin/users: search (q), sort and dir, literal wildcards, 422 for unknown sort, 403 for staff, 401 without login.
// Writes a temporary private/.env (fake values) if none exists and removes it afterwards. Never touches a real database.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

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
$dbFile = sys_get_temp_dir() . '/users-list-' . bin2hex(random_bytes(4)) . '.sqlite';
$sessDir = dirname(__DIR__) . '/storage/sessions';
$server = null;
$startedAt = time() - 1;
register_shutdown_function(function () use (&$server, $envFile, $madeEnv, $dbFile, $sessDir, $startedAt) {
    foreach (glob($sessDir . '/sess_*') ?: [] as $f) { if (filemtime($f) >= $startedAt) { @unlink($f); } }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if ($madeEnv) { @unlink($envFile); }
    @unlink($dbFile);
});

$pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$m = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$m . '0200_create_admin_users.sql', $m . '0201_create_login_attempts.sql', $m . '0202_create_audit_log.sql']);
$pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT \'general\', updated_by INTEGER, created_at TEXT, updated_at TEXT)');

$pw = 'Live-Test-pass-123';
$hash = \App\Auth\Passwords::hash($pw);
// name, email, role, last_login_at, created_at
$rows = [
    ['Zara Owner', 'owner@example.test', 'owner', '2026-11-20 10:00:00', '2026-01-01 00:00:00'],
    ['Bilal Staff', 'bilal@example.test', 'staff', null, '2026-02-01 00:00:00'],
    ['Amina Staff', 'amina@example.test', 'staff', '2026-11-22 09:00:00', '2026-03-01 00:00:00'],
    ['100% Real', 'percent@example.test', 'staff', '2026-11-01 00:00:00', '2026-04-01 00:00:00'],
    ['Under_score', 'under@example.test', 'staff', null, '2026-05-01 00:00:00'],
    ['Plain Name', 'plain@example.test', 'staff', null, '2026-06-01 00:00:00'],
    ['Bang! Name', 'bang@example.test', 'staff', null, '2026-07-01 00:00:00'],
];
$ins = $pdo->prepare('INSERT INTO admin_users (name, email, password_hash, role, last_login_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)');
foreach ($rows as [$n, $e, $r, $l, $c]) { $ins->execute([$n, $e, $hash, $r, $l, $c, $c]); }
// a staff account that signs in (staff@ is separate so the list data above stays fixed)
$ins->execute(['Signer Staff', 'staff@example.test', $hash, 'staff', null, '2026-08-01 00:00:00', '2026-08-01 00:00:00']);

$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/support/live_router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', sys_get_temp_dir() . '/users-list-server.err', 'w']], $p, null, ['LIVE_DB' => $dbFile, 'PATH' => (string) getenv('PATH')]);
$base = "http://127.0.0.1:$port";
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

function call(string $jar, string $method, string $path, ?array $body = null, ?string $csrf = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $h = ['Accept: application/json'];
    if ($body !== null) { $h[] = 'Content-Type: application/json'; }
    if ($csrf !== null) { $h[] = 'X-CSRF-Token: ' . $csrf; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $text = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($text, true) ?? [], $text];
}
$login = function (string $email) use ($pw): array {
    $jar = tempnam(sys_get_temp_dir(), 'j');
    [$c, $b] = call($jar, 'POST', '/api/v1/auth/login', ['email' => $email, 'password' => $pw]);
    return [$jar, $b['data']['csrf_token'] ?? '', $c];
};
$names = fn(array $b): array => array_map(fn($u) => $u['name'], $b['data']['items'] ?? []);
$list = function (string $jar, string $qs) use ($names): array {
    [$c, $b, $raw] = call($jar, 'GET', '/api/v1/admin/users' . $qs);
    return [$c, $b, $names($b), $raw];
};

echo "Users list: search and sort ($base)\n";
$anon = tempnam(sys_get_temp_dir(), 'j');
[$c, $b] = call($anon, 'GET', '/api/v1/admin/users');
check('no login is 401', $c === 401 && ($b['error']['code'] ?? '') === 'unauthenticated', "$c");

[$sj, , $sc] = $login('staff@example.test');
check('staff can sign in', $sc === 200);
[$c, $b] = call($sj, 'GET', '/api/v1/admin/users');
check('staff gets 403 forbidden on the list', $c === 403 && ($b['error']['code'] ?? '') === 'forbidden', "$c");
[$c] = call($sj, 'GET', '/api/v1/admin/users?q=amina&sort=name&dir=desc');
check('staff gets 403 even with q and sort', $c === 403, "$c");

[$oj, $ocsrf, $oc] = $login('owner@example.test');
check('owner can sign in', $oc === 200 && strlen($ocsrf) > 20);
// Signing in stamps last_login_at with the real clock; pin both signed-in accounts to fixed times so the sort checks are exact.
$pdo->exec("UPDATE admin_users SET last_login_at = '2026-11-20 10:00:00' WHERE email = 'owner@example.test'");
$pdo->exec("UPDATE admin_users SET last_login_at = '2026-11-23 08:00:00' WHERE email = 'staff@example.test'");

[$c, $b, $n] = $list($oj, '');
check('default list keeps the shape and returns everyone (oldest first)', $c === 200 && count($n) === 8 && $n[0] === 'Zara Owner' && ($b['data']['pagination']['total'] ?? 0) === 8 && isset($b['data']['pagination']['page'], $b['data']['pagination']['per_page'], $b['data']['pagination']['total_pages']), json_encode($n));
check('items never contain a password hash', !str_contains(json_encode($b), 'password_hash') && !str_contains(json_encode($b), '$argon') && !str_contains(json_encode($b), '$2y$'));

[$c, $b, $n] = $list($oj, '?q=amina');
check('q finds by name', $c === 200 && $n === ['Amina Staff'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=BILAL@');
check('q finds by email, case-insensitively', $c === 200 && $n === ['Bilal Staff'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=zzzz');
check('q with no match gives an empty list and total 0', $c === 200 && $n === [] && ($b['data']['pagination']['total'] ?? -1) === 0);
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('  amina  '));
check('q is trimmed', $n === ['Amina Staff'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=');
check('empty q means no filter', count($n) === 8);

// wildcard characters are literal
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('%'));
check('q "%" matches only the name with a real percent sign', $n === ['100% Real'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('_'));
check('q "_" matches only the name with a real underscore', $n === ['Under_score'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('!'));
check('q "!" (the escape character) matches only the real exclamation mark', $n === ['Bang! Name'], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('a%a'));
check('q "a%a" does not act as a pattern', $n === [], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode('P_ain'));
check('q "P_ain" does not act as a single-character pattern', $n === [], json_encode($n));
[$c, $b, $n] = $list($oj, '?q=' . rawurlencode("x' OR '1'='1"));
check('quotes in q are harmless', $c === 200 && $n === []);
[$c] = call($oj, 'GET', '/api/v1/admin/users?q[]=a');
check('q sent as an array does not crash', $c === 200, "$c");

// sorting
[$c, $b, $n] = $list($oj, '?sort=name&dir=asc');
check('sort=name asc', $c === 200 && $n === ['100% Real', 'Amina Staff', 'Bang! Name', 'Bilal Staff', 'Plain Name', 'Signer Staff', 'Under_score', 'Zara Owner'], json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=name&dir=desc');
check('sort=name desc', $n[0] === 'Zara Owner' && $n[7] === '100% Real', json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=email&dir=asc');
check('sort=email asc', $n === ['Amina Staff', 'Bang! Name', 'Bilal Staff', 'Zara Owner', '100% Real', 'Plain Name', 'Signer Staff', 'Under_score'], json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=last_login&dir=desc');
check('sort=last_login desc: newest sign-in first, never-signed-in last (ties by id)', $n === ['Signer Staff', 'Amina Staff', 'Zara Owner', '100% Real', 'Bang! Name', 'Plain Name', 'Under_score', 'Bilal Staff'], json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=last_login&dir=asc');
check('sort=last_login asc: never-signed-in first (they count as oldest), newest last', $n === ['Bilal Staff', 'Under_score', 'Plain Name', 'Bang! Name', '100% Real', 'Zara Owner', 'Amina Staff', 'Signer Staff'], json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=created&dir=desc');
check('sort=created desc', $n[0] === 'Signer Staff' && $n[7] === 'Zara Owner', json_encode($n));
[$c, $b, $n] = $list($oj, '?sort=created');
check('dir defaults to asc', $n[0] === 'Zara Owner', json_encode($n));
[$c, $b, $n] = $list($oj, '?dir=desc');
check('sort defaults to created', $n[0] === 'Signer Staff', json_encode($n));

// paging is stable with ties (five accounts have no sign-in)
$seen = [];
for ($pg = 1; $pg <= 4; $pg++) {
    [$c, $b, $n] = $list($oj, "?sort=last_login&dir=asc&page=$pg&per_page=2");
    $seen = array_merge($seen, $n);
}
check('paging through ties shows every account exactly once', count($seen) === 8 && count(array_unique($seen)) === 8, json_encode($seen));
[$c, $b, $n] = $list($oj, '?q=staff&per_page=2&page=2&sort=name');
check('q + sort + paging together: total counts all matches (3 names contain \"staff\")', ($b['data']['pagination']['total'] ?? 0) === 3 && count($n) === 1 && ($b['data']['pagination']['total_pages'] ?? 0) === 2, json_encode($b['data']['pagination'] ?? []));

// bad values
foreach (['sort=password_hash', 'sort=id', 'sort=name%3Bdrop', 'sort=', 'sort[]=name', 'sort=NAME'] as $qs) {
    [$c, $b] = call($oj, 'GET', '/api/v1/admin/users?' . $qs);
    check("unknown sort ($qs) is 422 with a field error on sort", $c === 422 && ($b['error']['code'] ?? '') === 'validation_failed' && isset($b['error']['fields']['sort']), "$c " . json_encode($b['error'] ?? []));
}
[$c, $b] = call($oj, 'GET', '/api/v1/admin/users?sort=name&dir=sideways');
check('unknown dir is 422 with a field error on dir', $c === 422 && isset($b['error']['fields']['dir']), "$c");

echo $fails === 0 ? "\nAll passed\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

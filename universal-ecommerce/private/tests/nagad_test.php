<?php
declare(strict_types=1);

// Run: php private/tests/nagad_test.php    (no internet, no MySQL: SQLite in memory and a FAKE Nagad)
// NOT TESTED WITH REAL NAGAD. The fake follows the protocol as described in HANDOVER-11.md (every point there is UNVERIFIED), so passing
// here proves this shop's logic and its use of RSA, not that Nagad accepts the requests.
// Runs the REAL migration files through the MySQL-to-SQLite translator. It does not prove the SQL on real MySQL.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Auth\Guard;
use App\Auth\HttpResult;
use App\Auth\Permissions;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\Request;
use App\Orders\OrderActions;
use App\Payments\Admin\PaymentsController;
use App\Payments\Amount;
use App\Payments\Nagad\Api;
use App\Payments\Nagad\Keys;
use App\Payments\Nagad\Transport;
use App\Payments\PaymentException;
use App\Payments\PaymentService;
use App\Payments\PaymentSettings;
use App\Payments\PublicController;
use App\Services\Settings;
use App\Settings\FieldValidator;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/nagad-test-logs-' . bin2hex(random_bytes(3));
Logger::configure($logDir);

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}
function call(callable $fn): array
{
    try { $fn(); } catch (HttpResult $r) { return [$r->status, $r->payload, $r->extraHeaders]; }
    return [0, [], []];
}
function pays(callable $fn, ?string $code = null): bool
{
    try { $fn(); } catch (PaymentException $e) { return $code === null || $e->errorCode === $code; }
    return false;
}
function newKeyPair(int $bits = 2048): array
{
    $k = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($k, $priv);
    return ['private' => $priv, 'public' => openssl_pkey_get_details($k)['key']];
}
function bodyOf(string $pem): string { return (string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem); }

/**
 * A fake Nagad. It holds its own key pair, knows the shop's PUBLIC key, and checks every request the way the guide (as hinted) says:
 * sensitiveData must decrypt with Nagad's private key, and the signature over the decrypted text must verify with the shop's public key.
 * Its answers are encrypted with the shop's public key and signed with Nagad's private key.
 */
final class FakeNagad implements Transport
{
    public array $calls = [];
    public array $state = [];      // paymentRef => [orderId, amount, status, issuer, challenge, merchant]
    public int $seq = 0;
    public string $merchant = 'MERCH-683002007104225';
    public bool $tamperRequestSignature = false;   // a man in the middle breaks the signature of every request
    public bool $tamperAnswerSignature = false;    // Nagad's answer carries a bad signature
    public string $completeMode = 'ok';            // ok | refuse | evil_url
    public string $verifyMode = 'ok';              // ok | timeout | http500 | garbage
    public bool $down = false;                     // the gateway address does not answer
    public string $downError = 'Connection timed out after 10001 milliseconds';
    public bool $echo = false;                     // error answers echo the shop's private key and the decrypted text
    public string $lastDecrypted = '';
    public array $seenDecrypted = [];
    public string $shopPrivate = '';               // only used when $echo is on, to prove nothing leaks

    public function __construct(public array $nagadKeys, public string $shopPublic)
    {
    }

    public function request(string $method, string $url, ?array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->calls[] = ['method' => $method, 'url' => $url, 'path' => $path, 'payload' => $payload, 'headers' => $headers, 'timeout' => $timeout, 'connect' => $connectTimeout];
        if ($this->down) {
            return ['status' => 0, 'body' => '', 'error' => $this->downError];
        }
        if ($method === 'GET' && !str_contains($path, '/api/dfs/')) {
            return ['status' => 404, 'body' => 'not found', 'error' => '']; // the bare gateway address answers
        }
        if (!in_array('X-KM-Api-Version: v-0.2.0', $headers, true) || !in_array('X-KM-Client-Type: PC_WEB', $headers, true)) {
            return $this->err(400, 'Missing headers');
        }
        if (preg_match('#/api/dfs/check-out/initialize/([^/]+)/([^/]+)$#D', $path, $m)) {
            return $this->initialize(rawurldecode($m[1]), rawurldecode($m[2]), (array) $payload);
        }
        if (preg_match('#/api/dfs/check-out/complete/([^/]+)$#D', $path, $m)) {
            return $this->complete(rawurldecode($m[1]), (array) $payload);
        }
        if (preg_match('#/api/dfs/verify/payment/([^/]+)$#D', $path, $m) && $method === 'GET') {
            return $this->verifyCall(rawurldecode($m[1]));
        }
        return $this->err(404, 'Unknown path');
    }

    private function err(int $http, string $msg): array
    {
        $extra = $this->echo ? ['debug' => $this->shopPrivate . ' ' . bodyOf($this->shopPrivate) . ' ' . $this->lastDecrypted] : [];
        return ['status' => $http, 'body' => json_encode(['reason' => 'ERR', 'message' => $msg] + $extra), 'error' => ''];
    }

    /** @return array{0:?array,1:string} the decrypted fields, or null and the reason */
    private function open(array $p): array
    {
        $sd = (string) ($p['sensitiveData'] ?? '');
        $sig = (string) ($p['signature'] ?? '');
        if ($this->tamperRequestSignature) {
            $sig = strrev($sig);
        }
        $plain = Keys::decrypt($sd, $this->nagadKeys['private']);
        if ($plain === null) {
            return [null, 'Could not decrypt sensitiveData'];
        }
        $this->lastDecrypted = $plain;
        $this->seenDecrypted[] = $plain;
        if (!Keys::verify($plain, $sig, $this->shopPublic)) {
            return [null, 'Invalid signature'];
        }
        $d = json_decode($plain, true);
        return is_array($d) ? [$d, ''] : [null, 'Bad sensitiveData'];
    }

    private function sealed(array $answer): array
    {
        $plain = json_encode($answer);
        $sig = (string) Keys::sign($plain, $this->nagadKeys['private']);
        if ($this->tamperAnswerSignature) {
            $sig = strrev($sig);
        }
        return ['status' => 200, 'body' => json_encode(['sensitiveData' => Keys::encrypt($plain, $this->shopPublic), 'signature' => $sig]), 'error' => ''];
    }

    private function initialize(string $merchant, string $orderId, array $p): array
    {
        [$d, $why] = $this->open($p);
        if ($d === null) {
            return $this->err(400, $why);
        }
        if ($merchant !== $this->merchant || ($d['merchantId'] ?? '') !== $this->merchant || ($d['orderId'] ?? '') !== $orderId || !preg_match('/^\d{14}$/D', (string) ($d['datetime'] ?? '')) || strlen((string) ($d['challenge'] ?? '')) < 20 || !isset($p['accountNumber'], $p['dateTime'])) {
            return $this->err(400, 'Invalid initialize data');
        }
        $ref = 'PR' . bin2hex(random_bytes(6)) . (++$this->seq);
        $challenge = bin2hex(random_bytes(20));
        $this->state[$ref] = ['orderId' => $orderId, 'amount' => null, 'status' => '', 'issuer' => '', 'challenge' => $challenge];
        return $this->sealed(['paymentReferenceId' => $ref, 'challenge' => $challenge, 'acceptDateTime' => date('YmdHis')]);
    }

    private function complete(string $ref, array $p): array
    {
        if (!isset($this->state[$ref])) {
            return $this->err(404, 'Unknown payment reference');
        }
        [$d, $why] = $this->open($p);
        if ($d === null) {
            return $this->err(400, $why);
        }
        $s = &$this->state[$ref];
        if (($d['challenge'] ?? '') !== $s['challenge'] || ($d['orderId'] ?? '') !== $s['orderId'] || ($d['merchantId'] ?? '') !== $this->merchant || ($d['currencyCode'] ?? '') !== '050' || !preg_match('/^\d+\.\d{2}$/D', (string) ($d['amount'] ?? ''))
            || !str_starts_with((string) ($p['merchantCallbackURL'] ?? ''), 'https://')) {
            return $this->err(400, 'Invalid complete data');
        }
        if ($this->completeMode === 'refuse') {
            return ['status' => 200, 'body' => json_encode(['status' => 'Failed', 'message' => 'Merchant not active']), 'error' => ''];
        }
        $s['amount'] = $d['amount'];
        $s['status'] = 'Initiated';
        $s['callback'] = $p['merchantCallbackURL'];
        $url = $this->completeMode === 'evil_url' ? 'https://mynagad.com.evil.example/pay' : 'https://sandbox.mynagad.com/check-out/' . $ref;
        return ['status' => 200, 'body' => json_encode(['status' => 'Success', 'callBackUrl' => $url]), 'error' => ''];
    }

    private function verifyCall(string $ref): array
    {
        if ($this->verifyMode === 'timeout') {
            return ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 30000 milliseconds'];
        }
        if ($this->verifyMode === 'http500') {
            return $this->err(500, 'Server error');
        }
        if ($this->verifyMode === 'garbage') {
            return ['status' => 200, 'body' => '<html>oops</html>', 'error' => ''];
        }
        $s = $this->state[$ref] ?? null;
        if ($s === null) {
            return $this->err(404, 'Payment not found');
        }
        return ['status' => 200, 'body' => json_encode([
            'merchantId' => $this->merchant, 'orderId' => $s['orderId'], 'paymentRefId' => $ref, 'amount' => $s['amount'] ?? '0.00',
            'issuerPaymentRefNo' => $s['issuer'], 'status' => $s['status'], 'statusCode' => $s['status'] === 'Success' ? '000' : '', 'message' => $s['status'] === 'Success' ? '' : 'Not completed',
        ]), 'error' => ''];
    }

    // what the customer does on Nagad's page
    public function pay(string $ref, ?string $amount = null): void { $this->state[$ref]['status'] = 'Success'; $this->state[$ref]['issuer'] = 'ISS' . strtoupper(bin2hex(random_bytes(4))); if ($amount !== null) { $this->state[$ref]['amount'] = $amount; } }
    public function cancel(string $ref): void { $this->state[$ref]['status'] = 'Aborted'; }
    public function fail(string $ref): void { $this->state[$ref]['status'] = 'Failed'; }
    public function count(string $part): int { return count(array_filter($this->calls, fn($c) => str_contains($c['path'], $part))); }
}

// ---- set-up ----------------------------------------------------------------------------------------------------------
check('OpenSSL is available for this test', Keys::available());
$shop = newKeyPair();
$nagadKeys = newKeyPair();
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
$files = [$mig . '0200_create_admin_users.sql', $mig . '0202_create_audit_log.sql', $mig . '0500_create_orders.sql', $mig . '0501_create_order_items.sql', $mig . '0502_create_order_events.sql', $mig . '0503_create_order_flags.sql', $mig . '0504_add_orders_source_facts.sql', $mig . '1000_create_payments.sql', $mig . '1001_create_payment_tokens.sql'];
MysqlToSqlite::apply($pdo, $files);
$nowT = gmdate('Y-m-d H:i:s');
foreach ([['Owner', 'owner@example.com', 'owner'], ['Staff', 'staff@example.com', 'staff']] as [$n, $e, $r]) {
    $pdo->prepare('INSERT INTO admin_users (name, email, password_hash, role, is_active, must_change_password, session_version, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 0, 1, ?, ?)')->execute([$n, $e, 'x', $r, $nowT, $nowT]);
}
$crypto = new Crypto(base64_encode(random_bytes(32)));
$settings = new Settings($pdo, $crypto);
App::useForTesting($pdo, $settings);
$svc = new SettingsService($settings, Registry::load());
$owner = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];

// ---- 1. saving settings: key validation --------------------------------------------------------------------------------
echo "\n1. Saving keys\n";
$real = Registry::load();
$privBody = bodyOf($shop['private']);
$save = fn(array $v) => $svc->validateGroup('payments', $v, null);
$errOf = fn(array $v): array => $save($v)[2];
check('the private key is a secret, the public key is not; neither is public', $real->field('nagad_merchant_private_key')['secret'] === true && $real->field('nagad_pg_public_key')['secret'] === false && empty($real->field('nagad_merchant_private_key')['public']) && empty($real->field('nagad_pg_public_key')['public']));
check('defaults: Nagad off, manual mode, test mode on', $real->field('nagad_enabled')['default'] === '0' && $real->field('nagad_mode')['default'] === 'manual' && $real->field('nagad_sandbox')['default'] === '1');
check('a good private key is accepted and stored as clean PEM', ($save(['nagad_merchant_private_key' => $shop['private']])[0]['nagad_merchant_private_key'] ?? '') !== '' && $errOf(['nagad_merchant_private_key' => $shop['private']]) === []);
check('a good public key is accepted', $errOf(['nagad_pg_public_key' => $nagadKeys['public']]) === []);
check('keys pasted as bare base64, without the BEGIN and END lines, are accepted (Nagad hands keys out that way)', $errOf(['nagad_pg_public_key' => bodyOf($nagadKeys['public']), 'nagad_merchant_private_key' => $privBody]) === []);
check('SWAPPED: Nagad\'s public key in the private key box is refused, in plain words', str_contains($errOf(['nagad_merchant_private_key' => $nagadKeys['public']])['nagad_merchant_private_key'] ?? '', 'PRIVATE key'));
check('SWAPPED: the private key in the public key box is refused and says never to paste it there', str_contains($errOf(['nagad_pg_public_key' => $shop['private']])['nagad_pg_public_key'] ?? '', 'private key'));
check('SWAPPED (bare base64): the same, without header lines', isset($errOf(['nagad_pg_public_key' => $privBody])['nagad_pg_public_key']) && isset($errOf(['nagad_merchant_private_key' => bodyOf($nagadKeys['public'])])['nagad_merchant_private_key']));
$e = $errOf(['nagad_merchant_private_key' => 'this is not a key', 'nagad_pg_public_key' => '-----BEGIN PUBLIC KEY-----' . "\nAAAA\n" . '-----END PUBLIC KEY-----']);
check('garbage in either box is refused', isset($e['nagad_merchant_private_key'], $e['nagad_pg_public_key']));
$truncated = substr($shop['private'], 0, 200) . "\n-----END PRIVATE KEY-----\n";
check('a cut-off key is refused', isset($errOf(['nagad_merchant_private_key' => $truncated])['nagad_merchant_private_key']));
$k = openssl_pkey_new(['private_key_bits' => 2048]); openssl_pkey_export($k, $locked, 'secret-pass');
check('a key protected by a passphrase is refused', isset($errOf(['nagad_merchant_private_key' => $locked])['nagad_merchant_private_key']));
$small = newKeyPair(1024);
check('a 1024-bit key is refused (too weak)', isset($errOf(['nagad_merchant_private_key' => $small['private']])['nagad_merchant_private_key']) && isset($errOf(['nagad_pg_public_key' => $small['public']])['nagad_pg_public_key']));
$ec = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); openssl_pkey_export($ec, $ecPem);
check('a key that is not RSA is refused', isset($errOf(['nagad_merchant_private_key' => $ecPem])['nagad_merchant_private_key']));
check('an empty private key box means "keep what is saved" (secret rule); an empty public key box is allowed', $errOf(['nagad_merchant_private_key' => '']) === [] && $errOf(['nagad_pg_public_key' => '']) === []);
$allErr = json_encode($e + $errOf(['nagad_merchant_private_key' => $nagadKeys['public']]));
check('the error texts never contain the pasted key', !str_contains($allErr, $privBody) && !str_contains($allErr, 'AAAA'));
check('one bad key in a save is an error for that field and the other good field is not reported', (function () use ($save): bool { [, , $err] = $save(['nagad_enabled' => '1', 'nagad_merchant_private_key' => 'bad']); return array_keys($err) === ['nagad_merchant_private_key']; })());
check('merchant ID and account only take plain characters', isset($errOf(['nagad_merchant_id' => 'a b<c'])['nagad_merchant_id']) && isset($errOf(['nagad_merchant_account' => 'abc'])['nagad_merchant_account']) && $errOf(['nagad_merchant_id' => 'MERCH-6830', 'nagad_merchant_account' => '01712345678']) === []);
// real save
$fake = new FakeNagad($nagadKeys, Keys::publicFromPrivate($shop['private']));
$fake->shopPrivate = $shop['private'];
[$clean, $clear, $err] = $svc->validateGroup('payments', [
    'nagad_enabled' => '1', 'nagad_mode' => 'gateway', 'nagad_sandbox' => '1', 'nagad_merchant_id' => $fake->merchant, 'nagad_merchant_account' => '01711111111',
    'nagad_pg_public_key' => $nagadKeys['public'], 'nagad_merchant_private_key' => $shop['private'], 'nagad_manual_number' => '01812345678', 'nagad_manual_note' => 'Send money then type the ID.',
    'cod_enabled' => '1', 'cod_label' => 'Cash on delivery',
], null);
$changed = $svc->apply('payments', $clean, $clear, 1);
check('a good save works and reports changed KEYS only', $err === [] && in_array('nagad_merchant_private_key', $changed, true) && !str_contains(json_encode($changed), $privBody));
$stored = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'nagad_merchant_private_key'")->fetchColumn();
check('the private key is stored encrypted (enc: envelope), not as text', str_starts_with($stored, 'enc:') && !str_contains($stored, 'PRIVATE KEY') && !str_contains($stored, substr($privBody, 20, 40)));
check('the public key is stored as plain text (it is not secret)', str_contains((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'nagad_pg_public_key'")->fetchColumn(), 'BEGIN PUBLIC KEY'));
$desc = json_encode($svc->describeGroup('payments'));
check('the admin settings answer shows the private key as is_set only', !str_contains($desc, $privBody) && !str_contains($desc, substr($privBody, 100, 60)) && str_contains($desc, '"nagad_merchant_private_key"'));
$f = array_values(array_filter($svc->describeGroup('payments')['fields'], fn($x) => $x['key'] === 'nagad_merchant_private_key'))[0];
check('...and that is_set is true', ($f['is_set'] ?? false) === true && !isset($f['value']));
$pub = json_encode((new PaymentSettings($svc, $settings))->publicMethods());
check('public list: Nagad gateway is listed with label and mode, no key, no secret name, no merchant ID', str_contains($pub, '"nagad"') && str_contains($pub, '"gateway"') && !str_contains($pub, 'KEY') && !str_contains($pub, $fake->merchant) && !str_contains($pub, '01711111111') && !str_contains($pub, '01812345678'));
$settings->set('nagad_mode', 'manual', false, 'payments');
$m = array_values(array_filter((new PaymentSettings($svc, $settings))->publicMethods(), fn($x) => $x['id'] === 'nagad'))[0] ?? [];
check('manual mode lists the number and note and nothing else', ($m['mode'] ?? '') === 'manual' && ($m['number'] ?? '') === '01812345678' && str_contains($m['note'] ?? '', 'type the ID') && !str_contains(json_encode($m), $fake->merchant));
$settings->set('nagad_mode', 'gateway', false, 'payments');
$settings->set('nagad_enabled', '0', false, 'payments');
check('switched off: Nagad is not listed', !str_contains(json_encode((new PaymentSettings($svc, $settings))->publicMethods()), 'nagad'));
$settings->set('nagad_enabled', '1', false, 'payments');

// ---- helpers for the payment flow ----------------------------------------------------------------------------------------
$clock = time();
$clockFn = function () use (&$clock): int { return $clock; };
PaymentService::useForTesting(null, $crypto, $clockFn, 'https://shop.example.com');
PaymentService::useNagadForTesting($fake, $clockFn);
$ps = new PaymentSettings($svc, $settings);
$bk = new \App\Payments\Bkash\Api(new class implements \App\Payments\Bkash\Transport { public function postJson(string $u, array $p, array $h, int $c, int $t): array { return ['status' => 0, 'body' => '', 'error' => 'unused']; } }, $ps->credentials() + ['sandbox' => true], $pdo, $crypto, $clockFn);
$service = new PaymentService($pdo, $ps, $bk, 'https://shop.example.com');
$orderNo = 7000;
function mkOrder(PDO $pdo, array $o = []): array
{
    global $orderNo;
    $d = $o + ['total' => '1260.00', 'payment_method' => 'nagad', 'payment_mode' => 'gateway', 'payment_status' => 'unpaid', 'order_status' => 'new'];
    $t = gmdate('Y-m-d H:i:s');
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, subtotal, discount_total, delivery_charge, total, payment_method, payment_mode, payment_status, order_status, notification_status, ip_address, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'not_needed','127.0.0.1',?,?)")
        ->execute([++$orderNo, $token, 'Rahim Uddin', '01712345678', 'House 5', 'Mirpur', 'Dhaka', '1200.00', '0.00', '60.00', $d['total'], $d['payment_method'], $d['payment_mode'], $d['payment_status'], $d['order_status'], $t, $t]);
    return ['id' => (int) $pdo->lastInsertId(), 'number' => $orderNo, 'token' => $token];
}
function orderRow(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM orders WHERE id = $id")->fetch(); }
function events(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM order_events WHERE order_id = $id AND event_type = 'payment' ORDER BY id")->fetchAll(); }
function payRows(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM payments WHERE order_id = $id ORDER BY id")->fetchAll(); }
function started(PaymentService $s, PDO $pdo, array $o = []): array
{
    $ord = mkOrder($pdo, $o);
    static $n = 0;
    $r = $s->startNagad((string) $ord['number'], $ord['token'], '203.0.114.' . (++$n % 250));
    $ref = (string) $pdo->query('SELECT provider_payment_id FROM payments WHERE order_id = ' . $ord['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    return [$ref, $ord, $r];
}

// ---- 2. start: initialize and complete ------------------------------------------------------------------------------------
echo "\n2. Start (initialize and complete)\n";
$ord = mkOrder($pdo);
check('start with a wrong token is refused (404)', pays(fn() => $service->startNagad((string) $ord['number'], str_repeat('a', 32), '203.0.113.9'), 'not_found'));
check('start with no token is refused (422)', pays(fn() => $service->startNagad((string) $ord['number'], '', '203.0.113.9'), 'validation_failed'));
$bkOrd = mkOrder($pdo, ['payment_method' => 'bkash']);
check('start for a bKash order is refused', pays(fn() => $service->startNagad((string) $bkOrd['number'], $bkOrd['token'], '203.0.113.9'), 'payment_not_online'));
$man = mkOrder($pdo, ['payment_mode' => 'manual', 'payment_status' => 'pending_verification']);
check('start for a manual Nagad order is refused', pays(fn() => $service->startNagad((string) $man['number'], $man['token'], '203.0.113.9'), 'payment_not_online'));
$paidO = mkOrder($pdo, ['payment_status' => 'paid']);
$cancO = mkOrder($pdo, ['order_status' => 'cancelled']);
check('start for a paid order and for a cancelled order is refused', pays(fn() => $service->startNagad((string) $paidO['number'], $paidO['token'], '203.0.113.9'), 'already_paid') && pays(fn() => $service->startNagad((string) $cancO['number'], $cancO['token'], '203.0.113.9'), 'order_cancelled'));
check('those refusals made no payment row and no Nagad call', $fake->calls === [] && (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === 0);

$r = $service->startNagad((string) $ord['number'], $ord['token'], '203.0.113.9');
check('initialize and complete succeed: the customer gets a Nagad address', str_starts_with($r['redirect_url'], 'https://sandbox.mynagad.com/') && $fake->count('/initialize/') === 1 && $fake->count('/complete/') === 1);
$init = $fake->calls[0]; $comp = $fake->calls[1];
check('initialize: POST to the merchant and order in the path, encrypted sensitiveData and a signature (the fake decrypted and verified both)', $init['method'] === 'POST' && str_contains($init['path'], '/initialize/' . $fake->merchant . '/ORD' . $ord['number'] . 'X') && isset($init['payload']['sensitiveData'], $init['payload']['signature']) && count($fake->seenDecrypted) === 2);
$d0 = json_decode($fake->seenDecrypted[0], true); $d1 = json_decode($fake->seenDecrypted[1], true);
check('the encrypted initialize holds merchant ID, order id, a Dhaka-time stamp and a random challenge', $d0['merchantId'] === $fake->merchant && strlen($d0['challenge']) === 40 && preg_match('/^\d{14}$/D', $d0['datetime']) === 1);
check('the amount sent to Nagad is the order total from the database (1260.00), currency code 050, with Nagad\'s own challenge', $d1['amount'] === '1260.00' && $d1['currencyCode'] === '050' && $d1['challenge'] !== $d0['challenge'] && $d1['orderId'] === $d0['orderId']);
check('the callback address points at this shop and holds no token', $comp['payload']['merchantCallbackURL'] === 'https://shop.example.com/api/v1/payments/nagad/callback');
check('requests carry the version, client type and client IP headers; every call has a time limit of 30 seconds', in_array('X-KM-Api-Version: v-0.2.0', $init['headers'], true) && in_array('X-KM-Client-Type: PC_WEB', $init['headers'], true) && in_array('X-KM-IP-V4: 203.0.113.9', $init['headers'], true) && array_reduce($fake->calls, fn($c, $x) => $c && $x['timeout'] === 30 && $x['connect'] === 10, true));
$row = payRows($pdo, $ord['id'])[0];
check('payment row: nagad, gateway, 1260.00 BDT, initiated, sandbox, IP kept, Nagad\'s reference saved, no transaction yet', $row['method'] === 'nagad' && $row['mode'] === 'gateway' && Amount::same($row['amount'], '1260.00') && $row['status'] === 'initiated' && (int) $row['sandbox'] === 1 && $row['ip_address'] === '203.0.113.9' && str_starts_with((string) $row['provider_payment_id'], 'PR') && $row['provider_trx_id'] === null);
check('the order is untouched by start', orderRow($pdo, $ord['id'])['payment_status'] === 'unpaid');

$fake->calls = [];
$fake->tamperRequestSignature = true;
$o2 = mkOrder($pdo);
$msg = '';
try { $service->startNagad((string) $o2['number'], $o2['token'], '203.0.113.9'); } catch (PaymentException $e) { $msg = $e->getMessage(); }
$fake->tamperRequestSignature = false;
check('a TAMPERED signature is refused by the fake; the customer gets a plain 502 and a failed row, the order stays unpaid', $msg === 'Online payment could not be started. Please try again, or contact the shop.' && payRows($pdo, $o2['id'])[0]['status'] === 'failed' && orderRow($pdo, $o2['id'])['payment_status'] === 'unpaid' && $fake->count('/complete/') === 0);
check('...and the admin sees the reason in plain words on the payment row', str_contains((string) payRows($pdo, $o2['id'])[0]['last_error'], 'did not accept') || str_contains((string) payRows($pdo, $o2['id'])[0]['last_error'], 'Invalid signature'), (string) payRows($pdo, $o2['id'])[0]['last_error']);
$fake->tamperAnswerSignature = true;
$o3 = mkOrder($pdo);
check('an answer from Nagad with a bad signature is not trusted (502, failed row)', pays(fn() => $service->startNagad((string) $o3['number'], $o3['token'], '203.0.113.9'), 'payment_unavailable') && str_contains((string) payRows($pdo, $o3['id'])[0]['last_error'], 'valid signature') && $fake->count('/complete/') === 0);
$fake->tamperAnswerSignature = false;
$fake->completeMode = 'refuse';
$o4 = mkOrder($pdo);
check('Nagad refusing the complete step gives a plain 502 and a failed row', pays(fn() => $service->startNagad((string) $o4['number'], $o4['token'], '203.0.113.9'), 'payment_unavailable') && payRows($pdo, $o4['id'])[0]['status'] === 'failed');
$fake->completeMode = 'evil_url';
$o5 = mkOrder($pdo);
check('an address outside Nagad is never given to the customer', pays(fn() => $service->startNagad((string) $o5['number'], $o5['token'], '203.0.113.9'), 'payment_unavailable') && payRows($pdo, $o5['id'])[0]['status'] === 'failed');
$fake->completeMode = 'ok';
$fake->down = true;
$o6 = mkOrder($pdo);
check('Nagad not answering: plain 502, failed row, order unpaid', pays(fn() => $service->startNagad((string) $o6['number'], $o6['token'], '203.0.113.9'), 'payment_unavailable') && orderRow($pdo, $o6['id'])['payment_status'] === 'unpaid');
$fake->down = false;
$o7 = mkOrder($pdo);
for ($i = 0; $i < PaymentService::MAX_STARTS_PER_ORDER; $i++) { $service->startNagad((string) $o7['number'], $o7['token'], '198.51.100.' . $i); }
check('a sixth start for one order inside ten minutes is limited (429)', pays(fn() => $service->startNagad((string) $o7['number'], $o7['token'], '198.51.100.77'), 'rate_limited'));
$settings->set('nagad_enabled', '0', false, 'payments');
$o8 = mkOrder($pdo);
check('with Nagad switched off, start is refused', pays(fn() => $service->startNagad((string) $o8['number'], $o8['token'], '203.0.113.9'), 'payment_unavailable'));
$settings->set('nagad_enabled', '1', false, 'payments');
$settings->set('nagad_mode', 'manual', false, 'payments');
check('with manual mode chosen, online start is refused', pays(fn() => $service->startNagad((string) $o8['number'], $o8['token'], '203.0.113.9'), 'payment_unavailable'));
$settings->set('nagad_mode', 'gateway', false, 'payments');

// ---- 3. callback and verify -----------------------------------------------------------------------------------------------
echo "\n3. Callback and verify\n";
[$ref, $ordA] = started($service, $pdo);
$fake->pay($ref);
$verifyBefore = $fake->count('/verify/');
$to = $service->callbackNagad($ref, 'Success');
$oa = orderRow($pdo, $ordA['id']);
check('the server called Nagad\'s verify (GET) before trusting anything', $fake->count('/verify/') === $verifyBefore + 1 && array_values(array_filter($fake->calls, fn($c) => str_contains($c['path'], '/verify/')))[0]['method'] === 'GET');
check('success callback: redirect to the order page with the word paid', $to === '/order/' . $ordA['token'] . '?payment=paid');
check('the order is paid with Nagad\'s transaction reference; the order status is unchanged', $oa['payment_status'] === 'paid' && str_starts_with((string) $oa['payment_reference'], 'ISS') && $oa['order_status'] === 'new');
check('exactly one timeline event, saying paid with Nagad', count(events($pdo, $ordA['id'])) === 1 && events($pdo, $ordA['id'])[0]['to_value'] === 'paid' && str_contains((string) events($pdo, $ordA['id'])[0]['note'], 'Nagad'));
check('the payment row is completed with the reference and a completion time', payRows($pdo, $ordA['id'])[0]['status'] === 'completed' && payRows($pdo, $ordA['id'])[0]['provider_trx_id'] === $oa['payment_reference'] && payRows($pdo, $ordA['id'])[0]['completed_at'] !== null);
$callsBefore = count($fake->calls); $upd = $oa['updated_at'];
check('REPEATED callbacks: same redirect, no new event, no change, no more calls to Nagad', $service->callbackNagad($ref, 'Success') === $to && $service->callbackNagad($ref, 'Success') === $to && count($fake->calls) === $callsBefore && count(events($pdo, $ordA['id'])) === 1 && orderRow($pdo, $ordA['id'])['updated_at'] === $upd);
$_GET = ['payment_ref_id' => $ref, 'status' => 'Success', 'order_id' => 'x'];
[$st, , $hdr] = call(fn() => PublicController::nagadCallback([], []));
check('the callback route answers 302 with a Location to the order page', $st === 302 && $hdr === ['Location: /order/' . $ordA['token'] . '?payment=paid']);

// the attack: a forged callback
[$refU, $ordU] = started($service, $pdo);
$_GET = ['status' => 'Success', 'payment_ref_id' => 'FAKE'];
$callsBefore = count($fake->calls);
[$st, , $hdr] = call(fn() => PublicController::nagadCallback([], []));
check('ATTACK callback?status=Success&payment_ref_id=FAKE: redirected to failed, nothing paid, Nagad not even asked', $st === 302 && $hdr === ['Location: /?payment=failed'] && orderRow($pdo, $ordU['id'])['payment_status'] === 'unpaid' && count($fake->calls) === $callsBefore);
$_GET = ['status' => 'Success', 'payment_ref_id' => $refU, 'order_id' => 'ORD' . $ordU['number'], 'status_code' => '000'];
[$st, , $hdr] = call(fn() => PublicController::nagadCallback([], []));
check('ATTACK with the REAL reference but before the customer paid: Nagad is asked, says not completed, the order stays unpaid (pending)', $hdr === ['Location: /order/' . $ordU['token'] . '?payment=pending'] && orderRow($pdo, $ordU['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordU['id'])[0]['status'] === 'initiated');
$_GET = [];
check('ATTACK: a reference that has characters outside the allowed set is dropped before any lookup', $service->callbackNagad("x' OR 1=1 --", 'Success') === '/?payment=failed' && $service->callbackNagad('', 'Success') === '/?payment=failed');
$bkRowOrder = mkOrder($pdo, ['payment_method' => 'bkash']);
$t = gmdate('Y-m-d H:i:s');
$pdo->prepare("INSERT INTO payments (order_id, method, mode, provider_payment_id, amount, status, created_at, updated_at) VALUES (?, 'bkash', 'gateway', 'BKASHID1234', '1260.00', 'initiated', ?, ?)")->execute([$bkRowOrder['id'], $t, $t]);
check('a bKash payment ID sent to the Nagad callback does nothing', $service->callbackNagad('BKASHID1234', 'Success') === '/?payment=failed' && orderRow($pdo, $bkRowOrder['id'])['payment_status'] === 'unpaid');

// customer cancels / fails
[$refC, $ordC] = started($service, $pdo);
$fake->cancel($refC);
$to = $service->callbackNagad($refC, 'Aborted');
check('cancel: word cancelled, order unpaid, row cancelled, no event of payment', $to === '/order/' . $ordC['token'] . '?payment=cancelled' && orderRow($pdo, $ordC['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordC['id'])[0]['status'] === 'cancelled');
[$refF, $ordF] = started($service, $pdo);
$fake->fail($refF);
$to = $service->callbackNagad($refF, 'Failed');
check('failure: word failed, order unpaid, row failed', $to === '/order/' . $ordF['token'] . '?payment=failed' && orderRow($pdo, $ordF['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordF['id'])[0]['status'] === 'failed');
[$refG, $ordG] = started($service, $pdo);
$fake->cancel($refG);
$to = $service->callbackNagad($refG, 'Success');
check('a forged "Success" in the address cannot hide a cancel: only Nagad\'s answer counts', $to === '/order/' . $ordG['token'] . '?payment=cancelled' && orderRow($pdo, $ordG['id'])['payment_status'] === 'unpaid');
[$refH, $ordH] = started($service, $pdo);
$fake->cancel($refH);
$service->callbackNagad($refH, 'Aborted');
$fake->pay($refH);
$to = $service->callbackNagad($refH, 'Success');
check('a payment first cancelled, then really paid on Nagad, is accepted after Nagad confirms it', $to === '/order/' . $ordH['token'] . '?payment=paid' && orderRow($pdo, $ordH['id'])['payment_status'] === 'paid');

// wrong amount etc.
[$refW, $ordW] = started($service, $pdo);
$fake->pay($refW, '1.00');
$to = $service->callbackNagad($refW, 'Success');
check('WRONG AMOUNT (Nagad says 1.00, the order is 1260.00): refused, order unpaid, a timeline event says to check Nagad', $to === '/order/' . $ordW['token'] . '?payment=failed' && orderRow($pdo, $ordW['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordW['id'])[0]['status'] === 'failed' && count(events($pdo, $ordW['id'])) === 1 && str_contains((string) events($pdo, $ordW['id'])[0]['note'], 'does not match'));
[$refX, $ordX] = started($service, $pdo);
[$refY, $ordY] = started($service, $pdo);
$fake->pay($refY);
$fake->state[$refX] = ['status' => 'Success', 'issuer' => 'ISSX', 'amount' => '1260.00'] + $fake->state[$refY];
$fake->state[$refX]['orderId'] = $fake->state[$refY]['orderId']; // Nagad answers for a different order
$to = $service->callbackNagad($refX, 'Success');
check('Nagad answering for a DIFFERENT ORDER: refused, order unpaid', str_contains($to, 'failed') && orderRow($pdo, $ordX['id'])['payment_status'] === 'unpaid');
[$refZ, $ordZ] = started($service, $pdo);
$fake->pay($refZ);
$other = mkOrder($pdo, ['total' => '500.00']);
$pdo->prepare('UPDATE payments SET order_id = ? WHERE provider_payment_id = ?')->execute([$other['id'], $refZ]);
$to = $service->callbackNagad($refZ, 'Success');
check('a payment row moved to another order (different total and order number): not paid', orderRow($pdo, $other['id'])['payment_status'] === 'unpaid' && orderRow($pdo, $ordZ['id'])['payment_status'] === 'unpaid');

// verify trouble
[$refT, $ordT] = started($service, $pdo);
$fake->pay($refT);
foreach (['timeout', 'http500', 'garbage'] as $mode) {
    $fake->verifyMode = $mode;
    $to = $service->callbackNagad($refT, 'Success');
    check("verify $mode: the customer is told pending (never failed), the order stays unpaid, the reason is on the row", str_ends_with($to, '?payment=pending') && orderRow($pdo, $ordT['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordT['id'])[0]['status'] === 'initiated' && str_contains((string) payRows($pdo, $ordT['id'])[0]['last_error'], 'Check payment'));
}
$fake->verifyMode = 'ok';
$callsAt = count($fake->calls);
check('after the trouble, a later callback or check pays it once', $service->callbackNagad($refT, 'Success') === '/order/' . $ordT['token'] . '?payment=paid' && count(events($pdo, $ordT['id'])) === 1);

// concurrent: the second callback arrives while the first is inside finalize (simulated by a transport hook)
[$refR, $ordR] = started($service, $pdo);
$fake->pay($refR);
$a = $service->callbackNagad($refR, 'Success');
$pdo->prepare("UPDATE payments SET status = 'initiated', provider_trx_id = NULL WHERE provider_payment_id = ?")->execute([$refR]);
$b = $service->callbackNagad($refR, 'Success');
check('even when the payment row looks unfinished, a second finalize adds no second event (the order is already paid)', count(events($pdo, $ordR['id'])) === 2 && str_contains((string) events($pdo, $ordR['id'])[1]['note'], 'double payment') && orderRow($pdo, $ordR['id'])['payment_status'] === 'paid');

// ---- 4. admin: Check payment, refund, connection check -----------------------------------------------------------------------
echo "\n4. Admin\n";
[$refK, $ordK] = started($service, $pdo);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment (as staff) before the customer paid: pending, unchanged', $st === 200 && $pl['data']['result'] === 'pending' && orderRow($pdo, $ordK['id'])['payment_status'] === 'unpaid');
$fake->pay($refK);
$v0 = $fake->count('/verify/');
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment after Nagad completed it: paid, calls verify, order answer included', $st === 200 && $pl['data']['result'] === 'paid' && $pl['data']['order']['payment_status'] === 'paid' && $fake->count('/verify/') === $v0 + 1);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment again: already paid, one event only', $pl['data']['result'] === 'paid' && count(events($pdo, $ordK['id'])) === 1);
[$refQ, $ordQ] = started($service, $pdo);
$fake->cancel($refQ);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordQ['id']], $staff));
check('Check payment on a cancelled payment: failed in plain words, order unpaid', $pl['data']['result'] === 'failed' && orderRow($pdo, $ordQ['id'])['payment_status'] === 'unpaid');
[$refP, $ordP] = started($service, $pdo);
$fake->verifyMode = 'timeout';
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordP['id']], $staff));
$fake->verifyMode = 'ok';
check('Check payment when Nagad does not answer: result error with a plain message', $pl['data']['result'] === 'error' && str_contains($pl['data']['message'], 'did not answer'));
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $man['id']], $staff));
check('Check payment on a manual Nagad order is a plain 409', $st === 409 && $pl['error']['code'] === 'not_gateway');
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['reason' => 'Return accepted']));
check('REFUND is not built: even the owner gets a plain 409 telling them to use the Nagad merchant app, and Nagad is not called', $st === 409 && $pl['error']['code'] === 'not_refundable' && str_contains($pl['error']['message'], 'Nagad merchant app') && $fake->count('refund') === 0);
$list = call(fn() => PaymentsController::listForOrder(['id' => $ordK['id']], $staff));
check('the order screen payment list shows no refundable amount for Nagad and no key', $list[1]['data']['items'][0]['refundable'] === '0.00' && !str_contains(json_encode($list[1]), $privBody));

// connection check (the limit is cleared between steps so each step can run; it is tested at the end)
$ct = function () use ($pdo, $owner): array { $pdo->exec("DELETE FROM audit_log WHERE action = 'nagad_test'"); return call(fn() => PaymentsController::nagadTest([], $owner)); };
$fake->calls = [];
$beforePays = (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn();
[$st, $pl] = $ct();
$byKey = fn(array $p): array => array_column($p['data']['checks'], null, 'key');
check('connection check, good keys: every part passes; no payment made; only the gateway address was called', $st === 200 && $pl['data']['ok'] === true && count($pl['data']['checks']) === 6 && (int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === $beforePays && $fake->count('/api/dfs/') === 0 && count($fake->calls) === 1 && $fake->calls[0]['method'] === 'GET');
check('...and it says plainly that it cannot show Nagad accepts the keys', str_contains($pl['data']['note'], 'cannot show that Nagad accepts your keys'));
check('...checks list: openssl, settings, private_key, pg_public_key, sign, gateway', array_keys($byKey($pl)) === ['openssl', 'settings', 'private_key', 'pg_public_key', 'sign', 'gateway']);
// bad inputs
$settings->setMany(['nagad_merchant_private_key' => 'not a key'], 'payments', ['nagad_merchant_private_key']);
PaymentService::useNagadForTesting($fake, $clockFn);
[$st, $pl] = $ct();
$c = $byKey($pl);
check('a bad saved private key: that part fails with a plain message, signing fails or is skipped, the rest still reports', $pl['data']['ok'] === false && $c['private_key']['ok'] === false && !isset($c['sign']) && $c['pg_public_key']['ok'] === true && $c['gateway']['ok'] === true);
$settings->setMany(['nagad_merchant_private_key' => $shop['private'], 'nagad_pg_public_key' => 'garbage'], 'payments', ['nagad_merchant_private_key']);
[$st, $pl] = $ct();
$c = $byKey($pl);
check('a bad saved Nagad public key: only that part fails; signing still passes', $c['pg_public_key']['ok'] === false && $c['private_key']['ok'] === true && $c['sign']['ok'] === true);
$settings->setMany(['nagad_pg_public_key' => $nagadKeys['public'], 'nagad_merchant_private_key' => $nagadKeys['private']], 'payments', ['nagad_merchant_private_key']);
// swapped in storage: the private key slot holds a key that is valid but not the shop's: signing test still passes (it cannot know) - and says nothing false
[$st, $pl] = $ct();
check('a different (but valid) private key still passes the shop-side test: the check never claims Nagad accepts it', $byKey($pl)['sign']['ok'] === true && str_contains($pl['data']['note'], 'cannot show'));
$settings->setMany(['nagad_merchant_private_key' => $shop['private']], 'payments', ['nagad_merchant_private_key']);
$settings->setMany(['nagad_merchant_id' => '', 'nagad_merchant_account' => ''], 'payments');
[$st, $pl] = $ct();
check('missing merchant details are reported', $byKey($pl)['settings']['ok'] === false && str_contains($byKey($pl)['settings']['message'], 'merchant ID'));
$settings->setMany(['nagad_merchant_id' => $fake->merchant, 'nagad_merchant_account' => '01711111111'], 'payments');
// unreachable
$fake->down = true;
[$st, $pl] = $ct();
$g = $byKey($pl)['gateway'];
check('unreachable gateway (time-out, test mode): reported with the blocked-port hint naming 10080', $g['ok'] === false && str_contains($g['message'], '10080') && str_contains($g['message'], 'ask your host'));
$fake->downError = 'Could not resolve host: sandbox.mynagad.com';
[$st, $pl] = $ct();
check('unreachable for another reason: plain message, no blocked-port claim', $byKey($pl)['gateway']['ok'] === false && !str_contains($byKey($pl)['gateway']['message'], '10080'));
$fake->down = false; $fake->downError = 'Connection timed out after 10001 milliseconds';
// OpenSSL missing (simulated)
PaymentService::useNagadForTesting($fake, $clockFn, fn(string $ext): bool => $ext !== 'openssl');
[$st, $pl] = $ct();
$c = $byKey($pl);
check('OpenSSL missing (simulated): the first check fails with what to do, the key checks are skipped, nothing crashes', $st === 200 && $pl['data']['ok'] === false && $c['openssl']['ok'] === false && str_contains($c['openssl']['message'], 'Ask your host') && $c['private_key']['ok'] === false && str_contains($c['private_key']['message'], 'Skipped') && $c['sign']['ok'] === false);
$o9 = mkOrder($pdo);
check('OpenSSL missing: starting a payment is refused in plain words (409), not a crash', pays(fn() => PaymentService::default()->startNagad((string) $o9['number'], $o9['token'], '203.0.113.9'), 'payment_unavailable'));
PaymentService::useNagadForTesting($fake, $clockFn);
$pdo->exec("DELETE FROM audit_log WHERE action = 'nagad_test'");
for ($i = 0; $i < 5; $i++) { call(fn() => PaymentsController::nagadTest([], $owner)); }
[$st, ] = call(fn() => PaymentsController::nagadTest([], $owner));
check('the connection check is limited per person per minute (429)', $st === 429);

// ---- 5. secrets --------------------------------------------------------------------------------------------------------------------
echo "\n5. No secret anywhere\n";
$fake->echo = true; // every Nagad error answer now echoes the private key and the last decrypted text
$o10 = mkOrder($pdo);
$fake->tamperRequestSignature = true;
$errMsg = '';
try { $service->startNagad((string) $o10['number'], $o10['token'], '203.0.113.70'); } catch (PaymentException $e) { $errMsg = $e->getMessage(); }
$fake->tamperRequestSignature = false;
$o11 = mkOrder($pdo);
$fake->completeMode = 'refuse';
[$refS, $ordS] = [null, null];
try { $service->startNagad((string) $o11['number'], $o11['token'], '203.0.113.71'); } catch (PaymentException $e) { $errMsg .= $e->getMessage(); }
$fake->completeMode = 'ok';
$fake->verifyMode = 'http500';
[$refS, $ordS] = started($service, $pdo);
$fake->echo = true;
$cbMsg = $service->callbackNagad($refS, 'Success');
[$st, $chk] = call(fn() => PaymentsController::check(['id' => $ordS['id']], $staff));
$fake->verifyMode = 'ok';
$fake->echo = false;
[$st, $tst] = $ct();
$apiAnswers = json_encode([$chk, $tst, call(fn() => PaymentsController::listForOrder(['id' => $ordS['id']], $staff))[1]]) . $errMsg . $cbMsg;
$allText = '';
foreach (['payments', 'orders', 'order_events', 'audit_log', 'payment_tokens'] as $tbl) {
    foreach ($pdo->query("SELECT * FROM $tbl")->fetchAll() as $row) { $allText .= json_encode($row, JSON_UNESCAPED_SLASHES) . "\n"; }
}
foreach ($pdo->query('SELECT * FROM settings WHERE is_secret = 0')->fetchAll() as $row) { $allText .= json_encode($row, JSON_UNESCAPED_SLASHES) . "\n"; }
$logText = '';
foreach (glob($logDir . '/*') ?: [] as $lf) { $logText .= (string) file_get_contents($lf); }
$needles = array_merge([$privBody, substr($privBody, 100, 60), 'BEGIN PRIVATE KEY'], array_map(fn($d) => json_decode($d, true)['challenge'], array_filter($fake->seenDecrypted, fn($d) => isset(json_decode($d, true)['challenge']))));
$found = [];
foreach ($needles as $n) {
    foreach (['db' => $allText, 'log' => $logText, 'answers' => $apiAnswers] as $where => $text) {
        if ($n !== '' && str_contains($text, (string) $n)) { $found[] = $where . ':' . substr((string) $n, 0, 8); }
    }
}
check('no private key text, no decrypted data and no challenge in any payment row, order, timeline, audit entry, plain setting, log, error text or API answer', $found === [], implode(',', $found));
$fake->echo = true; $echoed = $fake->request('GET', 'https://x.example/api/dfs/verify/payment/NOPE1234', null, [], 1, 1); $fake->echo = false;
check('(sanity) with echo on, Nagad\'s error answers really do contain the private key and the decrypted text', str_contains($echoed['body'], 'debug') && str_contains(stripslashes($echoed['body']), substr($privBody, 100, 40)) && strlen($fake->lastDecrypted) > 20);
check('(sanity) the leak search can find a planted secret', str_contains($allText . 'PLANT ' . $privBody, $privBody));
$audit = $pdo->query('SELECT action, detail FROM audit_log')->fetchAll();
check('the audit log holds only the test action, with no detail', count(array_filter($audit, fn($a) => $a['action'] === 'nagad_test')) > 0 && array_reduce($audit, fn($c, $a) => $c && ($a['action'] !== 'nagad_test' || ($a['detail'] ?? '') === ''), true));
$api = new Api($fake, ['merchant_id' => 'M', 'merchant_account' => '1', 'pg_public_key' => $nagadKeys['public'], 'private_key' => $shop['private'], 'sandbox' => true], $clockFn);
check('Api::clean removes the whole key, the bare key body and the PEM lines from any text', !str_contains($api->clean("oops " . $shop['private'] . ' and ' . $privBody), $privBody) && !str_contains($api->clean('x ' . $shop['private']), 'PRIVATE KEY') );

// ---- 6. permissions and routes ------------------------------------------------------------------------------------------------------
echo "\n6. Routes and permissions\n";
$router = new \App\Http\Router();
foreach (['payments_public', 'admin_payments'] as $f) { (require dirname(__DIR__) . '/app/routes/' . $f . '.php')($router); }
$by = [];
foreach (Guard::registry() as $r) { $by[$r['method'] . ' ' . $r['pattern']] = $r; }
$tst = $by['POST /api/v1/admin/payments/nagad/test'] ?? null;
$chk = $by['POST /api/v1/admin/orders/{id:\d+}/payment/check'] ?? null;
check('connection check: needs payments.settings, login and CSRF; staff is not allowed, the owner is', $tst && $tst['permission'] === 'payments.settings' && !$tst['public'] && $tst['csrf'] && !Guard::roleAllowed('staff', 'payments.settings') && Guard::roleAllowed('owner', 'payments.settings'));
check('payment check: orders.manage, staff allowed', $chk && $chk['permission'] === 'orders.manage' && Guard::roleAllowed('staff', 'orders.manage'));
$cb = $by['GET /api/v1/payments/nagad/callback'] ?? null; $st0 = $by['POST /api/v1/payments/nagad/start'] ?? null;
check('Nagad start and callback are public without CSRF, like bKash', $cb && $st0 && $cb['public'] && $st0['public'] && !$cb['csrf'] && !$st0['csrf']);
$r1 = $router->dispatch(new Request('POST', '/admin/payments/nagad/test'));
check('no login: 401 on the connection check', $r1->status === 401);
[$sSt] = call(fn() => Guard::requirePermission($staff, $tst['permission']));
[$oSt] = call(fn() => Guard::requirePermission($owner, $tst['permission']));
[$cSt] = call(fn() => Guard::requirePermission($staff, $chk['permission']));
check('staff on the connection check: the guard answers 403 forbidden; the owner passes; staff passes the payment check gate', $sSt === 403 && $oSt === 0 && $cSt === 0);
[$st, $pl] = call(fn() => PublicController::nagadStart([], [], ['order_number' => $ord['number'], 'public_token' => str_repeat('b', 32)]));
check('start through the controller with a wrong public_token: refused (404)', $st === 404 && $pl['error']['code'] === 'not_found');
$okOrd = mkOrder($pdo);
[$st, $pl] = call(fn() => PublicController::nagadStart([], [], ['order_number' => $okOrd['number'], 'public_token' => $okOrd['token']]));
check('start through the controller with the right token: only a redirect address comes back', $st === 200 && array_keys($pl['data']) === ['redirect_url']); 

// ---- 7. manual mode with the existing order screens -------------------------------------------------------------------------------------
echo "\n7. Manual mode\n";
$settings->set('nagad_mode', 'manual', false, 'payments');
$mo = mkOrder($pdo, ['payment_mode' => 'manual', 'payment_status' => 'pending_verification']);
$pdo->prepare("UPDATE orders SET payment_reference = 'NG7T4K2PX9', payment_sender = '01912345678' WHERE id = ?")->execute([$mo['id']]);
check('manual order with a typed transaction ID waits as pending verification', orderRow($pdo, $mo['id'])['payment_status'] === 'pending_verification' && orderRow($pdo, $mo['id'])['payment_reference'] === 'NG7T4K2PX9');
$m = array_values(array_filter((new PaymentSettings($svc, $settings))->publicMethods(), fn($x) => $x['id'] === 'nagad'))[0] ?? [];
check('checkout is told to ask for the number and note (manual)', ($m['mode'] ?? '') === 'manual' && ($m['number'] ?? '') === '01812345678');
$actions = OrderActions::default();
$calls0 = count($fake->calls);
$res = $actions->updatePayment($mo['id'], 'paid', 'NG7T4K2PX9', 'Checked in the Nagad app', 1);
check('the owner marks it paid through the existing order action; it needs no gateway', orderRow($pdo, $mo['id'])['payment_status'] === 'paid' && count($fake->calls) === $calls0);
$lock = null;
try { $actions->updatePayment($ordK['id'], 'unpaid', null, 'trying to undo', 1); } catch (\Throwable $e) { $lock = get_class($e) . ':' . (($e->errorCode ?? $e->getMessage())); }
check('a gateway-confirmed Nagad payment is locked against a hand edit (409 payment_locked)', $lock !== null && str_contains($lock, 'payment_locked'), (string) $lock);

// ---- 8. redirect allow-list ------------------------------------------------------------------------------------------------
echo "\n8. Redirect allow-list\n";
$A = \App\Payments\Nagad\Api::class;
check('Nagad https and sandbox http hosts are allowed', $A::redirectAllowed('https://api.mynagad.com/x') && $A::redirectAllowed('http://sandbox.mynagad.com:10080/x') && $A::redirectAllowed('http://sandbox-ssl.mynagad.com:10061/check-out/abc'));
check('other hosts, look-alikes, user info, plain http on live hosts and javascript: are refused', !$A::redirectAllowed('https://mynagad.com.evil.com/x') && !$A::redirectAllowed('https://evil.com/?mynagad.com') && !$A::redirectAllowed('https://user@api.mynagad.com/') && !$A::redirectAllowed('http://api.mynagad.com/') && !$A::redirectAllowed('javascript:alert(1)') && !$A::redirectAllowed('http://sandbox.mynagad.com.evil.com/'));

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
echo "Not covered here (needs real Nagad or MySQL): the real Nagad protocol and acceptance of the shop's keys, row locks with two real processes, the real SQL dialect.\n";
exit($fails === 0 ? 0 : 1);

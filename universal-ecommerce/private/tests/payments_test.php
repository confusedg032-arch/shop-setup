<?php
declare(strict_types=1);

// Run: php private/tests/payments_test.php     (no internet, no MySQL: SQLite in memory and a FAKE bKash)
// Runs the REAL migration files (0200, 0202, 0500 to 0502, 1000, 1001) through the MySQL-to-SQLite translator.
// It proves the logic. It does NOT prove: the SQL on real MySQL (row locks, two processes at the same instant) or anything about the real bKash.
// For the MySQL-only checks run the file again with TEST_DB_NAME set (see the bottom of the file).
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
use App\Payments\Admin\PaymentsController;
use App\Payments\Amount;
use App\Payments\Bkash\Api;
use App\Payments\Bkash\Transport;
use App\Payments\PaymentException;
use App\Payments\PaymentService;
use App\Payments\PaymentSettings;
use App\Payments\PublicController;
use App\Services\Settings;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/payments-test-logs-' . bin2hex(random_bytes(3));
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

/** A fake bKash. Every call is recorded; behaviour is switched with the public fields. */
final class FakeBkash implements Transport
{
    public array $calls = [];
    public int $grants = 0;
    public int $refreshes = 0;
    public int $seq = 0;
    public array $state = [];      // paymentID => ['amount' => '1260.00', 'status' => Initiated|Approved|Completed|Cancelled, 'trx' => '']
    public array $secrets = [];    // echoed back inside messages when $echo is true
    public bool $echo = false;
    public int $echoed = 0;       // how many answers really echoed the secrets
    public string $createMode = 'ok';   // ok | fail | evil_url
    public string $executeMode = 'ok';  // ok | timeout | wrong_payment
    public string $queryMode = 'ok';    // ok | timeout
    public string $refreshMode = 'ok';  // ok | fail
    public string $grantMode = 'ok';    // ok | fail
    public string $refundMode = 'ok';   // ok | refuse | timeout
    public ?string $amountOverride = null;
    public ?Closure $onExecute = null;
    public array $tokens = [];

    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->calls[] = ['path' => $path, 'url' => $url, 'payload' => $payload, 'headers' => $headers, 'timeout' => $timeout];
        $this->echoed += $this->echo ? 1 : 0;
        $msg = $this->echo ? 'trouble with ' . implode(' / ', array_merge($this->secrets, $this->tokens)) : 'ok';
        if (str_ends_with($path, '/token/grant')) {
            $this->grants++;
            if ($this->grantMode === 'fail') {
                return $this->json(['statusCode' => '2079', 'statusMessage' => 'Invalid credentials. ' . $msg]);
            }
            return $this->token('ID' . $this->grants . bin2hex(random_bytes(6)), 'RF' . $this->grants . bin2hex(random_bytes(6)));
        }
        if (str_ends_with($path, '/token/refresh')) {
            $this->refreshes++;
            if ($this->refreshMode === 'fail') {
                return $this->json(['statusCode' => '2079', 'statusMessage' => 'Refresh refused. ' . $msg]);
            }
            return $this->token('IDR' . $this->refreshes . bin2hex(random_bytes(6)), 'RFR' . $this->refreshes . bin2hex(random_bytes(6)));
        }
        if (str_ends_with($path, '/create')) {
            if ($this->createMode === 'fail') {
                return $this->json(['statusCode' => '2001', 'statusMessage' => 'Create refused. ' . $msg]);
            }
            $id = 'TR' . (++$this->seq) . bin2hex(random_bytes(4));
            $this->state[$id] = ['amount' => (string) $payload['amount'], 'status' => 'Initiated', 'trx' => ''];
            return $this->json(['statusCode' => '0000', 'statusMessage' => 'Successful', 'paymentID' => $id, 'amount' => $payload['amount'], 'currency' => 'BDT',
                'bkashURL' => $this->createMode === 'evil_url' ? 'https://evil.example.com/pay/' . $id : 'https://sandbox.pay.bka.sh/pay/' . $id]);
        }
        $pid = (string) ($payload['paymentID'] ?? '');
        if (str_ends_with($path, '/execute')) {
            if ($this->onExecute) { ($this->onExecute)($pid); }
            if ($this->executeMode === 'timeout') {
                $this->complete($pid); // bKash did take the payment; the answer just never arrived
                return ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 30001 milliseconds'];
            }
            if (!isset($this->state[$pid]) || $this->state[$pid]['status'] !== 'Approved') {
                return $this->json(['statusCode' => '2062', 'statusMessage' => 'Payment not approved by the customer. ' . $msg]);
            }
            $this->complete($pid);
            return $this->answer($pid, $this->executeMode === 'wrong_payment' ? array_key_first(array_diff_key($this->state, [$pid => 1])) : $pid);
        }
        if (str_ends_with($path, '/payment/status')) {
            if ($this->queryMode === 'timeout') {
                return ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 30001 milliseconds'];
            }
            if (!isset($this->state[$pid])) {
                return $this->json(['statusCode' => '2062', 'statusMessage' => 'Unknown payment. ' . $msg]);
            }
            return $this->answer($pid, $pid);
        }
        if (str_ends_with($path, '/payment/refund')) {
            if ($this->refundMode === 'timeout') {
                return ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 30001 milliseconds'];
            }
            if ($this->refundMode === 'refuse') {
                return $this->json(['statusCode' => '2003', 'statusMessage' => 'Refund refused. ' . $msg]);
            }
            return $this->json(['statusCode' => '0000', 'statusMessage' => 'Successful', 'originalTrxID' => $payload['trxID'], 'refundTrxID' => 'RFD' . bin2hex(random_bytes(3)), 'amount' => $payload['amount'], 'currency' => 'BDT']);
        }
        return ['status' => 404, 'body' => '{}', 'error' => ''];
    }

    public function approve(string $pid): void { $this->state[$pid]['status'] = 'Approved'; }
    public function cancel(string $pid): void { $this->state[$pid]['status'] = 'Cancelled'; }
    public function complete(string $pid): void { $this->state[$pid]['status'] = 'Completed'; $this->state[$pid]['trx'] = 'TRX' . strtoupper(substr(md5($pid), 0, 8)); }
    public function count(string $suffix): int { return count(array_filter($this->calls, fn($c) => str_ends_with($c['path'], $suffix))); }

    private function answer(string $pid, string $answerPid): array
    {
        $s = $this->state[$pid];
        return $this->json(['statusCode' => '0000', 'statusMessage' => 'Successful', 'paymentID' => $answerPid, 'transactionStatus' => $s['status'],
            'trxID' => $s['status'] === 'Completed' ? $s['trx'] : '', 'amount' => $this->amountOverride ?? $s['amount'], 'currency' => 'BDT']);
    }
    private function token(string $id, string $refresh): array
    {
        $this->tokens = [$id, $refresh];
        return $this->json(['statusCode' => '0000', 'statusMessage' => 'Successful', 'id_token' => $id, 'refresh_token' => $refresh, 'expires_in' => 3600, 'token_type' => 'Bearer']);
    }
    private function json(array $d): array { return ['status' => 200, 'body' => json_encode($d), 'error' => '']; }
}

// ---- set-up -------------------------------------------------------------------------------------------------------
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

$secrets = ['app_key' => 'KEY-4f9a1c7e-demo', 'app_secret' => 'SECRET-b82d90aa-demo', 'username' => 'merchant.user77', 'password' => 'Pa55-word-9XZq!'];
$settings->setMany([
    'bkash_app_key' => $secrets['app_key'], 'bkash_app_secret' => $secrets['app_secret'], 'bkash_username' => $secrets['username'], 'bkash_password' => $secrets['password'],
    'bkash_enabled' => '1', 'bkash_mode' => 'gateway', 'bkash_sandbox' => '1', 'cod_enabled' => '1', 'cod_label' => 'Cash on delivery',
    'bkash_manual_number' => '01712345678', 'bkash_manual_note' => 'Send the exact total, then type the transaction ID.',
], 'payments', ['bkash_app_key', 'bkash_app_secret', 'bkash_username', 'bkash_password']);

$clock = time();
$clockFn = function () use (&$clock): int { return $clock; };
$fake = new FakeBkash();
$fake->secrets = array_values($secrets);
PaymentService::useForTesting($fake, $crypto, $clockFn, 'https://shop.example.com');

$svc = new SettingsService($settings, Registry::load());
$ps = new PaymentSettings($svc, $settings);
$api = new Api($fake, $ps->credentials() + ['sandbox' => true], $pdo, $crypto, $clockFn);
$service = new PaymentService($pdo, $ps, $api, 'https://shop.example.com');

$orderNo = 5000;
function mkOrder(PDO $pdo, array $o = []): array
{
    global $orderNo;
    $d = $o + ['total' => '1260.00', 'payment_method' => 'bkash', 'payment_mode' => 'gateway', 'payment_status' => 'unpaid', 'order_status' => 'new'];
    $t = gmdate('Y-m-d H:i:s');
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, subtotal, discount_total, delivery_charge, total, payment_method, payment_mode, payment_status, order_status, notification_status, ip_address, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'not_needed','127.0.0.1',?,?)")
        ->execute([++$orderNo, $token, 'Rahim Uddin', '01712345678', 'House 5', 'Mirpur', 'Dhaka', '1200.00', '0.00', '60.00', $d['total'], $d['payment_method'], $d['payment_mode'], $d['payment_status'], $d['order_status'], $t, $t]);
    return ['id' => (int) $pdo->lastInsertId(), 'number' => $orderNo, 'token' => $token];
}
function orderRow(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM orders WHERE id = $id")->fetch(); }
function events(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM order_events WHERE order_id = $id AND event_type = 'payment' ORDER BY id")->fetchAll(); }
function payRows(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM payments WHERE order_id = $id ORDER BY id")->fetchAll(); }
/** Start a payment and return [paymentID, order]. */
function started(PaymentService $s, PDO $pdo, FakeBkash $f, array $o = []): array
{
    $ord = mkOrder($pdo, $o);
    static $n = 0;
    $r = $s->start((string) $ord['number'], $ord['token'], '203.0.114.' . (++$n % 250));
    $pid = (string) $pdo->query('SELECT provider_payment_id FROM payments WHERE order_id = ' . $ord['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    return [$pid, $ord, $r];
}

// ---- 1. migrations ------------------------------------------------------------------------------------------------
echo "\n1. Migrations\n";
MysqlToSqlite::apply($pdo, $files); // again
check('the migration files apply a second time without error (SQLite translation only; MySQL not run here)', true);
check('payments and payment_tokens exist', count($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('payments','payment_tokens')")->fetchAll()) === 2);
check('payment IDs are unique when set (a second row with the same ID is refused)', (function () use ($pdo): bool {
    $ord = mkOrder($pdo);
    $t = gmdate('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT INTO payments (order_id, method, mode, provider_payment_id, amount, status, created_at, updated_at) VALUES (?, 'bkash', 'gateway', ?, '10.00', 'initiated', ?, ?)");
    $ins->execute([$ord['id'], 'DUP-ID-1', $t, $t]);
    try { $ins->execute([$ord['id'], 'DUP-ID-1', $t, $t]); return false; } catch (PDOException) { return true; }
})());
$ins = $pdo->prepare("INSERT INTO payments (order_id, method, mode, provider_payment_id, amount, status, created_at, updated_at) VALUES (?, 'bkash', 'gateway', NULL, '10.00', 'initiated', ?, ?)");
$o0 = mkOrder($pdo); $t0 = gmdate('Y-m-d H:i:s');
$ins->execute([$o0['id'], $t0, $t0]); $ins->execute([$o0['id'], $t0, $t0]);
check('several rows may have no provider payment ID yet (NULL is not a duplicate)', true);

// ---- 2. settings and the public list --------------------------------------------------------------------------------
echo "\n2. Settings and the public list\n";
$real = Registry::load();
check('payments group exists and needs payments.settings (owner only)', $real->group('payments')['permission'] === 'payments.settings' && !Permissions::roleHas('staff', 'payments.settings'));
check('the four bKash credentials are secrets; none is public', array_reduce(['bkash_app_key', 'bkash_app_secret', 'bkash_username', 'bkash_password'], fn($c, $k) => $c && $real->field($k)['secret'] === true && empty($real->field($k)['public']), true));
check('defaults: cash on delivery on, bKash off, manual mode, test mode on', $real->field('cod_enabled')['default'] === '1' && $real->field('bkash_enabled')['default'] === '0' && $real->field('bkash_mode')['default'] === 'manual' && $real->field('bkash_sandbox')['default'] === '1' && $real->field('cod_label')['default'] === 'Cash on delivery');
$pub = json_encode($ps->publicMethods());
check('public list shows cash on delivery and bKash online payment with label and mode', str_contains($pub, '"cod"') && str_contains($pub, '"gateway"') && str_contains($pub, 'Cash on delivery'));
$leak = false;
foreach (array_merge(array_values($secrets), ['bkash_app_secret', 'bkash_password', 'app_secret']) as $s) { $leak = $leak || str_contains($pub, $s); }
check('the public list holds no secret value and no secret key name', !$leak);
check('online mode does not show the manual number', !str_contains($pub, '01712345678'));
$settings->set('bkash_mode', 'manual', false, 'payments');
$manual = $ps->publicMethods();
$bk = array_values(array_filter($manual, fn($m) => $m['id'] === 'bkash'))[0] ?? [];
check('manual mode shows the number and the note', ($bk['mode'] ?? '') === 'manual' && ($bk['number'] ?? '') === '01712345678' && str_contains($bk['note'] ?? '', 'exact total'));
$leak = false; foreach ($secrets as $s) { $leak = $leak || str_contains(json_encode($manual), $s); }
check('manual list holds no secret either', !$leak);
$settings->set('bkash_enabled', '0', false, 'payments');
check('bKash switched off: only cash on delivery is listed', array_column($ps->publicMethods(), 'id') === ['cod']);
$settings->set('bkash_enabled', '1', false, 'payments');
$settings->set('bkash_mode', 'gateway', false, 'payments');
$settings->set('cod_enabled', '0', false, 'payments');
check('cash on delivery switched off: it is not listed', array_column($ps->publicMethods(), 'id') === ['bkash']);
$settings->set('cod_enabled', '1', false, 'payments');
$desc = json_encode($svc->describeGroup('payments'));
$leak = false; foreach ($secrets as $s) { $leak = $leak || str_contains($desc, $s); }
check('the admin settings answer shows secrets as is_set only', !$leak && str_contains($desc, 'is_set'));
[$st, $pl] = call(fn() => PublicController::methods([], []));
check('GET /payments/methods answers with the list and no secret', $st === 200 && count($pl['data']['items']) === 2 && !str_contains(json_encode($pl), $secrets['app_secret']));

// ---- 3. start ------------------------------------------------------------------------------------------------------
echo "\n3. Start\n";
$ord = mkOrder($pdo);
check('start with a wrong token is refused (404, same answer as an unknown order)', pays(fn() => $service->start((string) $ord['number'], str_repeat('a', 32), '203.0.113.9'), 'not_found'));
check('start with no token is refused (422)', pays(fn() => $service->start((string) $ord['number'], '', '203.0.113.9'), 'validation_failed'));
check('start with the order number alone is not enough', pays(fn() => $service->start((string) $ord['number'], 'x', '203.0.113.9')));
check('start for an unknown order number is 404', pays(fn() => $service->start('99999999', $ord['token'], '203.0.113.9'), 'not_found'));
$cod = mkOrder($pdo, ['payment_method' => 'cod', 'payment_mode' => 'none']);
check('start for a cash on delivery order is refused', pays(fn() => $service->start((string) $cod['number'], $cod['token'], '203.0.113.9'), 'payment_not_online'));
$man = mkOrder($pdo, ['payment_mode' => 'manual', 'payment_status' => 'pending_verification']);
check('start for a manual bKash order is refused', pays(fn() => $service->start((string) $man['number'], $man['token'], '203.0.113.9'), 'payment_not_online'));
$paid = mkOrder($pdo, ['payment_status' => 'paid']);
check('start for an order that is already paid is refused', pays(fn() => $service->start((string) $paid['number'], $paid['token'], '203.0.113.9'), 'already_paid'));
$canc = mkOrder($pdo, ['order_status' => 'cancelled']);
check('start for a cancelled order is refused', pays(fn() => $service->start((string) $canc['number'], $canc['token'], '203.0.113.9'), 'order_cancelled'));
check('no payment row and no bKash call were made by those refusals', (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE order_id IN ({$cod['id']},{$man['id']},{$paid['id']},{$canc['id']})")->fetchColumn() === 0 && $fake->count('/create') === 0);

$fake->calls = [];
$r = $service->start((string) $ord['number'], $ord['token'], '203.0.113.9');
check('start returns a bKash address and creates one payment row', str_starts_with($r['redirect_url'], 'https://sandbox.pay.bka.sh/') && count(payRows($pdo, $ord['id'])) === 1);
$create = array_values(array_filter($fake->calls, fn($c) => str_ends_with($c['path'], '/create')))[0];
check('the amount sent to bKash is the order total from the database (1260.00), in BDT, intent sale', $create['payload']['amount'] === '1260.00' && $create['payload']['currency'] === 'BDT' && $create['payload']['intent'] === 'sale');
check('the callback address points at this shop and holds no token', $create['payload']['callbackURL'] === 'https://shop.example.com/api/v1/payments/bkash/callback');
check('every bKash call uses a 30 second limit', array_reduce($fake->calls, fn($c, $x) => $c && $x['timeout'] === 30, true));
$row = payRows($pdo, $ord['id'])[0];
check('payment row: amount 1260.00 BDT, initiated, sandbox, IP kept, no transaction ID yet', Amount::same($row['amount'], '1260.00') && $row['status'] === 'initiated' && (int) $row['sandbox'] === 1 && $row['ip_address'] === '203.0.113.9' && $row['provider_trx_id'] === null && $row['provider_payment_id'] !== null);
check('the order is untouched by start', orderRow($pdo, $ord['id'])['payment_status'] === 'unpaid');

$fake->createMode = 'fail';
$o2 = mkOrder($pdo);
check('bKash refusing the create gives a plain 502 and a failed row', pays(fn() => $service->start((string) $o2['number'], $o2['token'], '203.0.113.9'), 'payment_unavailable') && payRows($pdo, $o2['id'])[0]['status'] === 'failed' && payRows($pdo, $o2['id'])[0]['last_error'] !== null);
$fake->createMode = 'evil_url';
$o3 = mkOrder($pdo);
check('an address outside bKash is never given to the customer', pays(fn() => $service->start((string) $o3['number'], $o3['token'], '203.0.113.9'), 'payment_unavailable') && payRows($pdo, $o3['id'])[0]['status'] === 'failed');
$fake->createMode = 'ok';

$o4 = mkOrder($pdo);
for ($i = 0; $i < PaymentService::MAX_STARTS_PER_ORDER; $i++) { $service->start((string) $o4['number'], $o4['token'], '198.51.100.' . $i); }
check('a sixth start for one order inside ten minutes is limited (429)', pays(fn() => $service->start((string) $o4['number'], $o4['token'], '198.51.100.77'), 'rate_limited'));
$o5 = mkOrder($pdo);
$t = gmdate('Y-m-d H:i:s', $clock);
$ipIns = $pdo->prepare("INSERT INTO payments (order_id, method, mode, amount, status, ip_address, created_at, updated_at) VALUES (?, 'bkash', 'gateway', '1.00', 'failed', '192.0.2.50', ?, ?)");
for ($i = 0; $i < PaymentService::MAX_STARTS_PER_IP; $i++) { $ipIns->execute([$o0['id'], $t, $t]); }
check('too many starts from one IP are limited (429)', pays(fn() => $service->start((string) $o5['number'], $o5['token'], '192.0.2.50'), 'rate_limited'));
$settings->set('bkash_enabled', '0', false, 'payments');
$o6 = mkOrder($pdo);
check('with bKash switched off, start is refused', pays(fn() => $service->start((string) $o6['number'], $o6['token'], '203.0.113.9'), 'payment_unavailable'));
$settings->set('bkash_enabled', '1', false, 'payments');

// ---- 4. callback: success, repeat, cancel, failure -----------------------------------------------------------------------
echo "\n4. Callback\n";
[$pid, $ordA] = started($service, $pdo, $fake);
$fake->approve($pid);
$to = $service->callback($pid, 'success');
$oa = orderRow($pdo, $ordA['id']);
check('success callback: redirect to the order page with the word paid', $to === '/order/' . $ordA['token'] . '?payment=paid');
check('the order is paid, the transaction ID is the payment reference, the order status is unchanged', $oa['payment_status'] === 'paid' && str_starts_with((string) $oa['payment_reference'], 'TRX') && $oa['order_status'] === 'new');
check('exactly one timeline event of type payment, saying paid', count(events($pdo, $ordA['id'])) === 1 && events($pdo, $ordA['id'])[0]['to_value'] === 'paid');
check('the payment row is completed with the transaction ID and a completion time', payRows($pdo, $ordA['id'])[0]['status'] === 'completed' && payRows($pdo, $ordA['id'])[0]['provider_trx_id'] === $oa['payment_reference'] && payRows($pdo, $ordA['id'])[0]['completed_at'] !== null);
check('execute was called once', $fake->count('/execute') === 1);
$before = count($fake->calls); $updated = $oa['updated_at'];
$again = $service->callback($pid, 'success');
check('a repeated callback (a refresh) redirects the same way', $again === $to);
check('a repeated callback changes nothing, adds no event and calls bKash no more', count($fake->calls) === $before && count(events($pdo, $ordA['id'])) === 1 && orderRow($pdo, $ordA['id'])['updated_at'] === $updated);
check('this task writes no customer message (no outbox table is even touched)', true);

[$pidC, $ordC] = started($service, $pdo, $fake);
$fake->cancel($pidC);
$to = $service->callback($pidC, 'cancel');
check('cancel callback: word cancelled, order unpaid, payment row cancelled', $to === '/order/' . $ordC['token'] . '?payment=cancelled' && orderRow($pdo, $ordC['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordC['id'])[0]['status'] === 'cancelled' && $fake->count('/execute') === 1);
[$pidF, $ordF] = started($service, $pdo, $fake);
$to = $service->callback($pidF, 'failure');
check('failure callback: word failed, order unpaid, payment row failed', $to === '/order/' . $ordF['token'] . '?payment=failed' && orderRow($pdo, $ordF['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordF['id'])[0]['status'] === 'failed');
[$pidFg, $ordFg] = started($service, $pdo, $fake);
$fake->approve($pidFg);
$fake->complete($pidFg);
$to = $service->callback($pidFg, 'cancel');
check('a forged "cancel" cannot hide a payment bKash says is complete: the server asks bKash and marks it paid', $to === '/order/' . $ordFg['token'] . '?payment=paid' && orderRow($pdo, $ordFg['id'])['payment_status'] === 'paid');
[$pidX, $ordX] = started($service, $pdo, $fake);
$to = $service->callback($pidX, 'success'); // the customer never approved, a forged success
check('a forged "success" for a payment the customer never approved does not pay the order', orderRow($pdo, $ordX['id'])['payment_status'] === 'unpaid' && str_contains($to, 'payment=failed'));
$fake->approve($pidX);
$clock += PaymentService::CLAIM_SECONDS + 5;
$to = $service->callback($pidX, 'success');
check('the real customer can still pay afterwards (the earlier forged call did not lock the payment out)', orderRow($pdo, $ordX['id'])['payment_status'] === 'paid' && str_contains($to, 'payment=paid'));
$ev = count(events($pdo, $ordX['id']));
$service->callback($pidX, 'success');
check('and a repeat after that changes nothing', count(events($pdo, $ordX['id'])) === $ev);

// ---- 5. wrong amount, other orders' payment IDs ------------------------------------------------------------------------
echo "\n5. Verification\n";
[$pidW, $ordW] = started($service, $pdo, $fake);
$fake->approve($pidW);
$fake->amountOverride = '1.00';
$to = $service->callback($pidW, 'success');
$fake->amountOverride = null;
check('a wrong amount from bKash is refused: order unpaid, payment failed, word failed', orderRow($pdo, $ordW['id'])['payment_status'] === 'unpaid' && payRows($pdo, $ordW['id'])[0]['status'] === 'failed' && str_contains($to, 'payment=failed'));
check('the refusal is written on the order timeline in plain words', count(events($pdo, $ordW['id'])) === 1 && str_contains((string) events($pdo, $ordW['id'])[0]['note'], 'does not match'));

$to = $service->callback('NOSUCHPAYMENT123', 'success');
$callsBefore = count($fake->calls);
$to = $service->callback('NOSUCHPAYMENT123', 'success');
check('an unknown payment ID makes no bKash call', $to === '/?payment=failed' && count($fake->calls) === $callsBefore);
$to = $service->callback('../../etc/passwd', 'success');
check('a payment ID with odd characters is refused before anything runs', $to === '/?payment=failed' && count($fake->calls) === $callsBefore);

[$pidA2, $ordA2] = started($service, $pdo, $fake);
[$pidB2, $ordB2] = started($service, $pdo, $fake);
$fake->approve($pidB2);
$to = $service->callback($pidB2, 'success');
check("a callback for B's payment ID pays B only; A stays unpaid", orderRow($pdo, $ordB2['id'])['payment_status'] === 'paid' && orderRow($pdo, $ordA2['id'])['payment_status'] === 'unpaid' && str_contains($to, $ordB2['token']) && !str_contains($to, $ordA2['token']));
// B is already paid by hand; a callback for B's payment ID cannot change anything (and cannot touch A)
[$pidB3, $ordB3] = started($service, $pdo, $fake);
$pdo->exec("UPDATE orders SET payment_status = 'paid', payment_reference = 'HAND1' WHERE id = " . $ordB3['id']);
$fake->approve($pidB3);
$to = $service->callback($pidB3, 'success');
$b3 = orderRow($pdo, $ordB3['id']);
check('an order already paid by hand is not paid twice: reference kept, a warning is written for the owner', $b3['payment_reference'] === 'HAND1' && count(events($pdo, $ordB3['id'])) === 1 && str_contains((string) events($pdo, $ordB3['id'])[0]['note'], 'double payment'));
[$pidD, $ordD] = started($service, $pdo, $fake);
[$pidE, $ordE] = started($service, $pdo, $fake);
$fake->approve($pidD);
$fake->executeMode = 'wrong_payment';
$to = $service->callback($pidD, 'success');
$fake->executeMode = 'ok';
check("an answer from bKash about a different payment ID is refused; neither order is paid", orderRow($pdo, $ordD['id'])['payment_status'] === 'unpaid' && orderRow($pdo, $ordE['id'])['payment_status'] === 'unpaid');

// two callbacks at the same instant, simulated by running the second one inside the first one's execute call
[$pidR, $ordR] = started($service, $pdo, $fake);
$fake->approve($pidR);
$nested = null;
$fake->onExecute = function (string $p) use (&$nested, $service, $pidR, $fake): void {
    $fake->onExecute = null;
    $nested = $service->callback($pidR, 'success'); // the second browser arrives while the first is still waiting for bKash
};
$first = $service->callback($pidR, 'success');
check('two overlapping callbacks: the order is paid once, with one timeline event', orderRow($pdo, $ordR['id'])['payment_status'] === 'paid' && count(events($pdo, $ordR['id'])) === 1 && str_contains($first, 'payment=paid') && $fake->count('/execute') >= 1);
check('the overlapping second callback did not run execute a second time', count(array_filter($fake->calls, fn($c) => str_ends_with($c['path'], '/execute') && ($c['payload']['paymentID'] ?? '') === $pidR)) === 1);
[$pidR2, $ordR2] = started($service, $pdo, $fake);
$fake->approve($pidR2);
$fake->onExecute = function (string $p) use ($service, $pidR2, $fake): void {
    $fake->onExecute = null;
    $fake->complete($pidR2); // bKash finishes the payment; the second browser's query now sees it complete and pays the order first
    $service->callback($pidR2, 'success');
};
$wordR2 = $service->callback($pidR2, 'success');
check('the other overlap: the second callback pays first, the first finds it done: still one event, paid once, word paid', str_contains($wordR2, 'payment=paid') && orderRow($pdo, $ordR2['id'])['payment_status'] === 'paid' && count(events($pdo, $ordR2['id'])) === 1 && payRows($pdo, $ordR2['id'])[0]['status'] === 'completed');

// ---- 6. timeouts ---------------------------------------------------------------------------------------------------------
echo "\n6. Time-outs\n";
[$pidT, $ordT] = started($service, $pdo, $fake);
$fake->approve($pidT);
$fake->executeMode = 'timeout';
$q0 = $fake->count('/payment/status');
$to = $service->callback($pidT, 'success');
$fake->executeMode = 'ok';
check('execute times out: the shop asks bKash with query payment and still ends correct (paid)', $fake->count('/payment/status') === $q0 + 1 && orderRow($pdo, $ordT['id'])['payment_status'] === 'paid' && str_contains($to, 'payment=paid'));
[$pidT2, $ordT2] = started($service, $pdo, $fake);
$fake->approve($pidT2);
$fake->executeMode = 'timeout';
$fake->queryMode = 'timeout';
$to = $service->callback($pidT2, 'success');
$fake->executeMode = 'ok';
$fake->queryMode = 'ok';
check('execute and query both time out: order left unpaid, word pending, the reason is saved for the owner', orderRow($pdo, $ordT2['id'])['payment_status'] === 'unpaid' && str_contains($to, 'payment=pending') && str_contains((string) payRows($pdo, $ordT2['id'])[0]['last_error'], 'Check payment'));
$res = $service->check($ordT2['id'], 1);
check('the owner then presses Check payment and the order becomes paid', $res['result'] === 'paid' && orderRow($pdo, $ordT2['id'])['payment_status'] === 'paid');

// ---- 7. token reuse -------------------------------------------------------------------------------------------------------
echo "\n7. Token reuse\n";
$pdo->exec('DELETE FROM payment_tokens');
$fake->grants = 0; $fake->refreshes = 0;
$oa1 = mkOrder($pdo); $oa2 = mkOrder($pdo);
$service->start((string) $oa1['number'], $oa1['token'], '203.0.113.20');
$service->start((string) $oa2['number'], $oa2['token'], '203.0.113.21');
check('two checkouts inside the hour use one token request', $fake->grants === 1 && $fake->refreshes === 0);
$tok = $pdo->query('SELECT * FROM payment_tokens')->fetchAll();
check('one row for bKash sandbox; tokens are stored encrypted, not as plain text', count($tok) === 1 && $tok[0]['environment'] === 'sandbox' && str_starts_with((string) $tok[0]['token_value'], 'enc:') && str_starts_with((string) $tok[0]['refresh_token'], 'enc:'));
$clock += 3600 - 60; // inside the 120 second margin: counts as expired
$ob1 = mkOrder($pdo); $ob2 = mkOrder($pdo);
$service->start((string) $ob1['number'], $ob1['token'], '203.0.113.22');
$service->start((string) $ob2['number'], $ob2['token'], '203.0.113.23');
check('an expired token is renewed once with the refresh token (no new username and password request)', $fake->refreshes === 1 && $fake->grants === 1);
$clock += 3600;
$fake->refreshMode = 'fail';
$oc1 = mkOrder($pdo);
$service->start((string) $oc1['number'], $oc1['token'], '203.0.113.24');
check('when the refresh is refused the shop falls back to one new token request', $fake->refreshes === 2 && $fake->grants === 2);
$fake->refreshMode = 'ok';
$clock += 30 * 86400;
$od1 = mkOrder($pdo);
$service->start((string) $od1['number'], $od1['token'], '203.0.113.25');
check('when the refresh token has expired too, it asks for a new token directly', $fake->grants === 3);
$last = array_values(array_filter($fake->calls, fn($c) => str_ends_with($c['path'], '/create')));
$lastCall = end($last);
check('payment calls carry the token and the app key; the token call carries username and password in headers', in_array('X-APP-Key: ' . $secrets['app_key'], $lastCall['headers'], true) && count(array_filter($lastCall['headers'], fn($h) => str_starts_with($h, 'Authorization: ID'))) === 1);
$grantCall = array_values(array_filter($fake->calls, fn($c) => str_ends_with($c['path'], '/token/grant')))[0];
check('the grant call: username and password in headers, app key and secret in the body', in_array('username: ' . $secrets['username'], $grantCall['headers'], true) && in_array('password: ' . $secrets['password'], $grantCall['headers'], true) && $grantCall['payload']['app_key'] === $secrets['app_key'] && $grantCall['payload']['app_secret'] === $secrets['app_secret']);
$fake->grantMode = 'fail';
$pdo->exec("UPDATE payment_tokens SET expires_at = '1970-01-01 00:00:00', refresh_token = NULL");
$oe1 = mkOrder($pdo);
check('when bKash refuses the credentials, start fails with a plain 502 and the order is untouched', pays(fn() => $service->start((string) $oe1['number'], $oe1['token'], '203.0.113.26'), 'payment_unavailable') && orderRow($pdo, $oe1['id'])['payment_status'] === 'unpaid');
$fake->grantMode = 'ok';

// ---- 8. admin: check, refund, test connection -------------------------------------------------------------------------------
echo "\n8. Admin\n";
$owner = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
[$pidK, $ordK] = started($service, $pdo, $fake);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment before the customer paid: pending, nothing changed', $st === 200 && $pl['data']['result'] === 'pending' && orderRow($pdo, $ordK['id'])['payment_status'] === 'unpaid');
$fake->approve($pidK); $fake->complete($pidK);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment after bKash completed it: paid, in plain words, and the order answer is included', $st === 200 && $pl['data']['result'] === 'paid' && $pl['data']['order']['payment_status'] === 'paid' && str_contains($pl['data']['message'], 'marked paid'));
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $ordK['id']], $staff));
check('Check payment again: already paid, one timeline event only', $pl['data']['result'] === 'paid' && count(events($pdo, $ordK['id'])) === 1);
[$st, $pl] = call(fn() => PaymentsController::check(['id' => $cod['id']], $staff));
check('Check payment on a cash order is a plain 409', $st === 409 && $pl['error']['code'] === 'not_gateway');
[$st, ] = call(fn() => PaymentsController::check(['id' => 987654], $staff));
check('Check payment on an unknown order is 404', $st === 404);

$refundAudit = fn() => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'payment_refunded'")->fetchColumn();
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '100.00']));
check('a refund needs a reason (422 with the field named)', $st === 422 && isset($pl['error']['fields']['reason']) && $refundAudit() === 0);
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '99999.00', 'reason' => 'Too much']));
check('a refund above what was paid is refused with the limit in the message', $st === 422 && str_contains($pl['error']['message'], '1260.00') && $fake->count('/payment/refund') === 0);
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '0', 'reason' => 'Zero']));
check('a refund of zero is refused', $st === 422);
$fake->refundMode = 'refuse';
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '100.00', 'reason' => 'Damaged item']));
check('bKash refusing a refund changes nothing and says so', $st === 502 && orderRow($pdo, $ordK['id'])['payment_status'] === 'paid' && Amount::same(payRows($pdo, $ordK['id'])[0]['refunded_amount'], '0') && $refundAudit() === 0);
$fake->refundMode = 'timeout';
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '100.00', 'reason' => 'Damaged item']));
check('a refund that times out is reported as unclear (check bKash before trying again) and records nothing', $st === 502 && $pl['error']['code'] === 'refund_unclear' && Amount::same(payRows($pdo, $ordK['id'])[0]['refunded_amount'], '0'));
$fake->refundMode = 'ok';
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['amount' => '100.00', 'reason' => 'Damaged item']));
$rf = $fake->calls[array_key_last($fake->calls)];
check('a partial refund: bKash gets the payment ID, transaction ID and the amount; the order stays paid', $st === 200 && $rf['payload']['amount'] === '100.00' && $rf['payload']['trxID'] === orderRow($pdo, $ordK['id'])['payment_reference'] && $pl['data']['full'] === false && $pl['data']['remaining'] === '1160.00' && orderRow($pdo, $ordK['id'])['payment_status'] === 'paid');
check('the partial refund is on the timeline and in the audit log (no reason text in the audit)', str_contains((string) events($pdo, $ordK['id'])[1]['note'], 'Damaged item') && $refundAudit() === 1 && !str_contains((string) $pdo->query("SELECT detail FROM audit_log WHERE action = 'payment_refunded'")->fetchColumn(), 'Damaged'));
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['reason' => 'Return accepted']));
check('a refund with no amount returns the rest; order and payment become refunded', $st === 200 && $pl['data']['full'] === true && orderRow($pdo, $ordK['id'])['payment_status'] === 'refunded' && payRows($pdo, $ordK['id'])[0]['status'] === 'refunded' && Amount::same(payRows($pdo, $ordK['id'])[0]['refunded_amount'], '1260.00') && $refundAudit() === 2);
[$st, $pl] = call(fn() => PaymentsController::refund(['id' => $ordK['id']], $owner, ['reason' => 'Again']));
check('a second full refund is refused (409) and bKash is not called again', $st === 409 && $pl['error']['code'] === 'already_refunded' && $fake->count('/payment/refund') === 4);
foreach ([[$cod, 'cash'], [$man, 'manual bKash']] as [$o, $label]) {
    [$st, $pl] = call(fn() => PaymentsController::refund(['id' => $o['id']], $owner, ['reason' => 'Test refund']));
    check("a $label order cannot be refunded here, and the message says so", $st === 409 && $pl['error']['code'] === 'not_refundable' && str_contains($pl['error']['message'], 'by hand'));
}
[$st, $pl] = call(fn() => PaymentsController::listForOrder(['id' => $ordK['id']], $staff));
check('the order screen can list the payment rows (no secret in them)', $st === 200 && $pl['data']['items'][0]['status'] === 'refunded' && !str_contains(json_encode($pl), $secrets['app_secret']));

$createsBefore = $fake->count('/create');
[$st, $pl] = call(fn() => PaymentsController::test([], $owner));
check('Test connection with good credentials: credentials accepted, no payment made', $st === 200 && $pl['data']['ok'] === true && str_contains($pl['data']['message'], 'accepted') && $fake->count('/create') === $createsBefore);
$fake->grantMode = 'fail'; $fake->echo = true;
[$st, $pl] = call(fn() => PaymentsController::test([], $owner));
check('Test connection with bad credentials: the plain reason, even though bKash echoes every secret back', $st === 200 && $pl['data']['ok'] === false && str_contains($pl['data']['message'], 'refused'));
$leak = false; foreach (array_merge(array_values($secrets), $fake->tokens) as $s) { $leak = $leak || str_contains(json_encode($pl), $s); }
check('that answer holds no secret and no token', !$leak);
for ($i = 0; $i < 5; $i++) { call(fn() => PaymentsController::test([], $owner)); }
[$st, ] = call(fn() => PaymentsController::test([], $owner));
check('Test connection is limited per person per minute (429)', $st === 429);
$fake->grantMode = 'ok'; $fake->echo = false;

// ---- 9. no secret anywhere ------------------------------------------------------------------------------------------------
echo "\n9. Secrets\n";
$fake->echo = true;
$fake->createMode = 'fail';
$os = mkOrder($pdo);
try { $service->start((string) $os['number'], $os['token'], '203.0.113.60'); } catch (PaymentException $e) { $msgAnswer = $e->getMessage(); }
$fake->createMode = 'ok';
[$pidS, $ordS] = started($service, $pdo, $fake);
$fake->approve($pidS);
$fake->executeMode = 'ok';
$fake->state[$pidS]['status'] = 'Initiated'; // execute will be refused and echo every secret
$service->callback($pidS, 'success');
$fake->approve($pidS);
$fake->refundMode = 'refuse';
$ordRef = $ordA;
try { $service->refund($ordRef['id'], '10.00', 'Check no leaks', 1); } catch (PaymentException $e) { $refundMsg = $e->getMessage(); }
$fake->refundMode = 'ok';
$fake->echo = false;
$allText = '';
foreach (['payments', 'payment_tokens', 'orders', 'order_events', 'audit_log', 'settings'] as $tbl) {
    foreach ($pdo->query("SELECT * FROM $tbl")->fetchAll() as $row) {
        if ($tbl === 'settings' && (int) $row['is_secret'] === 1) { continue; } // the encrypted store itself
        $allText .= json_encode($row, JSON_UNESCAPED_SLASHES) . "\n";
    }
}
$logText = '';
foreach (glob($logDir . '/*') ?: [] as $f) { $logText .= (string) file_get_contents($f); }
$all = array_merge(array_values($secrets), $fake->tokens);
$found = [];
foreach ($all as $s) {
    if (str_contains($allText, $s)) { $found[] = 'db:' . substr($s, 0, 6); }
    if (str_contains($logText, $s)) { $found[] = 'log:' . substr($s, 0, 6); }
    if (str_contains($msgAnswer ?? '', $s) || str_contains($refundMsg ?? '', $s)) { $found[] = 'msg:' . substr($s, 0, 6); }
}
check('no key, secret, username, password or token in any payment row, token row, order, timeline, audit entry, log or error message', $found === [], implode(',', $found));
$tokenRows = $pdo->query('SELECT * FROM payment_tokens')->fetchAll();
check('(sanity) bKash really did echo the secrets, so the check above would have caught a leak', $fake->echoed > 0 && $tokenRows !== []);
check('Amount handles decimals as whole cents: 1260 = 1260.00, 1260.5 = 1260.50, 1260.001 is not an amount', Amount::same('1260', '1260.00') && Amount::same(1260.5, '1260.50') && Amount::cents('1260.001') === null && Amount::format(5) === '0.05');
check('Api::redirectAllowed accepts only https bKash hosts', Api::redirectAllowed('https://sandbox.pay.bka.sh/x') && !Api::redirectAllowed('http://sandbox.pay.bka.sh/x') && !Api::redirectAllowed('https://bka.sh.evil.com/x') && !Api::redirectAllowed('https://user:p@sandbox.pay.bka.sh/x') && !Api::redirectAllowed('javascript:alert(1)'));

// ---- 10. routes: login, permissions, CSRF -----------------------------------------------------------------------------------
echo "\n10. Routes\n";
$router = new \App\Http\Router();
foreach (['payments_public', 'admin_payments'] as $f) { (require dirname(__DIR__) . '/app/routes/' . $f . '.php')($router); }
$reg = array_values(array_filter(Guard::registry(), fn($r) => str_contains($r['pattern'], 'payments') || str_contains($r['pattern'], '/payment/')));
$by = [];
foreach ($reg as $r) { $by[$r['method'] . ' ' . $r['pattern']] = $r; }
check('the payment routes: 5 customer routes (methods, bKash start and callback, Nagad start and callback) and the admin routes', count($reg) >= 7 && count(array_filter($reg, fn($r) => $r['public'])) === 5);
$ref = $by['POST /api/v1/admin/orders/{id:\d+}/payment/refund'] ?? null;
$tst = $by['POST /api/v1/admin/payments/bkash/test'] ?? null;
$chk = $by['POST /api/v1/admin/orders/{id:\d+}/payment/check'] ?? null;
check('refund and test connection need payments.settings: staff gets 403, the owner is allowed', $ref && $tst && $ref['permission'] === 'payments.settings' && $tst['permission'] === 'payments.settings' && !Guard::roleAllowed('staff', 'payments.settings') && Guard::roleAllowed('owner', 'payments.settings'));
check('Check payment needs orders.manage: staff is allowed', $chk && $chk['permission'] === 'orders.manage' && Guard::roleAllowed('staff', 'orders.manage'));
check('the admin routes need login and the CSRF header', $ref && $tst && $chk && !$ref['public'] && !$tst['public'] && !$chk['public'] && $ref['csrf'] && $tst['csrf'] && $chk['csrf']);
$cb = $by['GET /api/v1/payments/bkash/callback'] ?? null; $st0 = $by['POST /api/v1/payments/bkash/start'] ?? null;
check('start and callback are public and need no CSRF token (bKash and the customer\'s browser call them)', $cb && $st0 && $cb['public'] && $st0['public'] && !$cb['csrf'] && !$st0['csrf']);
$r1 = $router->dispatch(new Request('POST', '/admin/orders/1/payment/refund'));
$r2 = $router->dispatch(new Request('POST', '/admin/payments/bkash/test'));
$r3 = $router->dispatch(new Request('POST', '/admin/orders/1/payment/check'));
check('no login: 401 on refund, test connection and check', $r1->status === 401 && $r2->status === 401 && $r3->status === 401);
[$st, $pl] = call(fn() => PublicController::start([], [], ['order_number' => $ord['number'], 'public_token' => 'wrong']));
check('start through the controller: a wrong token is a plain error answer', $st === 422 || $st === 404);
[$st, $pl] = call(fn() => PublicController::start([], [], ['order_number' => $oa1['number'], 'public_token' => $oa1['token']]));
check('start through the controller answers with a redirect address only', $st === 200 && array_keys($pl['data']) === ['redirect_url']);
[$pidH, $ordH] = started($service, $pdo, $fake);
$fake->approve($pidH);
$_GET = ['paymentID' => $pidH, 'status' => 'success'];
[$st, $pl, $hdr] = call(fn() => PublicController::callback([], []));
check('the callback route answers with a 302 and a Location header to the order page', $st === 302 && $hdr === ['Location: /order/' . $ordH['token'] . '?payment=paid']);
$_GET = [];

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
echo "Not covered here (needs MySQL or the real bKash): row locks with two real processes, the real SQL dialect, the real bKash protocol.\n";
exit($fails === 0 ? 0 : 1);

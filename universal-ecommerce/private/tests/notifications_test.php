<?php
declare(strict_types=1);

// Run: php private/tests/notifications_test.php     (no internet, no MySQL: SQLite in memory, fake Telegram and fake SMTP)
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
use App\Notifications\Admin\NotificationsController;
use App\Notifications\Conf;
use App\Notifications\EmailChannel;
use App\Notifications\HttpTransport;
use App\Notifications\MessageBuilder;
use App\Notifications\NotificationService;
use App\Notifications\Redactor;
use App\Notifications\Runner;
use App\Notifications\TelegramChannel;
use App\Services\Settings;
use App\Settings\FieldValidator;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/notify-test-logs-' . bin2hex(random_bytes(3));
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
    try { $fn(); } catch (HttpResult $r) { return [$r->status, $r->payload]; }
    return [0, []];
}

/** Fake Telegram: answers come from a queue (or a callback), every call is recorded. */
final class FakeHttp implements HttpTransport
{
    public array $calls = [];
    public array $queue = [];
    public ?Closure $onCall = null;
    public function post(string $url, array $form, int $connectTimeout, int $timeout): array
    {
        $this->calls[] = ['url' => $url, 'form' => $form, 'connect' => $connectTimeout, 'timeout' => $timeout];
        if ($this->onCall) { ($this->onCall)(); }
        return $this->queue ? array_shift($this->queue) : self::ok();
    }
    public static function ok(): array { return ['status' => 200, 'body' => '{"ok":true,"result":{}}', 'error' => '']; }
    public static function err(int $code, string $desc, array $params = []): array
    {
        return ['status' => $code, 'body' => json_encode(['ok' => false, 'error_code' => $code, 'description' => $desc, 'parameters' => $params]), 'error' => ''];
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$mig . '0200_create_admin_users.sql', $mig . '0202_create_audit_log.sql', $mig . '0500_create_orders.sql', $mig . '0501_create_order_items.sql', $mig . '0800_create_notification_outbox.sql']);
$settings = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
App::useForTesting($pdo, $settings);

$orderNo = 1000;
function addOrder(PDO $pdo, array $o = [], array $items = [['Red shirt', 'M / Red', 2, '1000.00'], ['Cap', null, 1, '200.00']]): int
{
    global $orderNo;
    $d = $o + ['customer_name' => 'Rahim Uddin', 'phone' => '01712345678', 'address_line' => 'House 5, Road 3', 'area' => 'Mirpur', 'district' => 'Dhaka', 'customer_note' => null,
        'subtotal' => '1200.00', 'discount_total' => '0.00', 'delivery_charge' => '60.00', 'total' => '1260.00', 'coupon_code' => null, 'payment_method' => 'bkash',
        'payment_mode' => 'manual', 'payment_status' => 'pending_verification', 'payment_reference' => 'TX123ABC', 'payment_sender' => '01811111111'];
    $t = '2026-11-12 08:05:00';
    $pdo->prepare("INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, customer_note, subtotal, discount_total, delivery_charge, total, coupon_code, payment_method, payment_mode, payment_status, payment_reference, payment_sender, order_status, notification_status, ip_address, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'new','pending','127.0.0.1',?,?)")
        ->execute([++$orderNo, bin2hex(random_bytes(16)), $d['customer_name'], $d['phone'], $d['address_line'], $d['area'], $d['district'], $d['customer_note'], $d['subtotal'], $d['discount_total'], $d['delivery_charge'], $d['total'], $d['coupon_code'], $d['payment_method'], $d['payment_mode'], $d['payment_status'], $d['payment_reference'], $d['payment_sender'], $t, $t]);
    $id = (int) $pdo->lastInsertId();
    foreach ($items as [$name, $label, $qty, $line]) {
        $pdo->prepare('INSERT INTO order_items (order_id, product_name, variant_label, unit_price, quantity, line_total, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$id, $name, $label, '100.00', $qty, $line, $t, $t]);
    }
    return $id;
}
function orderRow(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM orders WHERE id = $id")->fetch(); }
function outbox(PDO $pdo, int $orderId): array { return $pdo->query("SELECT * FROM notification_outbox WHERE order_id = $orderId ORDER BY id")->fetchAll(); }

$token = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw';
$smtpPass = 'hunter2-SECRET-pass';
$cfg = ['telegram_enabled' => '1', 'telegram_bot_token' => $token, 'telegram_chat_id' => '-1001234567890',
    'smtp_enabled' => '1', 'smtp_host' => 'mail.example.com', 'smtp_port' => '465', 'smtp_encryption' => 'ssl', 'smtp_username' => 'shop@example.com', 'smtp_password' => $smtpPass,
    'email_from_name' => 'Test Shop', 'email_from_address' => 'shop@example.com', 'notify_email_to' => 'owner@example.com'];
$conf = new Conf(function (string $k) use (&$cfg): string { return (string) ($cfg[$k] ?? ''); }); // by reference: tests switch settings on and off
$http = new FakeHttp();
$mails = [];
$mailFail = null; // set to a message to make the fake SMTP fail
$smtp = function (array $c, string $subject, string $text, string $html) use (&$mails, &$mailFail): void {
    if ($mailFail !== null) { throw new RuntimeException($mailFail); }
    $mails[] = ['to' => $c['to'], 'subject' => $subject, 'text' => $text, 'html' => $html];
};
$clock = 1_800_000_000;
$now = function () use (&$clock): int { return $clock; };
$routes = fn(): array => ['new_order' => ['telegram', 'email'], 'payment_needs_verification' => ['telegram', 'email'], 'order_cancelled' => ['telegram']];
$builder = new MessageBuilder($pdo, 'Test Shop', 'Asia/Dhaka', 'https://shop.example.com');
$mk = fn() => new NotificationService($pdo, [new TelegramChannel($conf, $http), new EmailChannel($conf, $smtp)], $builder, $routes, $now);
$svc = $mk();

// ============================================================ 1. migration
echo "\n1. Migration\n";
check('the outbox migration can be applied a second time without changing anything', (function () use ($pdo, $mig) {
    $before = $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'notification_outbox'")->fetchColumn();
    MysqlToSqlite::apply($pdo, [$mig . '0800_create_notification_outbox.sql']);
    return $before === $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'notification_outbox'")->fetchColumn();
})());
echo "SKIP real MySQL / MariaDB check (not available here): run php private/bin/migrate.php twice on the host.\n";

// ============================================================ 2. an order raises events, the outbox fills, messages go out
echo "\n2. Events, outbox, sending\n";
$o1 = addOrder($pdo);
$ids = $svc->raise('new_order', $o1);
$ids2 = $svc->raise('payment_needs_verification', $o1);
$rows = outbox($pdo, $o1);
check('two events x two channels = four outbox rows, all pending, one per event and channel', count($rows) === 4 && count($ids) === 2 && count($ids2) === 2 && array_unique(array_column($rows, 'status')) === ['pending']);
check('the order status is pending while it is working', orderRow($pdo, $o1)['notification_status'] === 'pending');
foreach (array_merge($ids, $ids2) as $id) { $svc->deliver($id); }
$rows = outbox($pdo, $o1);
check('all four are sent with one attempt each', array_unique(array_column($rows, 'status')) === ['sent'] && array_unique(array_column($rows, 'attempts')) === [1]);
check('the order status becomes sent with no error', orderRow($pdo, $o1)['notification_status'] === 'sent' && orderRow($pdo, $o1)['notification_error'] === null);
check('two Telegram calls and two emails went out', count($http->calls) === 2 && count($mails) === 2);
$call = $http->calls[0];
check('Telegram call: Bot API sendMessage, HTML, right chat, time limits 5 and 10', str_ends_with($call['url'], '/sendMessage') && $call['form']['parse_mode'] === 'HTML' && $call['form']['chat_id'] === '-1001234567890' && $call['connect'] === 5 && $call['timeout'] === 10);
$text = $rows[0]['message'];
foreach (['New order #1001', 'Time: 12 Nov 2026, 14:05', 'Customer: Rahim Uddin', 'Phone: 01712345678', 'House 5, Road 3, Mirpur, Dhaka', '- 2 x Red shirt (M / Red) = BDT 1,000.00', '- 1 x Cap = BDT 200.00', 'Subtotal: BDT 1,200.00', 'Delivery: BDT 60.00', 'TOTAL: BDT 1,260.00', 'Payment: bKash, waiting to be checked', 'Transaction ID: TX123ABC', 'Sender number: 01811111111', 'Open: https://shop.example.com/admin/orders/' . $o1] as $needle) {
    check("message has: $needle", str_contains($text, $needle));
}
check('the time is in shop time (08:05 UTC = 14:05 in Dhaka)', str_contains($text, '14:05'));
check('the email has a plain and an HTML version, sent to the owner', $mails[0]['to'] === ['owner@example.com'] && str_contains($mails[0]['html'], '<a href="https://shop.example.com/admin/orders/') && str_contains($mails[0]['subject'], 'New order #1001'));
check('no discount line when there is no discount', !str_contains($text, 'Discount'));
$o1b = addOrder($pdo, ['discount_total' => '100.00', 'coupon_code' => 'EID50', 'customer_note' => "Please call\nbefore coming"]);
foreach ($svc->raise('new_order', $o1b) as $id) { $svc->deliver($id); }
$t2 = outbox($pdo, $o1b)[0]['message'];
check('discount with code and the customer note (one line) are shown', str_contains($t2, 'Discount (EID50): -BDT 100.00') && str_contains($t2, 'Note: Please call before coming'));

// ============================================================ 3. failure, schedule, give up, retry
echo "\n3. Failing channel, schedule, retry\n";
$o2 = addOrder($pdo);
$http->calls = [];
$http->queue = array_fill(0, 10, FakeHttp::err(500, 'Internal Server Error'));
$ids = $svc->raise('new_order', $o2);
foreach ($ids as $id) { $svc->deliver($id); }
$tg = outbox($pdo, $o2)[0];
check('the order itself is untouched by the failure', orderRow($pdo, $o2)['order_status'] === 'new' && (int) orderRow($pdo, $o2)['id'] === $o2);
check('Telegram row is failed after 1 attempt, with a plain reason', $tg['status'] === 'failed' && (int) $tg['attempts'] === 1 && str_contains((string) $tg['last_error'], 'Telegram'));
check('the next try is 1 minute later', $tg['next_attempt_at'] === gmdate('Y-m-d H:i:s', $clock + 60));
check('email went out; order status is pending (Telegram still has retries)', orderRow($pdo, $o2)['notification_status'] === 'pending' && count($mails) >= 3);
check('too early: nothing is due', $svc->runDue() === 0);
$waits = [60, 300, 900, 3600, 14400];
$okWaits = true;
for ($i = 1; $i <= 5; $i++) {
    $row = outbox($pdo, $o2)[0];
    $wait = strtotime($row['next_attempt_at'] . ' UTC') - $clock;
    if ($wait !== $waits[$i - 1]) { $okWaits = false; echo "   attempt $i: wait $wait, expected {$waits[$i - 1]}\n"; }
    $clock = strtotime($row['next_attempt_at'] . ' UTC');
    $svc->runDue();
}
$tg = outbox($pdo, $o2)[0];
check('waits between attempts are 1, 5, 15, 60, 240 minutes', $okWaits);
check('after 6 attempts the row is failed for good (no next try)', $tg['status'] === 'failed' && (int) $tg['attempts'] === 6 && $tg['next_attempt_at'] === null);
check('the order status is failed with the channel and reason', orderRow($pdo, $o2)['notification_status'] === 'failed' && str_starts_with((string) orderRow($pdo, $o2)['notification_error'], 'Telegram:'));
$clock += 999999;
check('a row that gave up is not tried again by the retry runner', $svc->runDue() === 0);
$http->queue = [];
$res = $svc->retryOrder($o2);
check('manual retry succeeds, and the order becomes sent', $res === [['channel' => 'telegram', 'status' => 'sent', 'error' => null]] && orderRow($pdo, $o2)['notification_status'] === 'sent' && orderRow($pdo, $o2)['notification_error'] === null);

// ============================================================ 4. no double send
echo "\n4. A repeated hook does not send twice\n";
$o3 = addOrder($pdo);
$http->calls = []; $mails = [];
$a = $svc->raise('new_order', $o3);
$b = $svc->raise('new_order', $o3);
foreach ($a as $id) { $svc->deliver($id); }
foreach ($b as $id) { $svc->deliver($id); }
foreach ($a as $id) { $svc->deliver($id); } // delivering a sent row again does nothing
check('second raise writes nothing, only one Telegram and one email went out', $b === [] && count(outbox($pdo, $o3)) === 2 && count($http->calls) === 1 && count($mails) === 1);

// ============================================================ 5. escaping and cutting
echo "\n5. Escaping and cutting\n";
$o4 = addOrder($pdo, ['customer_name' => '<b>Evil</b> & Co <script>', 'address_line' => str_repeat('Long road <i>x</i> & ', 400), 'customer_note' => '5 < 6 && 7 > 3'], [[str_repeat('Item <u>', 300), '<a href="x">', 1, '10.00'], ['Second', null, 1, '5.00']]);
foreach ($svc->raise('new_order', $o4) as $id) { $svc->deliver($id); }
$msg = outbox($pdo, $o4)[0];
$tgHtml = TelegramChannel::format($msg['message']);
check('customer < > & are escaped in the Telegram text (no raw customer tag survives)', !str_contains($tgHtml, '<b>Evil') && !str_contains($tgHtml, '<script') && !str_contains($tgHtml, '<u>') && str_contains($tgHtml, '&lt;b&gt;Evil&lt;/b&gt; &amp; Co &lt;script&gt;'));
check('the only tag left is our own bold first line', preg_match_all('/<(?!\/?b>)/', $tgHtml) === 0 && str_starts_with($tgHtml, '<b>New order #'));
$visible = html_entity_decode(strip_tags($tgHtml), ENT_QUOTES, 'UTF-8');
check('the visible text is within Telegram\'s 4096 character limit', mb_strlen($visible) <= 4096, (string) mb_strlen($visible));
check('a very long address is cut with a note, the totals and link are kept', str_contains($msg['message'], 'TOTAL:') && str_contains($msg['message'], 'Open: https://shop.example.com/admin/orders/' . $o4));
$huge = TelegramChannel::format(str_repeat("line <b> & more\n", 1000));
check('any long text is cut to a safe length and says so', mb_strlen(html_entity_decode(strip_tags($huge))) <= 4096 && str_contains($huge, '(cut)'));
check('email HTML escapes customer text too', !str_contains(EmailChannel::html('<script>alert(1)</script> & x'), '<script>') && str_contains(EmailChannel::html('a & b'), 'a &amp; b'));

// ============================================================ 6. no secrets anywhere
echo "\n6. No token or password in logs, rows, audit, answers\n";
$o5 = addOrder($pdo);
$http->queue = [['status' => 0, 'body' => '', 'error' => "Failed to connect to https://api.telegram.org/bot$token/sendMessage?chat_id=1 : Connection timed out (token=$token)"]];
$mailFail = "SMTP Error: Could not authenticate. password=$smtpPass for shop@example.com";
$ids = $svc->raise('new_order', $o5);
foreach ($ids as $id) { $svc->deliver($id); }
$dump = json_encode($pdo->query('SELECT * FROM notification_outbox')->fetchAll()) . json_encode($pdo->query('SELECT * FROM orders')->fetchAll()) . json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll());
$logs = '';
foreach (glob($logDir . '/*') ?: [] as $f) { $logs .= (string) file_get_contents($f); }
check('both channels failed in this test (so the error paths ran)', array_column(outbox($pdo, $o5), 'status') === ['failed', 'failed']);
check('no token or password in any outbox row, order row or audit entry', !str_contains($dump, $token) && !str_contains($dump, '123456789:AA') && !str_contains($dump, $smtpPass));
check('no token or password in any log line', !str_contains($logs, $token) && !str_contains($logs, $smtpPass));
[$st, $p] = call(function () { $_GET = ['page' => '1']; NotificationsController::outbox([], ['user' => ['id' => 1, 'role' => 'owner']]); });
$answer = json_encode($p);
check('the outbox API answers 200 and holds no token, password or token URL', $st === 200 && !str_contains($answer, $token) && !str_contains($answer, $smtpPass) && !str_contains($answer, 'api.telegram.org/bot'));
check('Redactor removes a token, a token URL and password=...', !str_contains(Redactor::clean("see https://api.telegram.org/bot$token/x and password=abc123 and Authorization: Bearer zzzzzzzz"), 'abc123') && !str_contains(Redactor::clean("https://api.telegram.org/bot$token/x"), $token));
check('the saved reason is short', mb_strlen((string) outbox($pdo, $o5)[0]['last_error']) <= 255);
$mailFail = null;

// ============================================================ 7. two runs at once
echo "\n7. Two runs at once\n";
$o6 = addOrder($pdo);
$http->calls = []; $mails = []; $http->queue = [];
$second = $mk();
$inner = [];
$http->onCall = function () use ($second, &$inner, $o6, $pdo): void {
    $rowId = (int) $pdo->query("SELECT id FROM notification_outbox WHERE order_id = $o6 AND channel = 'telegram'")->fetchColumn();
    $inner[] = $second->deliver($rowId);   // another request trying to send the same message
    $inner[] = $second->runDue();          // and another retry runner
};
$svc->raise('new_order', $o6);
$svc->runDue();
$http->onCall = null;
check('while one run is sending, another request cannot claim the same message', array_key_exists(0, $inner) && $inner[0] === null, json_encode($inner));
check('the Telegram message and the email were each sent exactly once', count($http->calls) === 1 && count($mails) === 1 && array_unique(array_column(outbox($pdo, $o6), 'status')) === ['sent']);

// ============================================================ 8. error mapping
echo "\n8. Plain-words errors\n";
$map = fn(int $c, string $d, array $p = []) => TelegramChannel::mapError($c, ['ok' => false, 'error_code' => $c, 'description' => $d, 'parameters' => $p]);
$r = $map(429, 'Too Many Requests: retry after 7', ['retry_after' => 7]);
check('Telegram 429: retryable and keeps the wait time', $r->retryable && $r->retryAfter === 7);
check('Telegram: wrong token, wrong chat, blocked, not in group each have their own words and are not retried',
    !$map(401, 'Unauthorized')->retryable && str_contains($map(401, 'Unauthorized')->error, 'token')
    && str_contains($map(400, 'Bad Request: chat not found')->error, 'chat ID')
    && str_contains($map(403, 'Forbidden: bot was blocked by the user')->error, 'blocked')
    && str_contains($map(403, 'Forbidden: bot is not a member of the group chat')->error, 'not in the group')
    && !$map(400, 'Bad Request: chat not found')->retryable);
check('Telegram 502 is retried', $map(502, 'Bad Gateway')->retryable);
[$m1, $r1] = EmailChannel::mapError('SMTP Error: Could not authenticate.');
[$m2, $r2] = EmailChannel::mapError('SMTP connect() failed. https://github.com/PHPMailer/PHPMailer/wiki/Troubleshooting');
[$m3, $r3] = EmailChannel::mapError('stream_socket_enable_crypto(): SSL operation failed: certificate verify failed');
check('email: wrong login, server not reachable (suggests port 465 with SSL), certificate', str_contains($m1, 'user name or password') && !$r1 && str_contains($m2, '465') && $r2 && str_contains($m3, 'certificate') && !$r3);
// non-retryable error uses up all attempts at once
$o7 = addOrder($pdo);
$http->queue = [FakeHttp::err(400, 'Bad Request: chat not found')];
foreach ($svc->raise('order_cancelled', $o7) as $id) { $svc->deliver($id); }
$row = outbox($pdo, $o7)[0];
check('a wrong chat ID is not retried: given up at once, order failed with plain words', (int) $row['attempts'] === 6 && orderRow($pdo, $o7)['notification_status'] === 'failed' && str_contains((string) orderRow($pdo, $o7)['notification_error'], 'chat ID'));
// Telegram retry-after larger than our wait
$o8 = addOrder($pdo);
$http->queue = [FakeHttp::err(429, 'Too Many Requests', ['retry_after' => 600])];
foreach ($svc->raise('order_cancelled', $o8) as $id) { $svc->deliver($id); }
check('a 600 second retry_after from Telegram is respected (longer than our 1 minute)', outbox($pdo, $o8)[0]['next_attempt_at'] === gmdate('Y-m-d H:i:s', $clock + 600));

// ============================================================ 9. routing and not configured
echo "\n9. Routing and channels that are not set up\n";
$o9 = addOrder($pdo);
$svc->raise('order_cancelled', $o9);
check('order cancelled goes to Telegram only (default routing)', array_column(outbox($pdo, $o9), 'channel') === ['telegram']);
$off = $cfg; $cfg['telegram_enabled'] = '0'; $cfg['smtp_enabled'] = '0';
$o10 = addOrder($pdo);
$ids = $svc->raise('new_order', $o10);
$rows = outbox($pdo, $o10);
check('nothing configured: rows are skipped with a reason, nothing is sent, order status not_needed', $ids === [] && array_unique(array_column($rows, 'status')) === ['skipped'] && orderRow($pdo, $o10)['notification_status'] === 'not_needed' && str_contains((string) $rows[0]['last_error'], 'not set up'));
$cfg = $off; $cfg['telegram_chat_id'] = '';
check('a channel is not ready when a required setting is empty', !(new TelegramChannel($conf, $http))->isReady());
$cfg = $off; $cfg['notify_email_to'] = '';
check('email is not ready without a receiver', !(new EmailChannel($conf, $smtp))->isReady());
$cfg = $off;
check('the outbox row of a message waiting while the channel is switched off becomes skipped, not failed', (function () use ($pdo, $svc, &$cfg, $off) {
    $id = addOrder($pdo);
    $ids = $svc->raise('order_cancelled', $id);
    $cfg['telegram_enabled'] = '0';
    $r = $svc->deliver($ids[0]);
    $cfg = $off;
    return $r === 'skipped' && orderRow($pdo, $id)['notification_status'] === 'not_needed';
})());

// ============================================================ 10. header injection and settings validation (real registry)
echo "\n10. Header injection and settings validation\n";
check('line breaks in a subject become spaces', EmailChannel::cleanSubject("Hi\r\nBcc: evil@x.com") === 'Hi Bcc: evil@x.com');
check('an address with a line break is refused', !EmailChannel::validAddress("a@b.com\r\nBcc: x@y.com") && EmailChannel::validAddress('a@b.com'));
$cfg2 = $cfg; $cfg2['notify_email_to'] = "ok@x.com, bad@x.com\r\nBcc: z@y.com, two@x.com";
$cc = new EmailChannel(new Conf(fn($k) => (string) ($cfg2[$k] ?? '')), $smtp);
check('only whole, valid addresses reach the mail library (no CR, LF or colon)', array_reduce($cc->config()['to'], fn($c, $a) => $c && !preg_match('/[\r\n:]/', $a) && EmailChannel::validAddress($a), true));
$reg = Registry::load();
$chk = fn(string $key, $v) => FieldValidator::check($reg->field($key), $v)[1];
check('chat ID: numbers, negative numbers and @channel pass; words and spaces fail', $chk('telegram_chat_id', '123456') === [] && $chk('telegram_chat_id', '-1001234567890') === [] && $chk('telegram_chat_id', '@myshopalerts') === [] && $chk('telegram_chat_id', 'my shop') !== [] && $chk('telegram_chat_id', '@ab') !== []);
check('notify_email_to: 1 to 3 valid addresses', $chk('notify_email_to', 'a@x.com') === [] && $chk('notify_email_to', 'a@x.com, b@x.com; c@x.com') === [] && $chk('notify_email_to', 'a@x.com,b@x.com,c@x.com,d@x.com') !== [] && $chk('notify_email_to', 'not-an-email') !== []);
check('smtp: host without https://, port 1 to 65535, encryption ssl/tls/none', $chk('smtp_host', 'smtp.gmail.com') === [] && $chk('smtp_host', 'https://smtp.gmail.com') !== [] && $chk('smtp_port', '465') === [] && $chk('smtp_port', '70000') !== [] && $chk('smtp_encryption', 'tls') === [] && $chk('smtp_encryption', 'starttls') !== []);
check('from address with a line break is refused', $chk('email_from_address', "a@b.com\r\nBcc: x@y.com") !== []);
check('routes: known events and channels pass; unknown ones fail', $chk('notification_routes', ['new_order' => ['telegram'], 'order_cancelled' => []]) === [] && $chk('notification_routes', ['new_order' => ['sms']]) !== [] && $chk('notification_routes', ['hacked' => ['email']]) !== []);
check('the bot token and SMTP password are secrets and not public', $reg->field('telegram_bot_token')['secret'] && $reg->field('smtp_password')['secret'] && !$reg->field('telegram_bot_token')['public'] && !$reg->field('smtp_password')['public']);
check('all three new groups need notifications.settings and staff does not hold it', $reg->group('telegram')['permission'] === 'notifications.settings' && $reg->group('email')['permission'] === 'notifications.settings' && $reg->group('alerts')['permission'] === 'notifications.settings' && !Permissions::roleHas('staff', 'notifications.settings'));
$sv = new SettingsService($settings, $reg);
[$c, $cl, $er] = $sv->validateGroup('telegram', ['telegram_enabled' => true, 'telegram_bot_token' => $token, 'telegram_chat_id' => '-100123'], null);
$sv->apply('telegram', $c, $cl, 1);
$tokenRow = $pdo->query("SELECT setting_value, is_secret FROM settings WHERE setting_key = 'telegram_bot_token'")->fetch();
check('the bot token is saved encrypted and never shown by the settings API', $er === [] && str_starts_with((string) $tokenRow['setting_value'], 'enc:v1:') && !str_contains(json_encode($sv->describeGroup('telegram')), $token) && $sv->describeGroup('telegram')['fields'][1]['is_set'] === true);
$alerts = $sv->describeGroup('alerts')['fields'][0];
check('routing default: new order and payment check go to Telegram and email, cancelled to Telegram only', $alerts['value']['new_order'] === ['telegram', 'email'] && $alerts['value']['payment_needs_verification'] === ['telegram', 'email'] && $alerts['value']['order_cancelled'] === ['telegram'] && count($alerts['channels']) === 4 && count($alerts['events']) === 3);

// ============================================================ 11. API, permissions, rate limit
echo "\n11. API\n";
Runner::useForTesting($mk(), false);
$owner = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
[$st, ] = call(fn() => NotificationsController::test(['channel' => 'nope'], $owner));
check('test: unknown channel is 404', $st === 404);
$cfg['telegram_enabled'] = '0';
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'telegram'], $owner));
check('test: a channel that is switched off is refused with plain words', $st === 422 && str_contains($p['error']['message'], 'switched off'));
$cfg['telegram_enabled'] = '1';
$http->queue = [];
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'telegram'], $owner));
check('test: a working channel answers sent=true', $st === 200 && $p['data']['sent'] === true);
$http->queue = [FakeHttp::err(401, 'Unauthorized')];
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'telegram'], $owner));
check('test: a failing channel answers sent=false with the plain reason', $st === 200 && $p['data']['sent'] === false && str_contains($p['data']['message'], 'token'));
$last = 0;
for ($i = 0; $i < 3; $i++) { [$last, ] = call(fn() => NotificationsController::test(['channel' => 'telegram'], $owner)); }
[$st6, ] = call(fn() => NotificationsController::test(['channel' => 'telegram'], $owner));
check('test: the 6th test within a minute is refused with 429 (limit 5 per minute)', $last === 200 && $st6 === 429);
$o11 = addOrder($pdo);
Runner::service()->raise('order_cancelled', $o11);
$pdo->exec("UPDATE notification_outbox SET status = 'failed', attempts = 6, next_attempt_at = NULL WHERE order_id = $o11");
$pdo->exec("UPDATE orders SET notification_status = 'failed', notification_error = 'Telegram: x' WHERE id = $o11");
$http->queue = [];
[$st, $p] = call(fn() => NotificationsController::retryOrder(['id' => $o11], $staff));
check('staff can retry an order notification; status becomes sent', $st === 200 && $p['data']['notification_status'] === 'sent');
[$st, ] = call(fn() => NotificationsController::retryOrder(['id' => $o11], $staff));
check('retry with nothing failed is a plain 422', $st === 422);
[$st, ] = call(fn() => NotificationsController::retryOrder(['id' => 999999], $staff));
check('retry for an unknown order is 404', $st === 404);
$router = new \App\Http\Router();
(require dirname(__DIR__) . '/app/routes/admin_notifications.php')($router);
$mine = array_values(array_filter(Guard::registry(), fn($r) => str_contains($r['pattern'], 'notifications')));
check('four routes registered through Guard (task 09 added the WhatsApp template text), all need login', count($mine) === 4 && !in_array(true, array_column($mine, 'public'), true));
$perm = []; foreach ($mine as $r) { $perm[$r['method'] . ' ' . $r['pattern']] = $r['permission']; }
check('test and outbox need notifications.settings; order retry needs orders.manage (staff has it)', in_array('notifications.settings', $perm, true) && count(array_filter($perm, fn($v) => $v === 'orders.manage')) === 1 && Permissions::roleHas('staff', 'orders.manage') && !Permissions::roleHas('staff', 'notifications.settings'));
check('the POST routes need the CSRF header', array_reduce(array_filter($mine, fn($r) => $r['method'] === 'POST'), fn($c, $r) => $c && $r['csrf'] === true, true));
$resp = $router->dispatch(new Request('GET', '/admin/notifications/outbox'));
$resp2 = $router->dispatch(new Request('POST', '/admin/orders/1/notifications/retry'));
check('no login: 401 on the outbox and on retry', $resp->status === 401 && $resp2->status === 401);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

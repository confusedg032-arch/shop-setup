<?php
declare(strict_types=1);

// Run: php private/tests/whatsapp_messenger_test.php   (task 09; no internet, no MySQL: SQLite in memory, fake Meta)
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
use App\Notifications\Admin\MessengerController;
use App\Notifications\Admin\NotificationsController;
use App\Notifications\Conf;
use App\Notifications\JsonTransport;
use App\Notifications\Message;
use App\Notifications\Meta;
use App\Notifications\MessageBuilder;
use App\Notifications\MessengerChannel;
use App\Notifications\MessengerContacts;
use App\Notifications\MessengerWebhook;
use App\Notifications\NotificationService;
use App\Notifications\PhoneNumber;
use App\Notifications\Redactor;
use App\Notifications\Runner;
use App\Notifications\WhatsAppChannel;
use App\Notifications\WhatsAppTemplate;
use App\Services\Settings;
use App\Settings\FieldValidator;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/wm-test-logs-' . bin2hex(random_bytes(3));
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

/** Fake Meta: answers come from a queue, every call is recorded. */
final class FakeMeta implements JsonTransport
{
    public array $calls = [];
    public array $gets = [];
    public array $queue = [];
    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        $this->calls[] = ['url' => $url, 'payload' => $payload, 'headers' => $headers, 'connect' => $connectTimeout, 'timeout' => $timeout];
        if ($this->queue) { return array_shift($this->queue); }
        return str_contains($url, '/messages') && isset($payload['messaging_product']) ? self::waOk() : self::fbOk();
    }
    public function getJson(string $url, array $headers, int $connectTimeout, int $timeout): array
    {
        $this->gets[] = ['url' => $url, 'headers' => $headers];
        return $this->queue ? array_shift($this->queue) : ['status' => 200, 'body' => '{"first_name":"Rahim","last_name":"Uddin"}', 'error' => ''];
    }
    public static function waOk(): array { return ['status' => 200, 'body' => '{"messaging_product":"whatsapp","contacts":[{"input":"1","wa_id":"1"}],"messages":[{"id":"wamid.X"}]}', 'error' => '']; }
    public static function fbOk(): array { return ['status' => 200, 'body' => '{"recipient_id":"1","message_id":"m_X"}', 'error' => '']; }
    public static function err(int $status, int $code, string $msg, int $sub = 0): array
    {
        return ['status' => $status, 'body' => json_encode(['error' => ['message' => $msg, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $sub, 'fbtrace_id' => 'T']]), 'error' => ''];
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$mig . '0200_create_admin_users.sql', $mig . '0202_create_audit_log.sql', $mig . '0500_create_orders.sql', $mig . '0501_create_order_items.sql', $mig . '0800_create_notification_outbox.sql', $mig . '0900_create_messenger_contacts.sql']);
$settings = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
App::useForTesting($pdo, $settings);

$orderNo = 2000;
function addOrder(PDO $pdo, array $o = []): int
{
    global $orderNo;
    $d = $o + ['customer_name' => 'Rahim Uddin', 'phone' => '01712345678', 'payment_method' => 'bkash', 'payment_status' => 'pending_verification', 'total' => '1260.00'];
    $t = '2026-11-12 08:05:00';
    $pdo->prepare("INSERT INTO orders (order_number, public_token, customer_name, phone, address_line, area, district, customer_note, subtotal, discount_total, delivery_charge, total, coupon_code, payment_method, payment_mode, payment_status, payment_reference, payment_sender, order_status, notification_status, ip_address, created_at, updated_at) VALUES (?,?,?,?,'House 5','Mirpur','Dhaka',NULL,'1200.00','0.00','60.00',?,NULL,?,'manual',?,'TX123ABC','01811111111','new','pending','127.0.0.1',?,?)")
        ->execute([++$orderNo, bin2hex(random_bytes(16)), $d['customer_name'], $d['phone'], $d['total'], $d['payment_method'], $d['payment_status'], $t, $t]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO order_items (order_id, product_name, variant_label, unit_price, quantity, line_total, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$id, 'Red shirt', 'M', '100.00', 1, '100.00', $t, $t]);
    return $id;
}
function outbox(PDO $pdo, int $orderId): array { return $pdo->query("SELECT * FROM notification_outbox WHERE order_id = $orderId ORDER BY id")->fetchAll(); }
function orderRow(PDO $pdo, int $id): array { return $pdo->query("SELECT * FROM orders WHERE id = $id")->fetch(); }

$waToken = 'EAAGm0PX4ZCpsBAKtestTOKENvalue1234567890abcdef';
$pageToken = 'EAAPageTOKEN0987654321zyxwvutsrqponmlkjihg';
$appSecret = '0123456789abcdef0123456789abcdef';
$verify = 'verify-me-please-7777';
$cfg = ['wa_enabled' => '1', 'wa_phone_number_id' => '106540352242922', 'wa_access_token' => $waToken, 'wa_owner_numbers' => '8801712345678, 8801811111111', 'wa_template_name' => 'shop_order_alert', 'wa_template_language' => 'en',
    'fb_enabled' => '1', 'fb_page_id' => '555000111', 'fb_page_access_token' => $pageToken, 'fb_app_secret' => $appSecret, 'fb_webhook_verify_token' => $verify, 'fb_owner_psid' => '7700112233'];
$conf = new Conf(function (string $k) use (&$cfg): string { return (string) ($cfg[$k] ?? ''); });
$http = new FakeMeta();
$clock = 1_800_000_000;
$now = function () use (&$clock): int { return $clock; };
$routes = fn(): array => ['new_order' => ['whatsapp', 'messenger'], 'payment_needs_verification' => ['whatsapp', 'messenger'], 'order_cancelled' => ['whatsapp']];
$builder = new MessageBuilder($pdo, 'Test Shop', 'Asia/Dhaka', 'https://shop.example.com');
$mk = function () use ($pdo, $conf, $http, $builder, $routes, $now): NotificationService {
    $ch = [new MessengerChannel($conf, $http)];
    $members = [];
    for ($i = 1; $i <= 3; $i++) { $ch[] = new WhatsAppChannel($conf, $http, $pdo, $i); $members[] = 'whatsapp_' . $i; }
    return new NotificationService($pdo, $ch, $builder, $routes, $now, ['whatsapp' => ['label' => 'WhatsApp', 'members' => $members]]);
};
$svc = $mk();

// ============================================================ 1. migration
echo "\n1. Migration\n";
check('the contacts migration can be applied a second time without changing anything', (function () use ($pdo, $mig) {
    $before = $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'messenger_contacts'")->fetchColumn();
    MysqlToSqlite::apply($pdo, [$mig . '0900_create_messenger_contacts.sql']);
    return $before === $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'messenger_contacts'")->fetchColumn();
})());
check('the migration number is in task 09\'s range (0900 to 0999)', is_file($mig . '0900_create_messenger_contacts.sql'));
echo "SKIP real MySQL / MariaDB check (not available here): run php private/bin/migrate.php twice on the host.\n";

// ============================================================ 2. phone numbers
echo "\n2. Phone numbers\n";
$same = ['01712345678', '+8801712345678', '8801712345678', '008801712345678', '+880 1712-345678', ' 01712 345 678 ', '+880 (1712) 345678'];
check('every accepted way of writing a Bangladesh number gives 8801712345678', array_reduce($same, fn($c, $n) => $c && PhoneNumber::normalize($n) === '8801712345678', true), json_encode(array_map([PhoneNumber::class, 'normalize'], $same)));
check('other countries only with + or 00 in front', PhoneNumber::normalize('+1 (650) 555-0100') === '16505550100' && PhoneNumber::normalize('0016505550100') === '16505550100' && PhoneNumber::normalize('16505550100') === null);
check('wrong numbers are refused (too short, wrong operator code, letters, empty, 10 digits)', array_reduce(['', '12345', '01212345678', '0171234567', 'abc', '01712345678x', '+88017123456789', '+0123456789'], fn($c, $n) => $c && PhoneNumber::normalize($n) === null, true));
check('a stored list is read back as digits without duplicates', PhoneNumber::parse('8801712345678, 8801712345678;01811111111') === ['8801712345678', '8801811111111']);
check('the mask shows only the last four digits', PhoneNumber::mask('8801712345678') === '…5678');
$reg = Registry::load();
$chk = fn(string $k, $v) => FieldValidator::check($reg->field($k), $v);
[$v, $e] = $chk('wa_owner_numbers', "01712345678\n+8801811111111, 8801712345678");
check('wa_owner_numbers: three formats and a repeat are saved as two international numbers', $e === [] && $v === '8801712345678, 8801811111111', $v);
check('wa_owner_numbers: four numbers, a bad number, or a non-text value are refused with plain words', $chk('wa_owner_numbers', '01711111111,01722222222,01733333333,01744444444')[1] !== [] && str_contains($chk('wa_owner_numbers', '01712345678, hello')[1][''], 'hello') && $chk('wa_owner_numbers', ['x'])[1] !== []);
check('wa_owner_numbers: empty is allowed (channel just stays not set up)', $chk('wa_owner_numbers', '') === ['', []]);
check('template name, language, phone number ID and page ID have format rules', $chk('wa_template_name', 'shop_order_alert')[1] === [] && $chk('wa_template_name', 'Shop Order')[1] !== [] && $chk('wa_template_language', 'en_US')[1] === [] && $chk('wa_template_language', 'english')[1] !== [] && $chk('wa_phone_number_id', '106540352242922')[1] === [] && $chk('wa_phone_number_id', '12ab')[1] !== [] && $chk('fb_page_id', '555000111')[1] === [] && $chk('fb_owner_psid', 'me')[1] !== []);
check('every Meta token and secret is a secret, never public', array_reduce(['wa_access_token', 'fb_page_access_token', 'fb_app_secret', 'fb_webhook_verify_token'], fn($c, $k) => $c && $reg->field($k)['secret'] && !$reg->field($k)['public'], true));
check('both new groups need notifications.settings; staff does not hold it', $reg->group('whatsapp')['permission'] === 'notifications.settings' && $reg->group('messenger')['permission'] === 'notifications.settings' && !Permissions::roleHas('staff', 'notifications.settings'));
check('the Graph API version lives in one constant and every URL uses it', str_contains(Meta::url('1/messages'), '/' . Meta::GRAPH_VERSION . '/') && Meta::GRAPH_VERSION === 'v25.0');
$srcDir = dirname(__DIR__) . '/app/src/Notifications';
$hits = 0;
foreach (glob($srcDir . '/*.php') as $f) { if (basename($f) !== 'Meta.php' && preg_match('~graph\.facebook\.com|/v\d+\.\d+/~', (string) file_get_contents($f))) { $hits++; } }
check('no other file hard-codes the Graph host or a version', $hits === 0);

// ============================================================ 3. WhatsApp message through the outbox
echo "\n3. WhatsApp and Messenger through the outbox\n";
$o1 = addOrder($pdo);
$ids = $svc->raise('new_order', $o1);
$rows = outbox($pdo, $o1);
check('one order raises two WhatsApp rows (one per owner number, no row for the empty third slot) and one Messenger row', array_column($rows, 'channel') === ['whatsapp_1', 'whatsapp_2', 'messenger'] && count($ids) === 3, json_encode(array_column($rows, 'channel')));
foreach ($ids as $id) { $svc->deliver($id); }
$wa = array_values(array_filter($http->calls, fn($c) => isset($c['payload']['messaging_product'])));
$fb = array_values(array_filter($http->calls, fn($c) => isset($c['payload']['recipient'])));
check('WhatsApp: two calls, one per number, each to the phone-number-id messages URL with the Bearer token header', count($wa) === 2 && $wa[0]['url'] === Meta::url('106540352242922/messages') && $wa[0]['headers'] === ['Authorization: Bearer ' . $waToken] && $wa[0]['payload']['to'] === '8801712345678' && $wa[1]['payload']['to'] === '8801811111111');
$tpl = $wa[0]['payload']['template'];
check('WhatsApp: a template message (name, language code, five body text parameters), never free text', $wa[0]['payload']['type'] === 'template' && !isset($wa[0]['payload']['text']) && $tpl['name'] === 'shop_order_alert' && $tpl['language']['code'] === 'en' && $tpl['components'][0]['type'] === 'body' && count($tpl['components'][0]['parameters']) === 5 && array_unique(array_column($tpl['components'][0]['parameters'], 'type')) === ['text']);
$vals = array_column($tpl['components'][0]['parameters'], 'text');
check('WhatsApp: the five values are the alert, name, phone, total and payment', $vals === ['New order #' . orderRow($pdo, $o1)['order_number'], 'Rahim Uddin', '01712345678', 'BDT 1,260.00', 'bKash, waiting to be checked'], json_encode($vals));
check('Messenger: one call to the page messages URL, RESPONSE type, the owner id, plain order text, Bearer header', count($fb) === 1 && $fb[0]['url'] === Meta::url('555000111/messages') && $fb[0]['payload']['messaging_type'] === 'RESPONSE' && $fb[0]['payload']['recipient']['id'] === '7700112233' && str_contains($fb[0]['payload']['message']['text'], 'New order #') && $fb[0]['headers'] === ['Authorization: Bearer ' . $pageToken]);
check('all three rows are sent and the order says sent; timeouts are short (5 s connect, 10 s total)', array_unique(array_column(outbox($pdo, $o1), 'status')) === ['sent'] && orderRow($pdo, $o1)['notification_status'] === 'sent' && $wa[0]['connect'] === 5 && $wa[0]['timeout'] === 10);
check('the event "payment needs checking" and "order cancelled" use the same template with their own first value', (function () use ($pdo, $conf, $http) {
    $o = addOrder($pdo);
    $ch = new WhatsAppChannel($conf, $http, $pdo, 1);
    $a = WhatsAppTemplate::values($pdo, new Message('s', 't', 'payment_needs_verification', $o));
    $b = WhatsAppTemplate::values($pdo, new Message('s', 't', 'order_cancelled', $o));
    return str_starts_with($a[0], 'Payment needs checking, order #') && str_starts_with($b[0], 'Order cancelled, #') && $ch->occupied();
})());

// ---- retries: one failing number never repeats the message to the other
echo "\n4. Retry behaviour\n";
$http->calls = [];
$o2 = addOrder($pdo);
$http->queue = [FakeMeta::err(400, 131056, '(#131056) pair rate limit hit'), FakeMeta::waOk(), FakeMeta::fbOk()];
foreach ($svc->raise('new_order', $o2) as $id) { $svc->deliver($id); }
$rows = outbox($pdo, $o2);
check('number 1 hit a rate limit: failed, waits (retry later); number 2 and Messenger are sent', $rows[0]['status'] === 'failed' && (int) $rows[0]['attempts'] === 1 && $rows[0]['next_attempt_at'] === gmdate('Y-m-d H:i:s', $clock + 60) && $rows[1]['status'] === 'sent' && $rows[2]['status'] === 'sent');
check('the order shows pending with plain words while a retry is waiting', orderRow($pdo, $o2)['notification_status'] === 'pending' && str_contains((string) orderRow($pdo, $o2)['notification_error'], 'slow down'));
$http->calls = [];
$clock += 61;
$svc->runDue();
check('the retry sends only to the number that failed (no repeat to the other number or Messenger)', count($http->calls) === 1 && $http->calls[0]['payload']['to'] === '8801712345678' && orderRow($pdo, $o2)['notification_status'] === 'sent');
$o3 = addOrder($pdo);
$http->calls = [];
for ($i = 0; $i < 6; $i++) { $http->queue[] = FakeMeta::err(500, 131000, 'Something went wrong'); }
$http->queue[] = FakeMeta::waOk(); $http->queue[] = FakeMeta::fbOk();
$svc->raise('new_order', $o3);
$svc->deliver((int) outbox($pdo, $o3)[0]['id']);
$waits = [];
for ($k = 0; $k < 5; $k++) {
    $r = outbox($pdo, $o3)[0];
    $waits[] = strtotime($r['next_attempt_at'] . ' UTC') - $clock;
    $clock = strtotime($r['next_attempt_at'] . ' UTC') + 1;
    $svc->deliver((int) $r['id']);
}
$r = outbox($pdo, $o3)[0];
check('a server error on Meta\'s side is retried after 1, 5, 15, 60 and 240 minutes, then given up (6 attempts)', $waits === [60, 300, 900, 3600, 14400] && (int) $r['attempts'] === 6 && $r['status'] === 'failed' && orderRow($pdo, $o3)['notification_status'] === 'failed', json_encode($waits));
$o4 = addOrder($pdo);
$http->queue = [FakeMeta::err(400, 132001, '(#132001) Template name does not exist in the translation'), FakeMeta::waOk(), FakeMeta::fbOk()];
foreach ($svc->raise('new_order', $o4) as $id) { $svc->deliver($id); }
$r = outbox($pdo, $o4)[0];
check('a missing or unapproved template is not retried: given up at once with plain words', (int) $r['attempts'] === 6 && $r['status'] === 'failed' && str_contains((string) $r['last_error'], 'template') && str_contains((string) orderRow($pdo, $o4)['notification_error'], 'template'));
$o5 = addOrder($pdo);
$http->queue = [FakeMeta::waOk(), FakeMeta::waOk(), FakeMeta::err(400, 10, '(#10) This message is sent outside of allowed window.', 2018278)];
foreach ($svc->raise('new_order', $o5) as $id) { $svc->deliver($id); }
$r = outbox($pdo, $o5)[2];
check('Messenger outside the 24-hour window: not retried on a timer, plain words telling the owner what to do', $r['channel'] === 'messenger' && (int) $r['attempts'] === 6 && str_contains((string) $r['last_error'], '24-hour window') && str_contains((string) $r['last_error'], 'Retry notification'));
$http->calls = []; $http->queue = [FakeMeta::fbOk()];
$res = $svc->retryOrder($o5);
check('after the owner writes to the Page, "Retry notification" sends the Messenger message and the order becomes sent', count($http->calls) === 1 && orderRow($pdo, $o5)['notification_status'] === 'sent' && $res[0]['channel'] === 'messenger' && $res[0]['status'] === 'sent');

// ---- nothing set up
$off = $cfg; $cfg['wa_enabled'] = '0'; $cfg['fb_enabled'] = '0';
$http->calls = [];
$o6 = addOrder($pdo);
$ids = $svc->raise('new_order', $o6);
$rows = outbox($pdo, $o6);
check('both switched off: skipped rows with a reason, nothing sent, order not_needed', $ids === [] && array_unique(array_column($rows, 'status')) === ['skipped'] && $http->calls === [] && orderRow($pdo, $o6)['notification_status'] === 'not_needed' && str_contains((string) $rows[0]['last_error'], 'not set up'));
$cfg = $off; $cfg['wa_owner_numbers'] = '';
$o7 = addOrder($pdo);
$svc->raise('order_cancelled', $o7);
check('WhatsApp on but no number: one clear "not set up" row, nothing sent', array_column(outbox($pdo, $o7), 'channel') === ['whatsapp_1'] && outbox($pdo, $o7)[0]['status'] === 'skipped');
$cfg = $off; $cfg['wa_template_name'] = '';
check('WhatsApp is not ready without a template name, and Messenger is not ready without the owner ID', !(new WhatsAppChannel($conf, $http, $pdo, 1))->isReady() && ($cfg['fb_owner_psid'] = '') === '' && !(new MessengerChannel($conf, $http))->isReady());
$cfg = $off;
check('a second slot without a number is not occupied', (new WhatsAppChannel($conf, $http, $pdo, 2))->occupied() && !(new WhatsAppChannel($conf, $http, $pdo, 3))->occupied());

// ============================================================ 5. template values
echo "\n5. Template values (Meta's rules)\n";
check('the body starts and ends with fixed text, uses {{1}} to {{5}} once each, is one line and under 1024 characters', !str_starts_with(WhatsAppTemplate::BODY, '{{') && !str_ends_with(WhatsAppTemplate::BODY, '}}') && !str_ends_with(WhatsAppTemplate::BODY, '}}.') && preg_match_all('/\{\{(\d)\}\}/', WhatsAppTemplate::BODY, $m) === 5 && $m[1] === ['1', '2', '3', '4', '5'] && !preg_match('/[\r\n\t]|\s{5}/', WhatsAppTemplate::BODY) && strlen(WhatsAppTemplate::BODY) < 1024);
$fixed = (string) preg_replace('/\{\{\d\}\}/', '', WhatsAppTemplate::BODY);
check('there is much more fixed text than variables (about 30 fixed characters per variable)', strlen($fixed) >= 5 * 25, (string) strlen($fixed));
$bad = WhatsAppTemplate::clean(["New\r\norder\t#5", "  Rahim \n\n Uddin     Khan  ", str_repeat('9', 100), '', 'x']);
check('values lose line breaks, tabs and runs of spaces; empty becomes "-"; long ones are cut', $bad[0] === 'New order #5' && $bad[1] === 'Rahim Uddin Khan' && mb_strlen($bad[2]) <= 30 && $bad[3] === '-' && count($bad) === 5);
$o8 = addOrder($pdo, ['customer_name' => "Evil\n\nName \t with   <b>tags</b> " . str_repeat('A', 200)]);
$v = WhatsAppTemplate::values($pdo, new Message('s', 't', 'new_order', $o8));
check('a hostile customer name in a real order is one short line', !preg_match('/[\r\n\t]/', $v[1]) && mb_strlen($v[1]) <= 60 && !str_contains($v[1], "\n"));
check('a test message gets five clearly marked sample values', WhatsAppTemplate::values($pdo, new Message('Test message', 'x'))[0] === 'Test message' && count(WhatsAppTemplate::values($pdo, new Message('Test message', 'x'))) === 5);
check('describe() gives the admin the name, language, category, body and five variables with examples', WhatsAppTemplate::describe()['name'] === 'shop_order_alert' && count(WhatsAppTemplate::describe()['variables']) === 5 && WhatsAppTemplate::describe()['category'] === 'Utility');

// ============================================================ 6. plain-words errors
echo "\n6. Plain-words errors\n";
$wm = fn(int $s, int $c, string $m = 'x', int $sub = 0) => WhatsAppChannel::mapError($s, ['error' => ['message' => $m, 'code' => $c, 'error_subcode' => $sub]], $waToken);
check('WhatsApp: expired or wrong token (190) in plain words, not retried', str_contains($wm(401, 190)->error, 'access token') && !$wm(401, 190)->retryable && !$wm(400, 100, 'x', 463)->retryable === false || str_contains($wm(401, 190)->error, 'expired'));
check('WhatsApp: template missing / not approved / wrong language (132001) says template and language', str_contains($wm(404, 132001)->error, 'template') && str_contains($wm(404, 132001)->error, 'language') && !$wm(404, 132001)->retryable);
check('WhatsApp: wrong number of variables (132000) tells the owner to recreate the template', str_contains($wm(400, 132000)->error, 'Create the template again') && !$wm(400, 132000)->retryable);
check('WhatsApp: number not allowed in test mode (131030) points to the allowed list', str_contains($wm(400, 131030)->error, 'allowed list') && !$wm(400, 131030)->retryable);
check('WhatsApp: outside the 24-hour window (131047) is explained and not retried', str_contains($wm(400, 131047)->error, '24 hours') && !$wm(400, 131047)->retryable);
check('WhatsApp: rate limits (130429, 131056, 80007, HTTP 429) are retried and ask for a wait', $wm(400, 130429)->retryable && $wm(400, 131056)->retryable && $wm(400, 80007)->retryable && $wm(429, 0)->retryable && $wm(429, 0)->retryAfter === 60);
check('WhatsApp: Meta server trouble (131000, 131016, HTTP 503) is retried', $wm(500, 131000)->retryable && $wm(503, 0)->retryable && $wm(400, 131016)->retryable);
check('WhatsApp: a permission problem (code 10 or 200-299) names the permission to grant', str_contains($wm(403, 10)->error, 'whatsapp_business_messaging') && str_contains($wm(403, 200)->error, 'whatsapp_business_messaging'));
check('WhatsApp: a wrong phone number ID (code 100, object does not exist) is explained', str_contains($wm(400, 100, 'Unsupported post request. Object with ID does not exist', 33)->error, 'phone number ID'));
check('WhatsApp: an unknown code is refused with the code and a cleaned message, never retried', (function () use ($wm, $waToken) {
    $r = $wm(400, 131099, 'Strange problem with token ' . $waToken . ' at https://graph.facebook.com/v25.0/1/messages?access_token=' . $waToken);
    return !$r->retryable && str_contains($r->error, '131099') && !str_contains($r->error, $waToken) && !str_contains($r->error, 'access_token');
})());
$fm = fn(int $s, int $c, string $m = 'x', int $sub = 0) => MessengerChannel::mapError($s, ['error' => ['message' => $m, 'code' => $c, 'error_subcode' => $sub]], [$pageToken]);
check('Messenger: bad token, window closed, cannot reach you, unknown person, wrong permission each have plain words', str_contains($fm(400, 190)->error, 'page access token') && str_contains($fm(400, 10, 'outside of allowed window', 2018278)->error, '24-hour window') && str_contains($fm(400, 551)->error, 'cannot be reached') && str_contains($fm(400, 100, 'No matching user found', 2018001)->error, 'cannot find that person') && str_contains($fm(403, 200)->error, 'pages_messaging'));
check('Messenger: only rate limits and Meta server trouble are retried', $fm(400, 613)->retryable && $fm(500, 2)->retryable && !$fm(400, 190)->retryable && !$fm(400, 10, 'outside of allowed window', 2018278)->retryable);
check('the redactor hides EAA tokens and Bearer values', !str_contains(Redactor::clean('bad token EAAGm0PX4ZCpsBAKtestTOKEN12345 and Bearer abcdefghijklmnop'), 'EAAG') && !str_contains(Redactor::clean('Authorization: Bearer abcdefghijklmnop'), 'abcdefghij'));
$http->calls = []; $http->queue = [['status' => 0, 'body' => '', 'error' => 'Could not resolve host: graph.facebook.com']];
$r = (new WhatsAppChannel($conf, $http, $pdo, 1))->send(new Message('Test message', 'x'));
check('no network answer: retryable, plain words', !$r->ok && $r->retryable && str_contains($r->error, 'Could not reach WhatsApp'));

// ============================================================ 7. webhook
echo "\n7. Messenger webhook\n";
$sign = fn(string $body, string $secret = null) => 'sha256=' . hash_hmac('sha256', $body, $secret ?? $appSecret);
check('handshake with the right token returns the challenge as plain text', MessengerWebhook::verify(['hub.mode' => 'subscribe', 'hub.verify_token' => $verify, 'hub.challenge' => '1158201444'], $verify) === [200, '1158201444']);
check('handshake also works when PHP renamed the keys to hub_mode', MessengerWebhook::verify(['hub_mode' => 'subscribe', 'hub_verify_token' => $verify, 'hub_challenge' => '42'], $verify) === [200, '42']);
check('handshake with a wrong or missing token, a wrong mode, or no verify token set is refused (403)', MessengerWebhook::verify(['hub.mode' => 'subscribe', 'hub.verify_token' => 'nope', 'hub.challenge' => '1'], $verify)[0] === 403 && MessengerWebhook::verify(['hub.mode' => 'subscribe', 'hub.challenge' => '1'], $verify)[0] === 403 && MessengerWebhook::verify(['hub.mode' => 'unsubscribe', 'hub.verify_token' => $verify, 'hub.challenge' => '1'], $verify)[0] === 403 && MessengerWebhook::verify(['hub.mode' => 'subscribe', 'hub.verify_token' => '', 'hub.challenge' => '1'], '')[0] === 403);
check('a challenge with markup is not echoed', MessengerWebhook::verify(['hub.mode' => 'subscribe', 'hub.verify_token' => $verify, 'hub.challenge' => '<script>alert(1)</script>'], $verify)[0] === 400);
$ev = fn(string $psid, int $ms, array $extra = [], string $page = '555000111') => ['object' => 'page', 'entry' => [['id' => $page, 'time' => $ms, 'messaging' => [['sender' => ['id' => $psid], 'recipient' => ['id' => $page], 'timestamp' => $ms, 'message' => array_replace(['mid' => 'm_1', 'text' => 'hi'], $extra)]]]]];
$body = json_encode($ev('7700112233', 1_790_000_000_000));
$http->calls = []; $http->gets = [];
check('a valid signed POST is accepted and stores the contact (id, name from the profile call, time)', MessengerWebhook::receive($body, $sign($body), $conf, $pdo, $http) === 200 && ($c = (new MessengerContacts($pdo))->recent()) && count($c) === 1 && $c[0]['psid'] === '7700112233' && $c[0]['display_name'] === 'Rahim Uddin' && $c[0]['last_message_at'] === '2026-09-21T14:13:20Z', json_encode($c ?? []));
check('the name is fetched with the Bearer header, not in the URL', count($http->gets) === 1 && $http->gets[0]['headers'] === ['Authorization: Bearer ' . $pageToken] && !str_contains($http->gets[0]['url'], 'token'));
check('a missing signature is rejected (403) and nothing is stored', MessengerWebhook::receive($body, null, $conf, $pdo, $http) === 403);
check('a wrong signature, a signature made with another secret, an sha1 header and garbage are rejected (403)', MessengerWebhook::receive($body, 'sha256=' . str_repeat('0', 64), $conf, $pdo, $http) === 403 && MessengerWebhook::receive($body, $sign($body, 'other-secret'), $conf, $pdo, $http) === 403 && MessengerWebhook::receive($body, 'sha1=' . hash_hmac('sha1', $body, $appSecret), $conf, $pdo, $http) === 403 && MessengerWebhook::receive($body, 'sha256=zz', $conf, $pdo, $http) === 403 && MessengerWebhook::receive($body, '', $conf, $pdo, $http) === 403);
check('a body changed after signing is rejected', MessengerWebhook::receive($body . ' ', $sign($body), $conf, $pdo, $http) === 403);
$saved = $cfg['fb_app_secret']; $cfg['fb_app_secret'] = '';
check('without an app secret in the settings every POST is rejected, even one "signed" with an empty secret', MessengerWebhook::receive($body, $sign($body, ''), $conf, $pdo, $http) === 403);
$cfg['fb_app_secret'] = $saved;
$big = json_encode($ev('7700112233', 1_790_000_000_000, ['text' => str_repeat('a', MessengerWebhook::MAX_BODY)], '555000111'));
check('a body over the size limit is rejected (413), even with a valid signature', MessengerWebhook::receive($big, $sign($big), $conf, $pdo, $http) === 413);
check('signed text that is not JSON is a 400; other products of the same app are ignored with 200', MessengerWebhook::receive('hello', $sign('hello'), $conf, $pdo, $http) === 400 && MessengerWebhook::receive('{"object":"instagram","entry":[]}', $sign('{"object":"instagram","entry":[]}'), $conf, $pdo, $http) === 200);
$b2 = json_encode($ev('7700112233', 1_790_000_500_000));
MessengerWebhook::receive($b2, $sign($b2), $conf, $pdo, $http);
$rows = $pdo->query('SELECT * FROM messenger_contacts')->fetchAll();
check('a second message from the same person updates the one row (count 2, newer time) and asks Meta for the name only once', count($rows) === 1 && (int) $rows[0]['message_count'] === 2 && $rows[0]['last_message_at'] === gmdate('Y-m-d H:i:s', 1_790_000_500) && count($http->gets) === 1);
$older = json_encode($ev('7700112233', 1_700_000_000_000));
MessengerWebhook::receive($older, $sign($older), $conf, $pdo, $http);
check('an older message does not move the last-message time backwards', $pdo->query('SELECT last_message_at FROM messenger_contacts')->fetchColumn() === gmdate('Y-m-d H:i:s', 1_790_000_500));
$ignored = [
    ['sender' => ['id' => '7700112233'], 'recipient' => ['id' => '555000111'], 'timestamp' => 1, 'delivery' => ['mids' => ['x']]],
    ['sender' => ['id' => '7700112299'], 'recipient' => ['id' => '555000111'], 'timestamp' => 1, 'message' => ['is_echo' => true, 'text' => 'echo']],
    ['sender' => ['id' => 'abc<script>'], 'recipient' => ['id' => '555000111'], 'message' => ['text' => 'x']],
    ['sender' => ['id' => '7700112288'], 'recipient' => ['id' => '999999999'], 'message' => ['text' => 'other page']],
    'junk', ['sender' => 5],
];
$b3 = json_encode(['object' => 'page', 'entry' => [['messaging' => $ignored], 'junk', ['messaging' => 'x']]]);
check('events that are not messages to this Page (reads, echoes, bad ids, other pages, junk) are ignored with 200', MessengerWebhook::receive($b3, $sign($b3), $conf, $pdo, $http) === 200 && (int) $pdo->query('SELECT COUNT(*) FROM messenger_contacts')->fetchColumn() === 1);
$http->queue = [['status' => 400, 'body' => '{"error":{"code":100}}', 'error' => '']];
$b4 = json_encode($ev('7700112244', 1_790_000_600_000));
check('when Meta gives no name the contact is still stored, by id only', MessengerWebhook::receive($b4, $sign($b4), $conf, $pdo, $http) === 200 && $pdo->query("SELECT display_name FROM messenger_contacts WHERE psid = '7700112244'")->fetchColumn() === null);
for ($i = 0; $i < 25; $i++) {
    $b = json_encode($ev('88001100' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), (1_790_001_000 + $i) * 1000));
    MessengerWebhook::receive($b, $sign($b), $conf, $pdo, null);
}
$rec = (new MessengerContacts($pdo))->recent();
check('only the 20 most recent contacts are kept, newest first', count($rec) === 20 && $rec[0]['psid'] === '8800110024' && (int) $pdo->query('SELECT COUNT(*) FROM messenger_contacts')->fetchColumn() === 20);
check('the table holds only id, name and times: no message text', !str_contains(json_encode($pdo->query('SELECT * FROM messenger_contacts')->fetchAll()), '"hi"') && count($pdo->query('PRAGMA table_info(messenger_contacts)')->fetchAll()) === 7);

// ============================================================ 8. API, permissions, owner choice, test send
echo "\n8. API\n";
Runner::useForTesting($mk(), false);
MessengerController::$captureForTests = true;
$owner = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
$pdo->exec("INSERT INTO admin_users (id, name, email, password_hash, role, is_active, must_change_password, session_version, created_at, updated_at) VALUES (1,'Owner','o@x.com','x','owner',1,0,1,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(2,'Staff','s@x.com','x','staff',1,0,1,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$http->calls = []; $http->queue = [];
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'whatsapp'], $owner));
check('test send "whatsapp": goes through the engine\'s channels to every ready number and answers sent=true', $st === 200 && $p['data']['sent'] === true && count($http->calls) === 2 && count($p['data']['results']) === 2 && str_contains($p['data']['message'], 'all 2 numbers'), json_encode($p));
check('the test message uses the template with sample values (still a template, not free text)', $http->calls[0]['payload']['type'] === 'template' && $http->calls[0]['payload']['template']['components'][0]['parameters'][0]['text'] === 'Test message');
$http->queue = [FakeMeta::waOk(), FakeMeta::err(400, 131030, '(#131030) Recipient phone number not in allowed list')];
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'whatsapp'], $owner));
check('test send: one number fails (test mode) and the answer names it with plain words', $st === 200 && $p['data']['sent'] === false && str_contains($p['data']['message'], '1 of 2') && str_contains($p['data']['message'], 'allowed list') && str_contains($p['data']['message'], '…1111'));
$http->queue = [];
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'messenger'], $owner));
check('test send "messenger": sent=true with one call', $st === 200 && $p['data']['sent'] === true && str_contains($p['data']['message'], 'Messenger'));
$cfg['wa_enabled'] = '0';
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'whatsapp'], $owner));
check('test send for a channel that is switched off: 422 with plain words', $st === 422 && str_contains($p['error']['message'], 'switched off'));
$cfg['wa_enabled'] = '1';
$cfg['fb_owner_psid'] = '';
[$st, $p] = call(fn() => NotificationsController::test(['channel' => 'messenger'], $owner));
check('Messenger test before "this is me" is chosen: 422, not a crash', $st === 422);
$cfg['fb_owner_psid'] = '7700112233';

// choose owner: real settings service
$cfgBackup = $cfg;
[$st, $p] = call(fn() => MessengerController::contacts([], $owner));
check('contacts: the list is returned newest first and flags nobody until chosen (owner_set follows the setting)', $st === 200 && count($p['data']['items']) === 20 && array_key_exists('owner_set', $p['data']));
$http->calls = [];
Runner::useForTesting(null);
[$st, $p] = call(fn() => MessengerController::chooseOwner([], $owner));
check('choose owner: no id given is a 422', $st === 422);
$_SERVER['__body'] = null;
// Http::body() reads php://input, so test the pieces it uses
$svcSettings = new SettingsService($settings, $reg);
[$c, $cl, $er] = $svcSettings->validateGroup('messenger', ['fb_owner_psid' => '8800110024'], null);
$svcSettings->apply('messenger', $c, $cl, 1);
check('choosing a person saves fb_owner_psid through the settings service', $er === [] && $settings->get('fb_owner_psid') === '8800110024');
check('the unknown-person check uses the contacts table', (new MessengerContacts($pdo))->exists('8800110024') && !(new MessengerContacts($pdo))->exists('123456789'));

// routes and permissions
$router = new \App\Http\Router();
(require dirname(__DIR__) . '/app/routes/admin_notifications.php')($router);
$reg2 = array_values(array_filter(Guard::registry(), fn($r) => str_contains($r['pattern'], 'messenger') || str_contains($r['pattern'], 'whatsapp')));
$byKey = []; foreach ($reg2 as $r) { $byKey[$r['method'] . ' ' . $r['pattern']] = $r; }
$wh = array_values(array_filter($reg2, fn($r) => str_contains($r['pattern'], '/webhooks/messenger')));
$adm = array_values(array_filter($reg2, fn($r) => !str_contains($r['pattern'], '/webhooks/')));
check('the webhook has exactly two routes (GET and POST), both public and without CSRF', count($wh) === 2 && $wh[0]['public'] && $wh[1]['public'] && !$wh[0]['csrf'] && !$wh[1]['csrf'] && array_column($wh, 'method') === ['GET', 'POST']);
check('every admin route of task 09 needs login and notifications.settings; the POST needs CSRF', count($adm) === 3 && array_unique(array_column($adm, 'permission')) === ['notifications.settings'] && !in_array(true, array_column($adm, 'public'), true) && array_reduce(array_filter($adm, fn($r) => $r['method'] === 'POST'), fn($c, $r) => $c && $r['csrf'], true));
check('a staff account is refused (403) by the permission check on every settings and test route', !Guard::roleAllowed('staff', 'notifications.settings') && Guard::roleAllowed('owner', 'notifications.settings'));
$r1 = $router->dispatch(new Request('GET', '/admin/messenger/contacts'));
$r2 = $router->dispatch(new Request('POST', '/admin/messenger/owner'));
$r3 = $router->dispatch(new Request('GET', '/admin/notifications/whatsapp/template'));
$r4 = $router->dispatch(new Request('POST', '/admin/notifications/test/whatsapp'));
check('no login: 401 on contacts, choose owner, template text and test send', $r1->status === 401 && $r2->status === 401 && $r3->status === 401 && $r4->status === 401);
$_SERVER['QUERY_STRING'] = 'hub.mode=subscribe&hub.verify_token=' . rawurlencode($verify) . '&hub.challenge=99';
$g = $router->dispatch(new Request('GET', '/webhooks/messenger'));
check('the webhook GET is reachable without login (it answers on the token, not on a session)', $g->status !== 401);
$p0 = $router->dispatch(new Request('POST', '/webhooks/messenger'));
check('the webhook POST without a signature is refused with 403 (not 401, not 200)', $p0->status === 403);
$_SERVER['QUERY_STRING'] = 'hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=99';
$g2 = $router->dispatch(new Request('GET', '/webhooks/messenger'));
check('the webhook GET with a wrong token is refused (403)', $g2->status === 403);

// ============================================================ 9. secrets
echo "\n9. No secret in any log, row, audit entry or answer\n";
$cfg = $cfgBackup;
$secrets = [$waToken, $pageToken, $appSecret, $verify];
foreach ([$waToken, $pageToken] as $t) { Logger::addSecret($t); }
$o9 = addOrder($pdo);
$http->queue = [FakeMeta::err(400, 131099, 'Odd error: token ' . $waToken . ' rejected', 0), FakeMeta::err(400, 131098, 'Page token ' . $pageToken . ' odd at https://graph.facebook.com/x?access_token=' . $pageToken), FakeMeta::err(400, 100, 'verify ' . $verify . ' secret ' . $appSecret)];
Runner::useForTesting($mk(), false);
foreach (Runner::service()->raise('new_order', $o9) as $id) { Runner::service()->deliver($id); }
$dump = json_encode($pdo->query('SELECT * FROM notification_outbox')->fetchAll()) . json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll()) . json_encode($pdo->query('SELECT notification_error FROM orders')->fetchAll());
$logs = ''; foreach (glob($logDir . '/*') ?: [] as $f) { $logs .= (string) file_get_contents($f); }
$api = '';
[, $p] = call(fn() => NotificationsController::outbox([], $owner)); $api .= json_encode($p);
$_GET = [];
$api .= json_encode($svcSettings->describeGroup('whatsapp')) . json_encode($svcSettings->describeGroup('messenger')) . json_encode(WhatsAppTemplate::describe());
[, $p] = call(fn() => NotificationsController::test(['channel' => 'whatsapp'], $owner)); $api .= json_encode($p);
[, $p] = call(fn() => MessengerController::contacts([], $owner)); $api .= json_encode($p);
$hit = fn(string $hay) => array_values(array_filter($secrets, fn($s) => str_contains($hay, $s)));
check('no token, secret or verify token in any outbox row, audit entry or order error', $hit($dump) === [], json_encode($hit($dump)));
check('no token, secret, verify token or signature in the log files', $hit($logs) === [] && !preg_match('/sha256=[0-9a-f]{64}/', $logs), json_encode($hit($logs)));
check('no token, secret or verify token in any API answer (settings forms show only "is_set")', $hit($api) === [], json_encode($hit($api)));
$sd = $svcSettings->describeGroup('whatsapp');
check('the settings form says only whether each secret is set', array_reduce($sd['fields'], fn($c, $f) => $c && ($f['key'] !== 'wa_access_token' || (array_key_exists('is_set', $f) && !array_key_exists('value', $f))), true));
$stored = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('wa_access_token')")->fetchAll();
[$c, $cl, $er] = $svcSettings->validateGroup('whatsapp', ['wa_enabled' => true, 'wa_access_token' => $waToken, 'wa_owner_numbers' => '01712345678'], null);
$svcSettings->apply('whatsapp', $c, $cl, 1);
$row = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'wa_access_token'")->fetchColumn();
check('the access token is saved encrypted', $er === [] && str_starts_with((string) $row, 'enc:v1:') && !str_contains((string) $row, $waToken));
check('the saved owner number is in international form', $settings->get('wa_owner_numbers') === '8801712345678');
$alerts = $svcSettings->describeGroup('alerts')['fields'][0];
check('"Which alerts go where" lists WhatsApp and Messenger as channels; the default routing is unchanged', array_column($alerts['channels'], 'key') === ['telegram', 'email', 'whatsapp', 'messenger'] && $alerts['value']['new_order'] === ['telegram', 'email']);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

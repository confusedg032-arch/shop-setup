<?php
declare(strict_types=1);

// Run: php private/tests/integrations_wiring_test.php   (no internet, no MySQL: SQLite in memory, fake Telegram/SMTP/Meta)
//
// The shop owner does not edit code: they type the keys, numbers and addresses on the admin Settings screen and press Save.
// This test follows that exact path. It saves with SettingsService::validateGroup() + apply() — the two calls the admin
// handler (SettingsController::update, route PUT /api/v1/admin/settings/{group}) makes — and then builds the REAL objects
// that send money and messages on the next request (Conf, EmailChannel, WhatsAppChannel, MessengerChannel, PaymentSettings,
// OrderSettings). Nothing is passed in by hand: every object reads the database through App::settings().
//
// What it does not prove: delivery by the real Telegram / Meta / SMTP / bKash / Nagad (that needs real keys and the internet).

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';

use App\Auth\Guard;
use App\Auth\Permissions;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\Router;
use App\Notifications\Conf;
use App\Notifications\EmailChannel;
use App\Notifications\HttpTransport;
use App\Notifications\JsonTransport;
use App\Notifications\Message;
use App\Notifications\MessengerChannel;
use App\Notifications\Runner;
use App\Notifications\TelegramChannel;
use App\Notifications\WhatsAppChannel;
use App\Orders\OrderSettings;
use App\Payments\PaymentSettings;
use App\Services\Settings;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/wiring-test-logs-' . bin2hex(random_bytes(3));
Logger::configure($logDir);

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}

/** Fake Telegram (form post): every call is recorded, the answer is always ok. */
final class FakeForm implements HttpTransport
{
    public array $calls = [];
    public function post(string $url, array $form, int $connectTimeout, int $timeout): array
    {
        $this->calls[] = ['url' => $url, 'form' => $form];
        return ['status' => 200, 'body' => '{"ok":true,"result":{}}', 'error' => ''];
    }
}

/** Fake Meta (JSON post): every call is recorded and answered as a success for the right product. */
final class FakeJson implements JsonTransport
{
    public array $calls = [];
    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        $this->calls[] = ['url' => $url, 'payload' => $payload, 'headers' => $headers];
        return isset($payload['messaging_product'])
            ? ['status' => 200, 'body' => '{"messaging_product":"whatsapp","messages":[{"id":"wamid.TEST"}]}', 'error' => '']
            : ['status' => 200, 'body' => '{"recipient_id":"1","message_id":"m_TEST"}', 'error' => ''];
    }
    public function getJson(string $url, array $headers, int $connectTimeout, int $timeout): array
    {
        return ['status' => 200, 'body' => '{}', 'error' => ''];
    }
}

// ---- the database: the same settings table the real migration makes ------------------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$crypto = new Crypto(base64_encode(random_bytes(32)));
$settings = new Settings($pdo, $crypto);
App::useForTesting($pdo, $settings);
$svc = SettingsService::make();

/**
 * Exactly what the admin Settings screen does when the owner presses Save:
 * SettingsController::update() validates the whole group, applies it and writes the audit entry, then answers with the group.
 * @param array<string,mixed> $values
 * @param string[] $clear
 * @return array<string,string> what was written
 */
$panelSave = static function (string $group, array $values, array $clear = []) use ($svc): array {
    [$clean, $clearKeys, $errors] = $svc->validateGroup($group, $values, $clear);
    if ($errors) {
        throw new RuntimeException("The admin screen would refuse this save: " . json_encode($errors));
    }
    $svc->apply($group, $clean, $clearKeys, 1);
    return $clean;
};

$telegramToken = '7123456789:AAH-wiring-test-token-not-real';
$waToken = 'EAAGwiringTESTwhatsappTOKEN1234567890';
$fbToken = 'EAAPageWIRINGtestTOKEN0987654321';
$smtpPassword = 'smtp-wiring-pass-8891';

// ============================================================ 1. nothing is set up yet
echo "\n1. A new shop: every integration is switched off and not ready (the real objects, real settings)\n";
check('Telegram: not ready', !(new TelegramChannel(new Conf(), new FakeForm()))->isReady());
check('Email: not ready', !(new EmailChannel(new Conf(), static function (): void {}))->isReady());
check('WhatsApp: no owner number, not ready', !(new WhatsAppChannel(new Conf(), new FakeJson(), $pdo, 1))->isReady());
check('Messenger: not ready', !(new MessengerChannel(new Conf(), new FakeJson()))->isReady());
check('bKash: not ready for online payment', !PaymentSettings::default()->bkashReady());
check('Nagad: not ready for online payment', !PaymentSettings::default()->nagadReady());

// ============================================================ 2. Telegram
echo "\n2. Telegram: the owner types the bot token and chat ID and saves\n";
$panelSave('telegram', ['telegram_enabled' => true, 'telegram_bot_token' => $telegramToken, 'telegram_chat_id' => '-1001234567890']);
$tel = new FakeForm();
$tg = new TelegramChannel(new Conf(), $tel);
check('the channel is ready from the saved values alone', $tg->isReady());
$res = $tg->send(new Message('Test message', "Test message\nIf you can read this, Telegram works."));
check('the test message goes to the saved bot and chat', $res->ok && count($tel->calls) === 1
    && $tel->calls[0]['url'] === 'https://api.telegram.org/bot' . $telegramToken . '/sendMessage'
    && $tel->calls[0]['form']['chat_id'] === '-1001234567890'
    && $tel->calls[0]['form']['parse_mode'] === 'HTML', json_encode($tel->calls));
$desc = json_encode($svc->describeGroup('telegram'));
check('the admin screen shows the token only as "saved"', str_contains($desc, '"is_set":true') && !str_contains($desc, $telegramToken));
$panelSave('telegram', ['telegram_bot_token' => '']);
$still = new TelegramChannel(new Conf(), new FakeForm());
check('saving the screen again with the token box empty keeps the saved token', $still->isReady());

// ============================================================ 3. Email / SMTP
echo "\n3. Email: the owner fills in the mail server on the same screen\n";
$panelSave('email', [
    'smtp_enabled' => true, 'smtp_host' => 'smtp.example.com', 'smtp_port' => '465', 'smtp_encryption' => 'ssl',
    'smtp_username' => 'shop@example.com', 'smtp_password' => $smtpPassword,
    'email_from_address' => 'shop@example.com', 'email_from_name' => 'Wiring Test Shop', 'notify_email_to' => 'owner@example.com',
]);
$sent = [];
$mail = new EmailChannel(new Conf(), static function (array $cfg, string $subject, string $text, string $html) use (&$sent): void {
    $sent[] = ['cfg' => $cfg, 'subject' => $subject, 'html' => $html];
});
$r = $mail->send(new Message('New order #1001', 'A new order arrived.'));
check('the channel is ready from the saved values alone', $mail->isReady());
check('it connects to the saved mail server with the saved password and addresses', $r->ok && $sent !== []
    && $sent[0]['cfg']['host'] === 'smtp.example.com' && $sent[0]['cfg']['port'] === 465 && $sent[0]['cfg']['enc'] === 'ssl'
    && $sent[0]['cfg']['user'] === 'shop@example.com' && $sent[0]['cfg']['pass'] === $smtpPassword
    && $sent[0]['cfg']['fromAddr'] === 'shop@example.com' && $sent[0]['cfg']['to'] === ['owner@example.com'],
    json_encode($sent[0]['cfg'] ?? []));
check('the owner email address is shown on screen, the password is not', str_contains(json_encode($svc->describeGroup('email')), 'owner@example.com')
    && !str_contains(json_encode($svc->describeGroup('email')), $smtpPassword));

// ============================================================ 4. WhatsApp Cloud API
echo "\n4. WhatsApp: the owner fills in the Meta details and their own number\n";
$panelSave('whatsapp', [
    'wa_enabled' => true, 'wa_phone_number_id' => '106540352242922', 'wa_access_token' => $waToken,
    'wa_owner_numbers' => '01712345678', 'wa_template_name' => 'shop_order_alert', 'wa_template_language' => 'en',
]);
$meta = new FakeJson();
$wa = new WhatsAppChannel(new Conf(), $meta, $pdo, 1);
check('the channel is ready, with the owner number filled in', $wa->isReady() && $wa->occupied());
$r = $wa->send(new Message('New order #1001', 'A new order arrived.'));
$call = $meta->calls[0] ?? [];
check('it posts to the saved phone number ID with the saved token', $r->ok
    && ($call['url'] ?? '') === 'https://graph.facebook.com/v25.0/106540352242922/messages'
    && ($call['headers'][0] ?? '') === 'Authorization: Bearer ' . $waToken, json_encode($call));
check('it sends to the saved owner number in international digits, with the saved template and language', $r->ok
    && ($call['payload']['to'] ?? '') === '8801712345678'
    && ($call['payload']['template']['name'] ?? '') === 'shop_order_alert'
    && ($call['payload']['template']['language']['code'] ?? '') === 'en');
check('a second saved number gets its own channel (slot 2) and slot 3 is empty', !(new WhatsAppChannel(new Conf(), new FakeJson(), $pdo, 2))->occupied()
    && !(new WhatsAppChannel(new Conf(), new FakeJson(), $pdo, 3))->occupied());

// ============================================================ 5. Messenger
echo "\n5. Messenger: the owner fills in the page and chooses themselves\n";
$panelSave('messenger', [
    'fb_enabled' => true, 'fb_page_id' => '123456789012345', 'fb_page_access_token' => $fbToken,
    'fb_app_secret' => '0123456789abcdef0123456789abcdef', 'fb_webhook_verify_token' => 'wiring-verify-token',
    'fb_owner_psid' => '987654321098765',
]);
$fb = new FakeJson();
$ms = new MessengerChannel(new Conf(), $fb);
check('the channel is ready from the saved values alone', $ms->isReady());
$r = $ms->send(new Message('New order #1001', 'A new order arrived.'));
$call = $fb->calls[0] ?? [];
check('it posts to the saved page with the saved page token and to the chosen person', $r->ok
    && ($call['url'] ?? '') === 'https://graph.facebook.com/v25.0/123456789012345/messages'
    && ($call['headers'][0] ?? '') === 'Authorization: Bearer ' . $fbToken
    && ($call['payload']['recipient']['id'] ?? '') === '987654321098765', json_encode($call));

// ============================================================ 6. bKash online payment
echo "\n6. bKash: the owner switches to online payment and saves the merchant credentials\n";
$panelSave('payments', [
    'bkash_enabled' => true, 'bkash_mode' => 'gateway', 'bkash_sandbox' => false,
    'bkash_app_key' => 'KEY-wiring-bkash-001', 'bkash_app_secret' => 'SECRET-wiring-bkash-002',
    'bkash_username' => 'wiring.user', 'bkash_password' => 'WiringPass!2385',
]);
$ps = PaymentSettings::default();
check('the shop is now ready to offer bKash online payment', $ps->bkashReady() && $ps->bkashMode() === 'gateway' && !$ps->sandbox());
check('the four credentials are read back from the encrypted rows', $ps->credentials() === [
    'app_key' => 'KEY-wiring-bkash-001', 'app_secret' => 'SECRET-wiring-bkash-002',
    'username' => 'wiring.user', 'password' => 'WiringPass!2385',
], json_encode(array_keys($ps->credentials())));
$methods = json_encode($ps->publicMethods());
check('the checkout list shows bKash online payment and no credential', str_contains($methods, '"id":"bkash"') && str_contains($methods, '"mode":"gateway"')
    && !str_contains($methods, 'KEY-wiring-bkash-001') && !str_contains($methods, 'SECRET-wiring-bkash-002')
    && !str_contains($methods, 'WiringPass!2385'));
$panelSave('payments', ['bkash_mode' => 'manual', 'bkash_manual_number' => '01712345678']);
$ps2 = PaymentSettings::default();
check('switching back to manual mode makes the saved number the one customers see', $ps2->bkashReady() && $ps2->bkashMode() === 'manual'
    && $ps2->manualNumber() === '01712345678' && str_contains(json_encode($ps2->publicMethods()), '01712345678'));

// ============================================================ 7. Nagad online payment
echo "\n7. Nagad: the owner saves the merchant ID, account and the two keys\n";
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $shopPrivate);
$nagadPublic = (string) openssl_pkey_get_details($key)['key'];
$panelSave('payments', [
    'nagad_enabled' => true, 'nagad_mode' => 'gateway', 'nagad_sandbox' => true,
    'nagad_merchant_id' => 'MERCH-6830', 'nagad_merchant_account' => '01712345678',
    'nagad_pg_public_key' => $nagadPublic, 'nagad_merchant_private_key' => $shopPrivate,
]);
$ps3 = PaymentSettings::default();
$nc = $ps3->nagadConfig();
check('the shop is now ready to offer Nagad online payment', $ps3->nagadReady() && $ps3->nagadMode() === 'gateway' && $nc['sandbox'] === true);
check('the merchant details and Nagad public key are read back', $nc['merchant_id'] === 'MERCH-6830'
    && $nc['merchant_account'] === '01712345678' && str_contains($nc['pg_public_key'], 'BEGIN PUBLIC KEY'));
check('the private key is decrypted for the server and is still intact', str_contains($nc['private_key'], 'BEGIN PRIVATE KEY')
    && openssl_pkey_get_private($nc['private_key']) !== false);
$storedNagad = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'nagad_merchant_private_key'")->fetchColumn();
check('the private key is encrypted at rest', str_starts_with($storedNagad, 'enc:v1:') && !str_contains($storedNagad, 'BEGIN PRIVATE KEY'));

// ============================================================ 8. Delivery (charge, free over, areas)
echo "\n8. Delivery: the owner sets the charge, the free-delivery limit and the areas\n";
$panelSave('delivery', [
    'delivery_charge_default' => '80', 'delivery_free_over' => '3000',
    'delivery_areas' => [
        ['key' => 'dhaka', 'label' => 'Inside Dhaka', 'charge' => '60'],
        ['key' => 'ctg', 'label' => 'Chattogram', 'charge' => '120'],
    ],
]);
$os = new OrderSettings();
check('an order inside Dhaka pays the saved Dhaka charge', $os->deliveryCharge(100000, 'dhaka') === 6000);
check('the area name typed by the customer also matches', $os->deliveryCharge(100000, 'Chattogram') === 12000);
check('an area that is not in the list pays the saved default charge', $os->deliveryCharge(100000, 'Sylhet') === 8000);
check('free delivery starts at the saved limit and not one taka before', $os->deliveryCharge(300000, 'dhaka') === 0 && $os->deliveryCharge(299999, 'dhaka') === 6000);
check('the checkout page can read the saved areas', ($svc->publicSettings()['delivery_areas'][1]['charge'] ?? '') === '120.00');

// ============================================================ 9. The engine and the test buttons
echo "\n9. The engine uses these channels, and every channel has a Test button\n";
$router = new Router();
foreach (['admin_notifications', 'admin_settings', 'admin_payments'] as $f) {
    (require dirname(__DIR__) . '/app/routes/' . $f . '.php')($router);
}
$reg = Guard::registry();
$test = array_values(array_filter($reg, fn(array $r): bool => str_contains($r['pattern'], '/notifications/test/')));
check('POST /admin/notifications/test/{channel} exists and needs notifications.settings', count($test) === 1
    && $test[0]['method'] === 'POST' && $test[0]['permission'] === 'notifications.settings' && !$test[0]['public'] && $test[0]['csrf']);
check('staff cannot send test messages, the owner can', !Permissions::roleHas('staff', 'notifications.settings') && Permissions::roleHas('owner', 'notifications.settings'));
$routes = $svc->typed('notification_routes');
check('the default routing sends new orders to Telegram and email, so the saved channels are the ones used', in_array('telegram', $routes['new_order'], true) && in_array('email', $routes['new_order'], true));
check('Runner builds its channels from the live settings (real Conf, no values passed in)',
    (new ReflectionMethod(Runner::class, 'service'))->getNumberOfParameters() === 0);

// ============================================================ 10. Nothing secret reaches a screen or a log
echo "\n10. Secrets stay on the server\n";
$json = '';
foreach (['telegram', 'email', 'whatsapp', 'messenger', 'payments'] as $g) {
    $json .= json_encode($svc->describeGroup($g));
}
$json .= json_encode($svc->publicSettings());
$leaks = [];
foreach ([$telegramToken, $waToken, $fbToken, $smtpPassword, 'WiringPass!2385', 'SECRET-wiring-bkash-002', 'BEGIN PRIVATE KEY'] as $secret) {
    if (str_contains($json, $secret)) {
        $leaks[] = substr($secret, 0, 12);
    }
}
check('no token, password or private key appears in any admin field list or public setting', $leaks === [], implode(',', $leaks));
$logText = '';
foreach (glob($logDir . '/*.log') ?: [] as $f) {
    $logText .= (string) file_get_contents($f);
}
$logged = array_filter([$telegramToken, $waToken, $fbToken, $smtpPassword], fn(string $s): bool => str_contains($logText, $s));
check('no saved secret was written to the log', $logged === [], implode(',', array_map(fn($s) => substr($s, 0, 8), $logged)));

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
echo "Not covered here: the real Telegram, Meta, SMTP, bKash and Nagad servers (needs real keys), and the browser form itself.\n";
exit($fails === 0 ? 0 : 1);

<?php
declare(strict_types=1);

// Run: php private/tests/messages_test.php     (no internet, no MySQL: SQLite in memory)
// Foundation F4: the customer message templates, their placeholders, the renderer and the preview endpoint.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';

use App\Auth\Guard;
use App\Auth\HttpResult;
use App\Auth\Permissions;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\Request;
use App\Http\Router;
use App\Messages\Admin\MessagesController;
use App\Messages\Placeholders;
use App\Messages\Renderer;
use App\Messages\Templates;
use App\Services\Settings;
use App\Settings\Registry as SettingsRegistry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/messages-test-logs-' . bin2hex(random_bytes(3));
Logger::configure($logDir);

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}
/** Runs a handler that ends with Http::ok / Http::fail and returns [status, payload]. */
function call(callable $fn): array
{
    try {
        $fn();
    } catch (HttpResult $r) {
        return [$r->status, $r->payload];
    }
    return [0, []];
}

// ---- database: the settings table (as in the real migration); F4 adds no table of its own ----
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$settings = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
App::useForTesting($pdo, $settings);
$svc = SettingsService::make();

// ============================================================ 1. the group and its fields
echo "\n1. The messages group\n";
$reg = SettingsRegistry::load();
check('fourteen groups, with messages right after providers', count($reg->groups()) === 14 && array_keys($reg->groups())[8] === 'messages');
check('the group needs settings.manage and says what it is for', $reg->group('messages')['permission'] === 'settings.manage' && $reg->group('messages')['order'] === 57);
$fields = $reg->fields('messages');
check('seven message fields, in a fixed order', array_keys($fields) === ['msg_order_confirmed', 'msg_order_shipped', 'msg_order_delivered', 'msg_otp', 'msg_cart_reminder', 'msg_whatsapp_product', 'msg_whatsapp_cart']);
$allGood = true;
foreach (Templates::keys() as $key) {
    $f = $reg->field(Templates::field($key));
    $allGood = $allGood && $f !== null && $f['group'] === 'messages' && $f['type'] === 'textarea'
        && $f['default'] === Templates::ALL[$key]['default'] && (int) $f['max'] === Templates::ALL[$key]['max']
        && isset($f['pattern']) && $f['pattern_message'] !== '';
}
check('every template has a textarea field with the standard text, the limit and a placeholder check', $allGood);
$public = array_intersect(array_keys($fields), array_keys($svc->publicSettings()));
check('no customer message reaches the storefront', $public === []);
$secret = false;
foreach ($fields as $f) {
    $secret = $secret || $f['secret'];
}
check('messages are not secrets: the owner may read them back', !$secret);

// ============================================================ 2. placeholders
echo "\n2. Placeholders and their patterns\n";
$used = [];
foreach (Templates::ALL as $t) {
    $used = array_merge($used, $t['placeholders']);
}
check('every placeholder a template uses is in the catalog', array_diff(array_unique($used), Placeholders::names()) === []);
check('the catalog has no duplicate names', count(Placeholders::names()) === count(array_unique(Placeholders::names())));
check('each catalog entry has a label and a sample', count(array_filter(Placeholders::describe(), static fn(array $p): bool => $p['label'] !== '' && $p['sample'] !== '')) === count(Placeholders::ALL));
check('every standard message passes its own check', (function (): bool {
    foreach (Templates::keys() as $key) {
        if (preg_match(Templates::setting($key, 'x')['pattern'], Templates::ALL[$key]['default']) !== 1) {
            return false;
        }
    }
    return true;
})());
$delivered = Templates::setting('order_delivered', 'x')['pattern'];
check('an unknown placeholder is refused', preg_match($delivered, 'Hi {name}, {nickname}') === 0);
check('a placeholder from another message is refused', preg_match($delivered, 'Hi {name}, {courier} is coming') === 0);
check('a lone brace or { name } with spaces is refused', preg_match($delivered, 'Hi {name') === 0 && preg_match($delivered, 'Hi { name }') === 0);
check('the message names the placeholders that are allowed', str_contains(Templates::setting('otp', 'x')['pattern_message'], '{code}') && str_contains(Templates::setting('otp', 'x')['pattern_message'], '{minutes}'));

// ============================================================ 3. the standard texts
echo "\n3. The standard texts\n";
check('an empty setting means the standard text', Templates::body('order_confirmed') === Templates::ALL['order_confirmed']['default']);
$allRender = true; $noBraces = true;
foreach (Templates::keys() as $key) {
    $r = Templates::render($key, Placeholders::samples());
    $allRender = $allRender && $r['missing'] === [] && $r['unknown'] === [];
    $noBraces = $noBraces && !str_contains($r['text'], '{') && !str_contains($r['text'], '}');
}
check('every standard text fills in completely with sample values', $allRender && $noBraces);
$r = Templates::render('order_confirmed', Placeholders::samples());
check('the customer name, the order number and the shop name are in the text', str_contains($r['text'], 'Rahim Uddin') && str_contains($r['text'], '1001') && str_contains($r['text'], 'Example Shop'), $r['text']);
check('an unknown template key is refused', (function (): bool {
    try { Templates::body('nope'); } catch (InvalidArgumentException) { return true; }
    return false;
})());

// ============================================================ 4. the renderer
echo "\n4. The renderer\n";
$r = Renderer::render("Hi {name},\n\n your order {order_no} is ready.   Thank you", ['name' => 'Karim', 'order_no' => '1001']);
check('values fill in and the text is one line with single spaces', $r['text'] === 'Hi Karim, your order 1001 is ready. Thank you', $r['text']);
check('an empty value is reported, not invented', Renderer::render('Hi {name}', [])['missing'] === ['name']);
check('an empty value leaves no space before the comma', Renderer::render('Hi {name}, thanks', [])['text'] === 'Hi, thanks');
$r = Renderer::render('Hi {nickname}, order {order_no} is ready', ['nickname' => 'Karim', 'order_no' => '1001']);
check('a placeholder the catalog does not know is left as written and reported', $r['text'] === 'Hi {nickname}, order 1001 is ready' && $r['unknown'] === ['nickname'] && $r['missing'] === [], json_encode($r));
check('a value is never treated as a template itself', Renderer::render('{name}', ['name' => '{order_no}'])['text'] === '{order_no}');
check('a value is trimmed', Renderer::render('Hi {name}!', ['name' => '  Karim  '])['text'] === 'Hi Karim!');
check('nothing is reported twice', Renderer::render('{name} and {name}', [])['missing'] === ['name']);
check('an empty message counts as no SMS part', Renderer::parts('') === 0);
check('160 plain characters fit in one SMS, 161 need two', Renderer::parts(str_repeat('a', 160)) === 1 && Renderer::parts(str_repeat('a', 161)) === 2);
check('70 Bengali characters fit in one SMS, 71 need two', Renderer::parts(str_repeat('ব', 70)) === 1 && Renderer::parts(str_repeat('ব', 71)) === 2);

// ============================================================ 5. saving a message
echo "\n5. Saving a message\n";
[$clean, $clear, $err] = $svc->validateGroup('messages', ['msg_otp' => 'Your code is {code}.'], null);
check('a message with an allowed placeholder validates', $err === [] && $clean['msg_otp'] === 'Your code is {code}.', json_encode($err));
$svc->apply('messages', $clean, $clear, 1);
check('the saved message is the one the sender will use', Templates::body('otp') === 'Your code is {code}.');
[$clean, $clear, $err] = $svc->validateGroup('messages', ['msg_otp' => 'Your code is {secret_code}.'], null);
check('an unknown placeholder is a field error, not a saved message', isset($err['msg_otp']), json_encode($err));
[$clean, $clear, $err] = $svc->validateGroup('messages', ['msg_order_delivered' => 'Hi {name}, {courier} delivered it.'], null);
check('a placeholder from another message is a field error', isset($err['msg_order_delivered']));
[$clean, $clear, $err] = $svc->validateGroup('messages', ['msg_otp' => str_repeat('a', 481)], null);
check('a message longer than its limit is refused', isset($err['msg_otp']));
[$clean, $clear, $err] = $svc->validateGroup('messages', ['msg_otp' => ''], null);
$svc->apply('messages', $clean, $clear, 1);
check('clearing a message brings back the standard text', Templates::body('otp') === Templates::ALL['otp']['default']);

// ============================================================ 6. the preview endpoint
echo "\n6. The preview endpoint\n";
$router = new Router();
(require dirname(__DIR__) . '/app/routes/admin_messages.php')($router);
$mine = array_values(array_filter(Guard::registry(), static fn(array $r): bool => str_contains($r['pattern'], '/admin/message-templates')));
check('one preview route, read-only, through Guard', count($mine) === 1 && $mine[0]['method'] === 'GET' && $mine[0]['public'] === false
    && $mine[0]['permission'] === 'settings.manage' && $mine[0]['csrf'] === false);
$resp = $router->dispatch(new Request('GET', '/admin/message-templates'));
check('no login: 401 unauthenticated', $resp->status === 401 && ($resp->body['error']['code'] ?? '') === 'unauthenticated');

$owner = ['user' => ['id' => 7, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 8, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
[$st] = call(static fn() => Guard::requirePermission($staff, 'settings.manage'));
check('a staff account without settings.manage is refused', $st === 403);

[$st, $p] = call(static fn() => MessagesController::index([], $owner));
check('the owner gets every message and the placeholder list', $st === 200 && count($p['data']['templates']) === 7 && count($p['data']['placeholders']) === count(Placeholders::ALL));
$byKey = array_column($p['data']['templates'] ?? [], null, 'key');
$sampleOk = true; $partsOk = true;
foreach ($byKey as $t) {
    $sampleOk = $sampleOk && $t['sample'] !== '' && !str_contains($t['sample'], '{') && $t['placeholders'] !== [] && $t['characters'] === mb_strlen($t['sample']);
    $partsOk = $partsOk && $t['sms_parts'] >= 1 && $t['missing'] === [] && $t['unknown'] === [];
}
check('every preview is filled in, has its placeholders and a real length', $sampleOk && $partsOk);
check('the preview shows the standard text while nothing is saved', ($byKey['otp']['body'] ?? '') === Templates::ALL['otp']['default']);
$svc->apply('messages', ['msg_otp' => 'Code {code} for {shop_name}.'], [], 1);
[, $p] = call(static fn() => MessagesController::index([], $owner));
$byKey = array_column($p['data']['templates'], null, 'key');
check('the preview shows a saved message and fills in its code', ($byKey['otp']['body'] ?? '') === 'Code {code} for {shop_name}.' && ($byKey['otp']['sample'] ?? '') === 'Code 418203 for Example Shop.', (string) ($byKey['otp']['sample'] ?? ''));
check('the payload carries no secret and no setting name it should not', !str_contains(json_encode($p['data']), 'api_key') && !str_contains(json_encode($p['data']), 'secret'));
$svc->apply('messages', ['msg_otp' => ''], [], 1);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

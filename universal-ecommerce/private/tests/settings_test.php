<?php
declare(strict_types=1);

// Run: php private/tests/settings_test.php     (no web server, no MySQL: SQLite in memory)
// Task 07: the settings registry, validation, secrets, public read, permissions, delivery rules, logo.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';
require __DIR__ . '/support/img.php';

use App\Auth\HttpResult;
use App\Auth\Permissions;
use App\Catalog\ImageStore;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\ApiException;
use App\Http\Request;
use App\Orders\OrderSettings;
use App\Services\Settings;
use App\Settings\Admin\SettingsController;
use App\Settings\Registry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/settings-test-logs-' . bin2hex(random_bytes(3));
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

// ---- database: settings (as in the real migration), admin_users, audit_log ----
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$mig . '0200_create_admin_users.sql', $mig . '0202_create_audit_log.sql']);
$crypto = new Crypto(base64_encode(random_bytes(32)));
$settings = new Settings($pdo, $crypto);
App::useForTesting($pdo, $settings);

// ============================================================ 1. the real registry
echo "\n1. The real registry\n";
$real = Registry::load();
check('fourteen groups: shop, delivery, seo, chat, appearance, security, payments, providers, messages, telegram, email, whatsapp, messenger, alerts (F4 added messages)', array_keys($real->groups()) === ['shop', 'delivery', 'seo', 'chat', 'appearance', 'security', 'payments', 'providers', 'messages', 'telegram', 'email', 'whatsapp', 'messenger', 'alerts']);
$permOk = true;
foreach ($real->groups() as $name => $g) {
    $permOk = $permOk && Permissions::isKnown($g['permission']);
}
check('every group permission is a known permission name', $permOk);
check('shop, delivery, seo and security need settings.manage; chat needs chat.settings',
    $real->group('shop')['permission'] === 'settings.manage' && $real->group('delivery')['permission'] === 'settings.manage'
    && $real->group('seo')['permission'] === 'settings.manage' && $real->group('security')['permission'] === 'settings.manage'
    && $real->group('chat')['permission'] === 'chat.settings');
foreach (['shop_name', 'shop_phone', 'shop_email', 'shop_address', 'shop_timezone', 'shop_logo', 'delivery_charge_default', 'delivery_free_over', 'delivery_areas', 'chat_whatsapp_url', 'chat_messenger_url', 'chat_buttons_enabled', 'admin_idle_minutes', 'admin_max_hours'] as $k) {
    check("key $k exists", $real->field($k) !== null);
}
check('shop_timezone defaults to Asia/Dhaka', $real->field('shop_timezone')['default'] === 'Asia/Dhaka');
check('no secret field is public (real registry)', array_reduce($real->fields(), fn($c, $f) => $c && !($f['secret'] && $f['public']), true));
check('a secret marked public is refused at load', (function () {
    try {
        new Registry(['groups' => ['g' => ['label' => 'G', 'permission' => 'settings.manage']], 'fields' => ['k' => ['group' => 'g', 'label' => 'K', 'type' => 'secret', 'public' => true]]]);
    } catch (LogicException $e) {
        return true;
    }
    return false;
})());

// ============================================================ 2. round trip of every field type (own registry with a secret and a private field)
echo "\n2. Round trip: every field type\n";
$cfg = ['groups' => ['t' => ['label' => 'Test', 'permission' => 'settings.manage', 'order' => 1]], 'fields' => [
    't_text' => ['group' => 't', 'label' => 'Text', 'type' => 'text', 'max' => 20, 'required' => true, 'public' => true],
    't_long' => ['group' => 't', 'label' => 'Long', 'type' => 'textarea', 'max' => 50, 'public' => true],
    't_int' => ['group' => 't', 'label' => 'Int', 'type' => 'int', 'min' => 5, 'max' => 100, 'default' => '30', 'public' => true],
    't_money' => ['group' => 't', 'label' => 'Money', 'type' => 'money', 'public' => true],
    't_bool' => ['group' => 't', 'label' => 'Bool', 'type' => 'bool', 'default' => '0', 'public' => true],
    't_choice' => ['group' => 't', 'label' => 'Choice', 'type' => 'choice', 'choices' => ['a' => 'A', 'b' => 'B'], 'default' => 'a', 'public' => true],
    't_email' => ['group' => 't', 'label' => 'Email', 'type' => 'email', 'public' => true],
    't_phone' => ['group' => 't', 'label' => 'Phone', 'type' => 'phone', 'public' => true],
    't_url' => ['group' => 't', 'label' => 'Url', 'type' => 'url', 'hosts' => ['wa.me'], 'public' => true],
    't_secret' => ['group' => 't', 'label' => 'Secret', 'type' => 'secret'],
    't_private' => ['group' => 't', 'label' => 'Private', 'type' => 'text'],
    't_rows' => ['group' => 't', 'label' => 'Rows', 'type' => 'rows', 'max_rows' => 3, 'public' => true, 'default' => '[]', 'columns' => [
        'key' => ['label' => 'Key', 'type' => 'slug', 'unique' => true], 'label' => ['label' => 'Label', 'type' => 'text', 'max' => 10], 'charge' => ['label' => 'Charge', 'type' => 'money']]],
]];
$t = new SettingsService($settings, new Registry($cfg));
$secret = 'S3cr3t-PLAINTEXT-9f8e7d';
[$clean, $clear, $err] = $t->validateGroup('t', [
    't_text' => '  Hello   shop ', 't_long' => "Line one\nLine two", 't_int' => '45', 't_money' => '60.5', 't_bool' => true, 't_choice' => 'b',
    't_email' => 'a@b.co', 't_phone' => '+880 1712 345678', 't_url' => 'https://wa.me/8801712345678', 't_secret' => $secret, 't_private' => 'inside',
    't_rows' => [['key' => 'dhaka', 'label' => 'Dhaka', 'charge' => '60'], ['key' => 'out', 'label' => 'Outside', 'charge' => 120]],
], null);
check('all good values pass validation', $err === [], json_encode($err));
$changed = $t->apply('t', $clean, $clear, 7);
check('apply reports all 12 keys as changed (keys only)', count($changed) === 12 && !in_array($secret, $changed, true));
$d = [];
foreach ($t->describeGroup('t')['fields'] as $f) { $d[$f['key']] = $f; }
check('text is trimmed and spaces collapsed', $d['t_text']['value'] === 'Hello shop');
check('long text keeps its line break', $d['t_long']['value'] === "Line one\nLine two");
check('int comes back as a number', $d['t_int']['value'] === 45);
check('money is stored with two decimals', $d['t_money']['value'] === '60.50');
check('bool comes back as true', $d['t_bool']['value'] === true);
check('choice comes back', $d['t_choice']['value'] === 'b' && count($d['t_choice']['choices']) === 2);
check('email, phone, url come back', $d['t_email']['value'] === 'a@b.co' && $d['t_phone']['value'] === '+880 1712 345678' && $d['t_url']['value'] === 'https://wa.me/8801712345678');
check('rows come back with money as 2-decimal text', $d['t_rows']['value'] === [['key' => 'dhaka', 'label' => 'Dhaka', 'charge' => '60.00'], ['key' => 'out', 'label' => 'Outside', 'charge' => '120.00']]);
check('rows description lists its columns', array_column($d['t_rows']['columns'], 'key') === ['key', 'label', 'charge']);
check('saving the same values again changes nothing', $t->apply('t', $clean, $clear, 7) === ['t_secret']); // a secret sent again counts as a change; everything else is the same

// ============================================================ 3. secrets
echo "\n3. Secrets\n";
$row = $pdo->query("SELECT setting_value, is_secret FROM settings WHERE setting_key = 't_secret'")->fetch();
check('the secret is stored encrypted (enc:v1:) and flagged', str_starts_with((string) $row['setting_value'], 'enc:v1:') && (int) $row['is_secret'] === 1);
check('the stored text does not contain the plain secret', !str_contains((string) $row['setting_value'], $secret));
check('describe says only is_set for a secret, with no value key', $d['t_secret']['is_set'] === true && !array_key_exists('value', $d['t_secret']));
$everything = json_encode([$t->describeGroup('t'), $t->publicSettings()]);
check('the plain secret is in no description or public read', !str_contains((string) $everything, $secret));
check('reading a secret through the registry is refused', (function () use ($t) { try { $t->raw('t_secret'); } catch (LogicException $e) { return true; } return false; })());
[$c2, $cl2, $e2] = $t->validateGroup('t', ['t_secret' => ''], null);
check('an empty secret means keep the saved value', $e2 === [] && $c2 === [] && $t->apply('t', $c2, $cl2, 7) === [] && $settings->get('t_secret') === $secret);
[$c3, $cl3, $e3] = $t->validateGroup('t', [], ['t_secret']);
check('the clear flag removes it', $e3 === [] && $t->apply('t', $c3, $cl3, 7) === ['t_secret'] && $settings->masked('t_secret')['is_set'] === false);
[, , $e4] = $t->validateGroup('t', ['t_text' => 'x'], ['t_text']);
check('only a secret can be cleared', isset($e4['clear_secrets']));
[, , $e5] = $t->validateGroup('t', ['t_secret' => 'new'], ['t_secret']);
check('a new value and clear together are refused', isset($e5['t_secret']));
\App\Auth\Audit::log(\App\Auth\Audit::SETTINGS_CHANGED, 7, 't: ' . implode(', ', $changed));
$audit = implode("\n", $pdo->query('SELECT detail FROM audit_log')->fetchAll(PDO::FETCH_COLUMN));
check('the audit entry names keys and holds no value', str_contains($audit, 't_secret') && !str_contains($audit, $secret) && !str_contains($audit, 'Hello shop') && !str_contains($audit, '8801712345678'));
$logs = '';
foreach (glob($logDir . '/*') ?: [] as $lf) { $logs .= (string) file_get_contents($lf); }
check('the log files hold no plain secret', !str_contains($logs, $secret));

// ============================================================ 4. invalid values: field errors, nothing saved
echo "\n4. Invalid values\n";
$before = $pdo->query('SELECT group_concat(setting_key || char(61) || ifnull(setting_value, char(32))) FROM (SELECT * FROM settings ORDER BY setting_key)')->fetchColumn();
[$cl, $clr, $er] = $t->validateGroup('t', ['t_text' => 'Fine', 't_int' => '4'], null);
check('one good and one bad field: the bad one has an error', isset($er['t_int']) && !isset($er['t_text']));
// the controller refuses before writing; prove the service wrote nothing yet
check('validation alone writes nothing', $before === $pdo->query('SELECT group_concat(setting_key || char(61) || ifnull(setting_value, char(32))) FROM (SELECT * FROM settings ORDER BY setting_key)')->fetchColumn());
$bad = [
    ['t_text', ''], ['t_text', str_repeat('x', 21)], ['t_text', ['a']], ['t_int', 'abc'], ['t_int', '101'], ['t_int', 7.5], ['t_money', '-5'], ['t_money', '1.234'], ['t_money', 'abc'],
    ['t_bool', 'maybe'], ['t_choice', 'zzz'], ['t_email', 'no-at-sign'], ['t_phone', 'abc'], ['t_phone', '123'], ['t_url', 'http://wa.me/1'], ['t_long', str_repeat('y', 51)],
];
$allRefused = true;
foreach ($bad as [$k, $v]) {
    [, , $e] = $t->validateGroup('t', [$k => $v], null);
    if (!isset($e[$k])) { $allRefused = false; echo "   not refused: $k = " . json_encode($v) . "\n"; }
}
check('16 bad values are all refused with a field error', $allRefused);
[, , $eu] = $t->validateGroup('t', ['no_such_key' => '1'], null);
check('an unknown key is refused', isset($eu['no_such_key']));
[, , $eo] = $t->validateGroup('t', ['shop_name' => 'x'], null);
check('a key of another group is refused', isset($eo['shop_name']));
[, , $er2] = $t->validateGroup('t', ['t_rows' => [['key' => 'a', 'label' => 'A', 'charge' => '1'], ['key' => 'a', 'label' => 'B', 'charge' => '2']]], null);
check('duplicate row keys are refused on the second row', isset($er2['t_rows.1.key']) && isset($er2['t_rows']));
[, , $er3] = $t->validateGroup('t', ['t_rows' => [['key' => 'Bad Key', 'label' => '', 'charge' => '-1']]], null);
check('bad row key, empty label and negative charge each get their own error', isset($er3['t_rows.0.key'], $er3['t_rows.0.label'], $er3['t_rows.0.charge']));

// ============================================================ 5. chat links
echo "\n5. Chat links (real registry)\n";
$svc = new SettingsService($settings, $real);
$wa = fn(string $u) => $svc->validateGroup('chat', ['chat_whatsapp_url' => $u], null)[2];
$ms = fn(string $u) => $svc->validateGroup('chat', ['chat_messenger_url' => $u], null)[2];
check('wa.me, wa.link and api.whatsapp.com links are accepted', $wa('https://wa.me/8801712345678') === [] && $wa('https://wa.link/abc123') === [] && $wa('https://api.whatsapp.com/send?phone=8801712345678') === []);
check('m.me, www.messenger.com and www.facebook.com links are accepted', $ms('https://m.me/myshop') === [] && $ms('https://www.messenger.com/t/myshop') === [] && $ms('https://www.facebook.com/myshop') === []);
$evil = ['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'http://wa.me/1', '//wa.me/1', 'https://evil.com/wa.me', 'https://wa.me.evil.com/1', 'https://wa.me@evil.com/1', 'https://evil.com\\@wa.me', 'https://wa.me:8080/1', 'ftp://wa.me/1', 'https://m.me/x', 'wa.me/123', 'https://wa.me/1 2'];
$allBlocked = true;
foreach ($evil as $u) {
    if ($wa($u) === []) { $allBlocked = false; echo "   not refused: $u\n"; }
}
check('javascript:, data:, http:, other hosts, look-alike hosts, user info, odd ports are refused for WhatsApp', $allBlocked);
check('a Messenger link is not accepted in the WhatsApp field and the other way round', $wa('https://m.me/x') !== [] && $ms('https://wa.me/1') !== []);
check('the refusal message is plain words', str_contains($wa('javascript:alert(1)')['chat_whatsapp_url'], 'https://') && str_contains($wa('https://evil.com/x')['chat_whatsapp_url'], 'wa.me'));
check('an empty link is allowed (button off)', $wa('') === []);

// ============================================================ 6. delivery rules and the order service
echo "\n6. Delivery\n";
$dv = fn(array $rows) => $svc->validateGroup('delivery', ['delivery_areas' => $rows], null)[2];
check('a duplicate key is refused', $dv([['key' => 'a', 'label' => 'A', 'charge' => '1'], ['key' => 'a', 'label' => 'B', 'charge' => '1']]) !== []);
check('a negative charge is refused', $dv([['key' => 'a', 'label' => 'A', 'charge' => '-1']]) !== []);
$rows51 = [];
for ($i = 0; $i < 51; $i++) { $rows51[] = ['key' => "a$i", 'label' => "Area $i", 'charge' => '10']; }
check('51 rows are refused, 50 are accepted', $dv($rows51) !== [] && $dv(array_slice($rows51, 0, 50)) === []);
check('a 61 character label is refused, 60 is accepted', $dv([['key' => 'a', 'label' => str_repeat('b', 61), 'charge' => '1']]) !== [] && $dv([['key' => 'a', 'label' => str_repeat('b', 60), 'charge' => '1']]) === []);
[$c, $cl, $e] = $svc->validateGroup('delivery', ['delivery_charge_default' => '80', 'delivery_free_over' => '3000', 'delivery_areas' => [['key' => 'dhaka-city', 'label' => 'Dhaka city', 'charge' => '60'], ['key' => 'outside', 'label' => 'বাইরে', 'charge' => '120']]], null);
check('good delivery values validate', $e === [], json_encode($e));
$svc->apply('delivery', $c, $cl, 1);
$os = new OrderSettings(fn(string $k) => $settings->get($k));
check('task 05 reads the default charge (80.00 taka = 8000 paisa)', $os->deliveryCharge(100000, 'Mirpur') === 8000);
check('task 05 reads an area by key and by label', $os->deliveryCharge(100000, 'dhaka-city') === 6000 && $os->deliveryCharge(100000, 'Dhaka city') === 6000 && $os->deliveryCharge(100000, 'বাইরে') === 12000);
check('task 05: free over 3000 taka (300000 paisa) is free at 3000 and charged at 2999.99', $os->deliveryCharge(300000, 'outside') === 0 && $os->deliveryCharge(299999, 'outside') === 12000);
$svc->apply('delivery', ...array_slice($svc->validateGroup('delivery', ['delivery_free_over' => ''], null), 0, 2), ...[1]);
check('an empty free-over value switches it off', $os->deliveryCharge(9999999, 'outside') === 12000);

// ============================================================ 7. public read
echo "\n7. Public settings\n";
$pub = $t->publicSettings();
check('the test registry: public keys only, no secret and no private key', !isset($pub['t_secret']) && !isset($pub['t_private']) && isset($pub['t_text']));
$svc->apply('shop', ...array_slice($svc->validateGroup('shop', ['shop_name' => 'Rahim Store', 'shop_phone' => '01712345678'], null), 0, 2), ...[1]);
$svc->apply('security', ...array_slice($svc->validateGroup('security', ['admin_idle_minutes' => 20], null), 0, 2), ...[1]);
$pr = $svc->publicSettings();
check('real registry: no security key, no secret in the public answer', !isset($pr['admin_idle_minutes']) && !isset($pr['admin_max_hours']));
$privateKeys = array_keys(array_filter($real->fields(), fn($f) => !$f['public'] || $f['secret']));
check('real registry: every private or secret key is absent from the public answer', array_intersect($privateKeys, array_keys($pr)) === []);
check('chat links are hidden while the buttons are off', !isset($pr['chat_whatsapp_url']) && $pr['chat_buttons_enabled'] === false);
$svc->apply('chat', ...array_slice($svc->validateGroup('chat', ['chat_buttons_enabled' => true, 'chat_whatsapp_url' => 'https://wa.me/8801712345678'], null), 0, 2), ...[1]);
check('chat links appear when the buttons are on', ($svc->publicSettings()['chat_whatsapp_url'] ?? '') === 'https://wa.me/8801712345678');
check('public answer holds shop name, phone, delivery rules, seo and logo (null)', ($pr['shop_name'] ?? '') === 'Rahim Store' && isset($pr['delivery_areas'], $pr['seo_default_title']) && array_key_exists('shop_logo', $pr) && $pr['shop_logo'] === null);
check('config: shop name, zone and BDT', $svc->config() === ['shop_name' => 'Rahim Store', 'shop_timezone' => 'Asia/Dhaka', 'currency' => 'BDT']);
check('security values are read by task 02 under the same keys', (int) $settings->get('admin_idle_minutes') === 20);
[, , $es] = $svc->validateGroup('security', ['admin_idle_minutes' => 4], null);
[, , $es2] = $svc->validateGroup('security', ['admin_max_hours' => 25], null);
check('security limits: idle 5 to 240, hours 1 to 24', isset($es['admin_idle_minutes']) && isset($es2['admin_max_hours']) && $svc->validateGroup('security', ['admin_idle_minutes' => 240, 'admin_max_hours' => 1], null)[2] === []);

// ============================================================ 8. permissions
echo "\n8. Permissions and login\n";
$ownerAuth = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staffAuth = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
[$st, $p] = call(fn() => SettingsController::index([], $ownerAuth));
check('owner sees all fourteen groups', $st === 200 && count($p['data']['groups']) === 14);
[$st, $p] = call(fn() => SettingsController::index([], $staffAuth));
check('staff sees no group (empty list)', $st === 200 && $p['data']['groups'] === []);
foreach (array_keys($real->groups()) as $g) {
    [$sg, ] = call(fn() => SettingsController::show(['group' => $g], $staffAuth));
    [$sp, ] = call(fn() => SettingsController::update(['group' => $g], $staffAuth));
    [$so, ] = call(fn() => SettingsController::show(['group' => $g], $ownerAuth));
    check("group $g: staff gets 403 on read and write, owner can read", $sg === 403 && $sp === 403 && $so === 200);
}
[$st, ] = call(fn() => SettingsController::show(['group' => 'nope'], $ownerAuth));
check('an unknown group is 404', $st === 404);
[$st, $p] = call(fn() => SettingsController::config([], $staffAuth));
check('config works for staff and has the shop name', $st === 200 && $p['data']['shop_name'] === 'Rahim Store' && $p['data']['currency'] === 'BDT');
$router = new \App\Http\Router();
foreach (glob(dirname(__DIR__) . '/app/routes/admin_settings.php') as $file) { (require $file)($router); }
$mine = array_values(array_filter(\App\Auth\Guard::registry(), fn($r) => str_contains($r['pattern'], '/admin/settings') || str_contains($r['pattern'], '/admin/config')));
check('six settings routes are registered through Guard', count($mine) === 6);
$allLogin = true; $allCsrf = true;
foreach ($mine as $r) {
    $allLogin = $allLogin && $r['public'] === false;
    if (in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) { $allCsrf = $allCsrf && $r['csrf'] === true; }
}
check('every settings route needs login, and every unsafe one needs the CSRF header', $allLogin && $allCsrf);
$logoRoutes = array_filter($mine, fn($r) => str_ends_with($r['pattern'], '/logo'));
check('the logo routes need settings.manage', count($logoRoutes) === 2 && array_reduce($logoRoutes, fn($c, $r) => $c && $r['permission'] === 'settings.manage', true));
$resp = $router->dispatch(new Request('GET', '/admin/settings'));
check('no login: 401 unauthenticated', $resp->status === 401 && ($resp->body['error']['code'] ?? '') === 'unauthenticated');
$resp = $router->dispatch(new Request('PUT', '/admin/settings/shop'));
check('no login on a PUT is 401 too (login is checked before CSRF)', $resp->status === 401);

// ============================================================ 9. logo
echo "\n9. Logo\n";
if (!function_exists('imagecreatetruecolor') || !function_exists('getimagesize')) {
    echo "SKIP logo tests: this PHP has no GD\n";
} else {
    $root = sys_get_temp_dir() . '/settings-test-uploads-' . bin2hex(random_bytes(3));
    mkdir($root, 0755, true);
    $store = new ImageStore($root);
    $tmp = tempnam(sys_get_temp_dir(), 'logo');
    $refused = function (string $bytes) use ($store, $tmp): bool {
        file_put_contents($tmp, $bytes);
        try { $store->storeSite($tmp); } catch (ApiException $e) { return $e->status === 422; }
        return false;
    };
    check('a text file, an SVG and a fake image are refused', $refused('hello') && $refused('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') && $refused("GIF89a" . str_repeat("\0", 40)) && $refused('<?php echo 1;'));
    check('a PHP file renamed to look like an image is refused', $refused("\xFF\xD8\xFF\xE0<?php system('id');"));
    file_put_contents($tmp, Img::photo(1500, 900, 'jpeg'));
    $one = $store->storeSite($tmp);
    [$iw, $ih] = getimagesize($root . '/' . $one['path']);
    check('a good 1500x900 photo becomes 600x360', $one['width'] === 600 && $one['height'] === 360 && $iw === 600 && $ih === 360);
    check('the path is under site/ with a random name', ImageStore::isSitePath($one['path']) && str_starts_with($one['path'], 'site/'));
    file_put_contents($tmp, Img::photo(200, 100, 'png'));
    $small = $store->storeSite($tmp);
    check('a small picture is not enlarged', $small['width'] === 200 && $small['height'] === 100);
    $t1 = new SettingsService($settings, $real);
    $t1->setLogo($one, 1);
    check('the logo is saved as path, width and height', $t1->logo() === ['path' => $one['path'], 'width' => 600, 'height' => 360]);
    $old = $t1->logo();
    $t1->setLogo($small, 1);
    $store->deleteSite($old['path']);
    check('replacing deletes the old file and keeps the new one', !is_file($root . '/' . $one['path']) && is_file($root . '/' . $small['path']));
    check('delete ignores a path that is not one of ours', $store->deleteSite('../../etc/passwd') === true && $store->deleteSite('products/2026/01/' . str_repeat('a', 32) . '-1600.webp') === true);
    check('the public answer carries the logo path relative to uploads/', ($t1->publicSettings()['shop_logo']['path'] ?? '') === $small['path']);
    $t1->clearLogo(1);
    $store->deleteSite($small['path']);
    check('removing the logo clears the setting and the file', $t1->logo() === null && !is_file($root . '/' . $small['path']));
    check('the logo cannot be set through the settings form', isset($t1->validateGroup('shop', ['shop_logo' => '{"path":"site/x"}'], null)[2]['shop_logo']));
    @unlink($tmp);
}

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

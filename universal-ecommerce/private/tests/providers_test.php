<?php
declare(strict_types=1);

// Run: php private/tests/providers_test.php     (no internet, no MySQL: SQLite in memory)
// Foundation F3: the courier and SMS provider framework, the providers settings, the test button.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Auth\HttpResult;
use App\Auth\Permissions;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\Request;
use App\Http\Router;
use App\Providers\{CourierProvider, FakeCourier, FakeSms, ProviderResult, ProviderService, ProviderSettings, Registry, SmsProvider, Wiring};
use App\Providers\Admin\ProvidersController;
use App\Services\Settings;
use App\Settings\Registry as SettingsRegistry;
use App\Settings\SettingsService;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/providers-test-logs-' . bin2hex(random_bytes(3));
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
function throwsInvalid(callable $fn): bool
{
    try { $fn(); } catch (InvalidArgumentException) { return true; }
    return false;
}

// ---- database: the settings table (as in the real migration) and the real provider call log ----
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$mig . '1500_create_provider_calls.sql']);
$settings = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
App::useForTesting($pdo, $settings);
$svc = SettingsService::make();

// ============================================================ 1. migration
echo "\n1. Migration (real file, translated to SQLite)\n";
$file = '1500_create_provider_calls.sql';
$sql = (string) file_get_contents($mig . $file);
check('one table, IF NOT EXISTS, InnoDB utf8mb4, id + created_at + updated_at', substr_count($sql, 'CREATE TABLE') === 1 && str_contains($sql, 'IF NOT EXISTS')
    && str_contains($sql, 'InnoDB') && str_contains($sql, 'utf8mb4') && str_contains($sql, 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT')
    && str_contains($sql, 'created_at DATETIME NOT NULL') && str_contains($sql, 'updated_at DATETIME NOT NULL'));
$cols = array_column($pdo->query('PRAGMA table_info(provider_calls)')->fetchAll(), 'name');
check('the call log has kind, provider, action, reference, ok, error, duration and user', $cols === ['id', 'kind', 'provider', 'action', 'reference', 'ok', 'error', 'duration_ms', 'user_id', 'created_at', 'updated_at'], json_encode($cols));
$indexes = array_column($pdo->query('PRAGMA index_list(provider_calls)')->fetchAll(), 'name');
check('both indexes were created', in_array('idx_provider_calls_kind', $indexes, true) && in_array('idx_provider_calls_reference', $indexes, true), json_encode($indexes));
$before = $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn();
MysqlToSqlite::apply($pdo, [$mig . $file]);
check('applying it a second time changes nothing', $before === $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn());

// ============================================================ 2. registry
echo "\n2. Registry\n";
Registry::reset();
check('nothing is registered before wiring', Registry::courierNames() === [] && Registry::smsNames() === []);
Wiring::register();
check('wiring registers the test courier and the test SMS gateway', Registry::courierNames() === ['fake'] && Registry::smsNames() === ['fake']);
$ps = ProviderSettings::default();
check('the test courier and gateway build from the registry', Registry::courierInstance('fake', $ps) instanceof FakeCourier && Registry::smsInstance('fake', $ps) instanceof FakeSms);
check('an unknown name builds nothing', Registry::courierInstance('nope', $ps) === null && Registry::smsInstance('nope', $ps) === null);
Wiring::register();
Wiring::register(true);
Registry::courier('fake', static fn(ProviderSettings $s): CourierProvider => new FakeCourier($s));
check('registering the same name again replaces it, it does not double up', Registry::courierNames() === ['fake']);
check('a bad name is refused', throwsInvalid(fn() => Registry::courier('Bad Name', static fn() => null)) && throwsInvalid(fn() => Registry::sms('', static fn() => null)));
Registry::reset();
check('reset empties the registry', Registry::courierNames() === [] && Registry::smsNames() === []);
Wiring::register(true);

// ============================================================ 3. settings group
echo "\n3. Providers settings\n";
$reg = SettingsRegistry::load();
check('the providers group needs settings.manage and is right after payments', isset($reg->groups()['providers']) && $reg->group('providers')['permission'] === 'settings.manage'
    && array_keys($reg->groups())[7] === 'providers');
check('a courier and a gateway start at none', $reg->field('courier_provider')['default'] === '' && $reg->field('courier_provider')['choices'] === ['' => 'None', 'fake' => 'Test courier (no real parcel)']
    && $reg->field('sms_provider')['choices'] === ['' => 'None', 'fake' => 'Test SMS gateway (no message sent)']);
$secretKeys = ['courier_api_key', 'courier_api_secret', 'sms_api_key'];
$allSecret = true;
$anyPublic = false;
foreach ($secretKeys as $k) {
    $allSecret = $allSecret && $reg->field($k) !== null && $reg->field($k)['secret'] === true && $reg->field($k)['group'] === 'providers';
}
foreach ($reg->fields('providers') as $f) {
    $anyPublic = $anyPublic || $f['public'] || $f['secret'] && $f['public'];
}
check('the API keys are secrets and nothing in the group is public', $allSecret && !$anyPublic);
check('no providers key reaches the storefront', array_intersect(array_keys($reg->fields('providers')), array_keys($svc->publicSettings())) === []);
check('an unknown courier is refused with a field error', isset($svc->validateGroup('providers', ['courier_provider' => 'nope'], null)[2]['courier_provider']));
check('a sender ID with symbols is refused', isset($svc->validateGroup('providers', ['sms_sender_id' => 'My Shop!'], null)[2]['sms_sender_id'])
    && $svc->validateGroup('providers', ['sms_sender_id' => 'My Shop 1'], null)[2] === []);

// ============================================================ 4. nothing set up yet
echo "\n4. Nothing set up yet\n";
$providers = ProviderService::make();
check('no provider is chosen, so nothing is ready', $providers->courier() === null && $providers->sms() === null && !$providers->ready('courier') && !$providers->ready('sms'));
$r = $providers->test('courier');
check('the test button says what to do in plain words', $r->ok === false && str_contains($r->error, 'No courier is set up'), $r->error);
check('booking and texting fail without a provider', $providers->book(['order_number' => 1001])->ok === false && $providers->sendSms('01712345678', 'hi')->ok === false);
check('a call with no provider is not logged (there is nothing to log)', $providers->calls() === []);

// ============================================================ 5. the test providers
echo "\n5. Test courier and test SMS gateway\n";
$courierKey = 'COURIER-KEY-PLAINTEXT-7f3a2b';
$smsKey = 'SMS-KEY-PLAINTEXT-91c4de';
[$clean, $clear, $err] = $svc->validateGroup('providers', ['courier_provider' => 'fake', 'courier_api_key' => $courierKey, 'sms_provider' => 'fake', 'sms_api_key' => $smsKey, 'sms_sender_id' => 'My Shop'], null);
check('good provider values validate', $err === [] && count($clean) === 5, json_encode($err));
$svc->apply('providers', $clean, $clear, 1);
check('the chosen providers are saved and ready', $settings->get('courier_provider') === 'fake' && $settings->get('sms_provider') === 'fake' && $svc->typed('sms_sender_id') === 'My Shop');
$storedKey = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'courier_api_key'")->fetchColumn();
check('the keys are stored encrypted, not in plain text', str_starts_with($storedKey, 'enc:v1:') && !str_contains($storedKey, $courierKey) && $settings->get('courier_api_key') === $courierKey);
$providers = ProviderService::make();
check('the chosen providers are built and ready', $providers->ready('courier') && $providers->ready('sms') && $providers->courier()?->name() === 'fake' && $providers->sms()?->name() === 'fake');
check('the test button answers ready for both', $providers->test('courier')->ok === true && $providers->test('sms')->ok === true);
$r = $providers->book(['order_number' => 1001]);
check('the test courier books and gives a consignment number', $r->ok && $r->reference === 'FAKE-1001', (string) $r->reference);
check('the courier returns a status the owner screen can show', ($r->data['status'] ?? '') === 'booked');
check('tracking the consignment works, an unknown one is refused', $providers->track('FAKE-1001')->ok === true && $providers->track('XX-1')->ok === false);
check('an order without a number is not booked', $providers->book([])->ok === false);
$msg = 'Your order 1001 is confirmed. Secret text nobody should store.';
$sms = $providers->sendSms('+8801712345678', $msg);
check('the test gateway sends and gives a message id', $sms->ok && preg_match('/^FAKE-SMS-[a-f0-9]{8}$/D', (string) $sms->reference) === 1, (string) $sms->reference);
check('a phone number the shop cannot text is refused', $providers->sendSms('12345', 'hi')->ok === false);
check('an empty message is refused', $providers->sendSms('01712345678', "   \n")->ok === false);
$calls = $providers->calls('');
check('every call is logged, newest first', count($calls) >= 7 && ($calls[0]['action'] ?? '') === 'send' && in_array('book', array_column($calls, 'action'), true), (string) count($calls));
check('a booking row holds the consignment and no error', (function () use ($calls): bool {
    foreach ($calls as $c) {
        if ($c['action'] === 'book' && $c['ok'] === true) {
            return $c['reference'] === 'FAKE-1001' && $c['error'] === null && $c['kind'] === 'courier' && $c['provider'] === 'fake';
        }
    }
    return false;
})());
check('the text of a message is never saved', !str_contains(json_encode($providers->calls()), 'Secret text nobody should store'));
check('calls can be filtered by kind and limited', count($providers->calls('sms', 2)) === 2 && $providers->calls('sms', 2)[0]['kind'] === 'sms');
check('a saved row carries no key', !str_contains(json_encode($providers->calls()), $courierKey) && !str_contains(json_encode($providers->calls()), $smsKey));

// ============================================================ 6. failures and secrets
echo "\n6. A provider that says no, or breaks\n";
Registry::courier('leaky', static fn(ProviderSettings $s): CourierProvider => new class($s) implements CourierProvider {
    public function __construct(private ProviderSettings $s) {}
    public function name(): string { return 'leaky'; }
    public function label(): string { return 'Leaky courier'; }
    public function secrets(): array { return [$this->s->get('courier_api_key')]; }
    public function book(array $order): ProviderResult { return ProviderResult::fail('nope'); }
    public function track(string $consignment): ProviderResult { return ProviderResult::fail('nope'); }
    public function test(): ProviderResult { return ProviderResult::fail('The key ' . $this->s->get('courier_api_key') . ' was rejected (401).'); }
});
Registry::sms('boom', static fn(ProviderSettings $s): SmsProvider => new class implements SmsProvider {
    public function name(): string { return 'boom'; }
    public function label(): string { return 'Broken gateway'; }
    public function secrets(): array { return []; }
    public function send(string $phone, string $text): ProviderResult { throw new RuntimeException('socket closed with token ' . $phone); }
    public function test(): ProviderResult { throw new RuntimeException('unexpected'); }
});
$settings->set('courier_provider', 'leaky', false, 'providers', 1);
$r = $providers->test('courier', 5);
check('a refusal is passed to the owner', $r->ok === false && str_contains($r->error, 'was rejected'), $r->error);
$row = $providers->calls('courier', 1)[0];
check('the saved error is cleaned: the key is gone and [hidden] takes its place', !str_contains((string) $row['error'], $courierKey) && str_contains((string) $row['error'], '[hidden]'), (string) $row['error']);
check('the test row remembers who pressed the button', $providers->recentTests('courier', 5) === 1 && $providers->recentTests('courier', 6) === 0);
$settings->set('sms_provider', 'boom', false, 'providers', 1);
$r = $providers->test('sms', 5);
check('a provider that breaks gives one plain message, not a crash', $r->ok === false && str_contains($r->error, 'unexpected error') && $r->retryable === true, $r->error);
check('the broken call is still logged as failed', $providers->calls('sms', 1)[0]['ok'] === false);
$settings->set('courier_provider', 'fake', false, 'providers', 1);
$settings->set('sms_provider', 'fake', false, 'providers', 1);

// ============================================================ 7. admin endpoints
echo "\n7. Admin endpoints\n";
$router = new Router();
(require dirname(__DIR__) . '/app/routes/admin_providers.php')($router);
$mine = array_values(array_filter(\App\Auth\Guard::registry(), static fn(array $r): bool => str_contains($r['pattern'], '/admin/providers')));
check('two provider routes are registered through Guard', count($mine) === 2, (string) count($mine));
$loginsOk = true; $permOk = true; $csrfOk = true;
foreach ($mine as $r) {
    $loginsOk = $loginsOk && $r['public'] === false;
    $permOk = $permOk && $r['permission'] === 'settings.manage';
    if (in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $csrfOk = $csrfOk && $r['csrf'] === true;
    }
}
check('every provider route needs login, settings.manage and the CSRF header', $loginsOk && $permOk && $csrfOk);
$resp = $router->dispatch(new Request('GET', '/admin/providers'));
check('no login: 401 unauthenticated', $resp->status === 401 && ($resp->body['error']['code'] ?? '') === 'unauthenticated');

$owner = ['user' => ['id' => 7, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
[$st, $p] = call(fn() => ProvidersController::index([], $owner));
check('the owner sees both providers and the chosen ones', $st === 200 && ($p['data']['couriers'][0] ?? null) === ['name' => 'fake', 'label' => 'Test courier (no real parcel)', 'active' => true]
    && ($p['data']['sms'][0]['active'] ?? false) === true, json_encode($p['data']['couriers'] ?? null));
check('the list carries recent calls but no key', $st === 200 && count($p['data']['calls']) > 0 && !str_contains(json_encode($p['data']), $courierKey));
[$st, $p] = call(fn() => ProvidersController::test(['kind' => 'courier'], $owner));
check('the test button answers for the courier', $st === 200 && ($p['data']['ok'] ?? false) === true && str_contains((string) ($p['data']['message'] ?? ''), 'courier answered'), json_encode($p['data'] ?? null));
[$st, $p] = call(fn() => ProvidersController::test(['kind' => 'email'], $owner));
check('an unknown kind is 404', $st === 404);
for ($i = 0; $i < 4; $i++) {
    [$st] = call(fn() => ProvidersController::test(['kind' => 'courier'], $owner));
}
[$st, $p] = call(fn() => ProvidersController::test(['kind' => 'courier'], $owner));
check('the sixth test in a minute is refused', $st === 429 && ($p['error']['code'] ?? '') === 'rate_limited');
$settings->set('courier_provider', '', false, 'providers', 1);
[$st, $p] = call(fn() => ProvidersController::test(['kind' => 'courier'], $owner));
check('testing with no provider chosen is a clear 422, not a 500', $st === 422 && ($p['error']['code'] ?? '') === 'provider_not_ready');
$settings->set('courier_provider', 'fake', false, 'providers', 1);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

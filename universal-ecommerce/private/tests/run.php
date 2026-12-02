<?php
declare(strict_types=1);

/**
 * Command line checks:  php private/tests/run.php
 * Covers: encryption round trip, settings set/get/masked, migration idempotency, response envelope, router errors, log redaction, .env parsing.
 *
 * Database: by default an in-memory SQLite database is used (no server needed) with small portable
 * test migrations. To test against real MySQL, point to an EMPTY test database:
 *   TEST_DB_HOST=localhost TEST_DB_NAME=shop_test TEST_DB_USER=root TEST_DB_PASSWORD=secret php private/tests/run.php
 * In that mode the real files in private/migrations/ are used.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Crypto;
use App\Core\CryptoException;
use App\Core\Db;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Migrator;
use App\Http\ApiException;
use App\Http\ErrorHandler;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Services\Settings;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $extra === '' ? '' : " ($extra)") . "\n";
}
function throws(callable $fn, string $class, ?string $contains = null): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e instanceof $class && ($contains === null || str_contains($e->getMessage(), $contains));
    }
    return false;
}

$logDir = sys_get_temp_dir() . '/shop-test-logs-' . bin2hex(random_bytes(4));
Logger::configure($logDir);
date_default_timezone_set('UTC');

// ---------- database ----------
$mysql = getenv('TEST_DB_NAME') !== false && getenv('TEST_DB_NAME') !== '';
if ($mysql) {
    $pdo = Db::connect(['host' => getenv('TEST_DB_HOST') ?: 'localhost', 'port' => getenv('TEST_DB_PORT') ?: '3306',
        'name' => (string) getenv('TEST_DB_NAME'), 'user' => (string) getenv('TEST_DB_USER'), 'password' => (string) getenv('TEST_DB_PASSWORD')]);
    $migDir = PRIVATE_PATH . '/migrations';
    echo "Database: MySQL (real migrations)\n";
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $migDir = sys_get_temp_dir() . '/shop-test-mig-' . bin2hex(random_bytes(4));
    mkdir($migDir);
    $pdo->exec('CREATE TABLE schema_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    file_put_contents($migDir . '/0100_a.sql', "-- first\nCREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT);\n");
    file_put_contents($migDir . '/0102_b.sql', "CREATE TABLE t_one (id INTEGER);\nCREATE TABLE t_two (id INTEGER);\n");
    echo "Database: SQLite in memory (portable test migrations; MySQL syntax not covered)\n";
}

echo "\nMigrations\n";
$m = new Migrator($pdo, $migDir);
$first = $m->run();
check('first run applies every file', count($first) === count($m->files()) && $first !== [], json_encode($first));
$second = $m->run();
check('second run changes nothing', $second === [], json_encode($second));
$rows = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
check('each file recorded exactly once', $rows === count($m->files()));
check('latest number is reported', $m->latestNumber() === substr((string) end($first), 0, 4));
check('SQL splitter ignores comments and blank statements', Migrator::split("-- x\nCREATE TABLE a (id INT);\n\nCREATE TABLE b (id INT);\n") === ['CREATE TABLE a (id INT)', 'CREATE TABLE b (id INT)']);
$bad = sys_get_temp_dir() . '/shop-test-bad-' . bin2hex(random_bytes(4));
mkdir($bad);
file_put_contents($bad . '/0100_bad.sql', "THIS IS NOT SQL;\n");
$pdo2 = $mysql ? $pdo : new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$mysql) {
    $pdo2->exec('CREATE TABLE schema_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
}
check('a failing migration stops with a clear message and is not recorded',
    throws(fn() => (new Migrator($pdo2, $bad))->run(), \App\Core\MigrationException::class, '0100_bad.sql')
    && !in_array('0100_bad.sql', (new Migrator($pdo2, $bad))->applied(), true));

echo "\nEncryption\n";
$key = base64_encode(random_bytes(32));
$crypto = new Crypto($key);
$enc = $crypto->encrypt('my-secret-token-123', 'payments.bkash_key');
check('round trip returns the original', $crypto->decrypt($enc, 'payments.bkash_key') === 'my-secret-token-123');
check('stored form has version prefix and hides the value', str_starts_with($enc, 'enc:v1:') && !str_contains($enc, 'my-secret'));
check('fresh nonce each time', $crypto->encrypt('x') !== $crypto->encrypt('x'));
check('different APP_KEY fails with a clear error', throws(fn() => (new Crypto(base64_encode(random_bytes(32))))->decrypt($enc, 'payments.bkash_key'), CryptoException::class, 'APP_KEY'));
check('wrong setting key (AAD) fails', throws(fn() => $crypto->decrypt($enc, 'other.key'), CryptoException::class));
check('tampered value fails', throws(fn() => $crypto->decrypt(substr($enc, 0, -4) . 'AAAA', 'payments.bkash_key'), CryptoException::class));
check('unknown key version fails clearly', throws(fn() => $crypto->decrypt('enc:v9:AAAA', 'x'), CryptoException::class, 'version'));
check('bad APP_KEY is rejected', throws(fn() => new Crypto('short'), CryptoException::class));

echo "\nSettings\n";
$s = new Settings($pdo, $crypto);
$s->set('shop.name', 'My Shop');
$s->set('payments.bkash_secret', 'abc123SECRET', true);
$s->setMany(['shop.phone' => '01700000000', 'shop.email' => 'a@b.c'], 'shop');
check('get returns plain value', $s->get('shop.name') === 'My Shop');
check('get returns default when missing', $s->get('nope', 'dflt') === 'dflt');
check('secret decrypts through the service', $s->get('payments.bkash_secret') === 'abc123SECRET');
$raw = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key='payments.bkash_secret'")->fetchColumn();
check('secret is encrypted in the database', str_starts_with($raw, 'enc:v1:') && !str_contains($raw, 'abc123SECRET'));
check('group name defaults to the key prefix', array_keys($s->getMany('payments')) === ['payments.bkash_secret']);
check('getMany by group', $s->getMany('shop') === ['shop.email' => 'a@b.c', 'shop.name' => 'My Shop', 'shop.phone' => '01700000000']);
$mk = $s->masked('payments.bkash_secret');
check('masked secret shows only that it is set', $mk === ['value' => null, 'is_secret' => true, 'is_set' => true] && !str_contains(json_encode($s->maskedGroup('payments')), 'abc123'));
check('masked unset key', $s->masked('payments.nothing') === ['value' => null, 'is_secret' => false, 'is_set' => false]);
$s->set('shop.name', 'Renamed');
check('update works and cache is cleared', $s->get('shop.name') === 'Renamed');
$s->set('payments.bkash_secret', 'newvalue99');
check('flag is kept on update, value re-encrypted', $s->get('payments.bkash_secret') === 'newvalue99'
    && str_starts_with((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key='payments.bkash_secret'")->fetchColumn(), 'enc:v1:'));
check('a secret cannot become plain', throws(fn() => $s->set('payments.bkash_secret', 'x', false), InvalidArgumentException::class));
check('bad key name rejected', throws(fn() => $s->set('Bad Key', 'x'), InvalidArgumentException::class));
$s->set('payments.bkash_secret', '');
check('empty secret reads as not set', $s->masked('payments.bkash_secret')['is_set'] === false);
$s->set('payments.bkash_secret', 'abc123SECRET');
$wrong = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
check('changed APP_KEY makes get fail safely with a clear error', throws(fn() => $wrong->get('payments.bkash_secret'), CryptoException::class, 'APP_KEY'));
check('masked still works with a changed APP_KEY', $wrong->masked('payments.bkash_secret')['is_set'] === true);

echo "\nResponse envelope\n";
$ok = Response::ok(['a' => 1]);
check('ok shape', $ok->status === 200 && $ok->body === ['ok' => true, 'data' => ['a' => 1]]);
$er = Response::error(422, 'validation_failed', 'Fix the form.', ['email' => 'Required']);
check('error shape', $er->body === ['ok' => false, 'error' => ['code' => 'validation_failed', 'message' => 'Fix the form.', 'fields' => ['email' => 'Required']]]);
$pg = Response::paginated([1, 2], 45, 2, 20);
check('paginated shape', $pg->body['data']['pagination'] === ['page' => 2, 'per_page' => 20, 'total' => 45, 'total_pages' => 3]);
check('per_page is capped at 100', (new Request('GET', '/x', ['per_page' => '5000']))->perPage() === 100);

echo "\nRouter and errors\n";
$r = new Router();
$r->get('/ping', fn() => ['pong' => true]);
$r->post('/echo', fn(Request $q) => $q->json());
$r->get('/items/{id:\d+}', fn(Request $q) => ['id' => $q->param('id')]);
$r->get('/guarded', fn() => ['ok' => 1], ['gate:yes']);
$r->middleware('gate', fn(?string $arg) => fn(Request $q, callable $next) => $arg === 'yes' ? Response::error(403, 'forbidden', 'No.') : $next($q));
$run = static function (Request $q) use ($r): Response {
    try {
        return $r->dispatch($q);
    } catch (Throwable $e) {
        return ErrorHandler::toResponse($e);
    }
};
$json = ['content-type' => 'application/json'];
check('known route works', $run(new Request('GET', '/ping'))->body === ['ok' => true, 'data' => ['pong' => true]]);
check('path parameter', $run(new Request('GET', '/items/42'))->body['data']['id'] === '42');
$nf = $run(new Request('GET', '/nowhere'));
check('unknown route is a JSON 404', $nf->status === 404 && $nf->body['error']['code'] === 'not_found' && $nf->body['ok'] === false);
$bad = $run(new Request('GET', '/items/abc'));
check('pattern rule makes 404', $bad->status === 404);
$na = $run(new Request('DELETE', '/ping'));
check('wrong method is a JSON 405 with Allow', $na->status === 405 && $na->body['error']['code'] === 'method_not_allowed' && str_contains($na->headers['Allow'] ?? '', 'GET'));
$bj = $run(new Request('POST', '/echo', [], $json, '{"a": '));
check('broken JSON is a JSON 400', $bj->status === 400 && $bj->body['error']['code'] === 'invalid_json');
check('good JSON passes', $run(new Request('POST', '/echo', [], $json, '{"a":1}'))->body['data'] === ['a' => 1]);
check('non-JSON content type is 415', $run(new Request('POST', '/echo', [], ['content-type' => 'text/plain'], 'hi'))->status === 415);
check('oversized body is 413', $run(new Request('POST', '/echo', [], $json, str_repeat('a', Request::MAX_BODY_BYTES + 1)))->status === 413);
check('middleware can stop a request', $run(new Request('GET', '/guarded'))->status === 403);
$r->get('/boom', fn() => throw new RuntimeException('secret detail /var/www/x'));
$boom = $run(new Request('GET', '/boom'));
check('production error hides details and gives a request ID',
    $boom->status === 500 && !str_contains(json_encode($boom->body), 'secret detail') && isset($boom->body['error']['request_id']));
$r->get('/nomw', fn() => 1, ['missing']);
check('unknown middleware fails closed (500, not skipped)', $run(new Request('GET', '/nomw'))->status === 500);

echo "\nLogging\n";
Logger::addSecret('abc123SECRET');
Logger::error('Login failed password=hunter2 for user', ['password' => 'hunter2', 'api_key' => 'k-999', 'note' => 'secret abc123SECRET here', 'wallet' => '01712345678', 'ok' => 'visible', 'bkash_token' => 't']);
Logger::info('enc value ' . $enc . ' card 4111111111111111');
$logText = (string) file_get_contents($logDir . '/app-' . gmdate('Y-m-d') . '.log');
check('log file written', $logText !== '');
check('passwords, tokens, keys, secrets, wallet and card numbers are redacted',
    !preg_match('/hunter2|k-999|abc123SECRET|01712345678|4111111111111111|enc:v1:[A-Za-z0-9+\/=]{10}/', $logText) && str_contains($logText, 'visible'));
file_put_contents($logDir . '/app-2000-01-01.log', 'old');
Logger::configure($logDir);
Logger::info('trigger cleanup');
check('old log files are removed', !is_file($logDir . '/app-2000-01-01.log'));

echo "\n.env\n";
$tricky = ['APP_KEY' => $key, 'DB_PASSWORD' => 'pa"ss\\w#rd $x=1', 'DB_HOST' => 'localhost'];
check('.env format/parse round trip with special characters', Env::parse(Env::format($tricky)) === $tricky);
$good = ['APP_ENV' => 'production', 'APP_URL' => 'https://x.com', 'APP_KEY' => $key, 'DB_HOST' => 'h', 'DB_PORT' => '3306', 'DB_NAME' => 'n', 'DB_USER' => 'u', 'DB_PASSWORD' => ''];
check('valid config passes (empty DB password allowed)', !throws(fn() => Env::validate($good), Throwable::class));
$missing = $good;
unset($missing['DB_NAME']);
check('missing key gives a clear message without values', throws(fn() => Env::validate($missing), \App\Core\ConfigException::class, 'DB_NAME'));
check('bad APP_KEY rejected', throws(fn() => Env::validate(['APP_KEY' => 'abc'] + $good), \App\Core\ConfigException::class, 'APP_KEY'));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

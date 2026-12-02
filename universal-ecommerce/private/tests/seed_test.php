<?php
declare(strict_types=1);

// Homepage seed tests (no web server, no MySQL): php private/tests/seed_test.php
// The real tools/seed.php runs in a child process against a SQLite file built from the real migration files, so the
// check covers the script a fresh install runs, not a copy of its data. It does NOT prove the SQL on MySQL/MariaDB.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/support/TestDb.php';

use App\Appearance\Appearance;
use App\Appearance\ThemeFile;
use App\Core\{App, Env, Logger, Migrator};
use App\Storefront\{Session, Shop};

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $extra === '' ? '' : " ($extra)") . "\n";
}

// ---- environment ----------------------------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/shop-seed-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$envFile = PRIVATE_PATH . '/.env';
$madeEnv = !is_file($envFile);
if ($madeEnv) {
    // A test run on a machine with no install: App::boot() only needs a valid file, the connection is replaced below.
    file_put_contents($envFile, "APP_ENV=\"development\"\nAPP_URL=\"http://127.0.0.1\"\nAPP_KEY=\"" . base64_encode(random_bytes(32)) . "\"\n"
        . "DB_HOST=\"localhost\"\nDB_PORT=\"3306\"\nDB_NAME=\"test\"\nDB_USER=\"test\"\nDB_PASSWORD=\"\"\n");
}
$cleanup = static function () use ($tmp, $envFile, $madeEnv): void {
    if ($madeEnv) {
        @unlink($envFile);
    }
    foreach (glob($tmp . '/*') ?: [] as $f) {
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($tmp);
};
register_shutdown_function($cleanup);

Env::load($envFile);
Logger::configure($tmp . '/logs');
mkdir($tmp . '/logs', 0775, true);
Session::start(); // one CLI session, started before any output

// ---- an empty homepage, built from the real migrations ---------------------------------------------------------
$dbFile = $tmp . '/seed.sqlite';
$pdo = TestDb::open($dbFile);
foreach (glob(TestDb::translatedDir(PRIVATE_PATH . '/migrations') . '/*.sql') ?: [] as $file) {
    foreach (Migrator::split((string) file_get_contents($file)) as $statement) {
        $pdo->exec($statement);
    }
}
App::useForTesting($pdo);

check('the homepage starts empty', (int) $pdo->query('SELECT COUNT(*) FROM home_sections')->fetchColumn() === 0);

// ---- run the seeder a fresh install runs ------------------------------------------------------------------------
echo "\nSeeding\n";
$proc = proc_open([PHP_BINARY, __DIR__ . '/support/seed_runner.php', $dbFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$output = '';
$errors = '';
if (is_resource($proc)) {
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
} else {
    $code = 1;
}
check('tools/seed.php finishes without an error', $code === 0, trim($errors) !== '' ? substr(trim($errors), 0, 300) : $output);
check('the seeder reports both banners', substr_count($output, 'homepage section created: hero') === 2, $output);

// ---- what it wrote ----------------------------------------------------------------------------------------------
$pdo = TestDb::open($dbFile);
App::useForTesting($pdo);
$rows = $pdo->query('SELECT id, type, config, sort_order, is_visible FROM home_sections ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
check('the seeder fills the homepage', count($rows) === 7, (string) count($rows));
$first = $rows[0] ?? [];
$second = $rows[1] ?? [];
check('the first two sections are visible banners', ($first['type'] ?? '') === 'hero' && ($second['type'] ?? '') === 'hero'
    && (int) ($first['is_visible'] ?? 0) === 1 && (int) ($second['is_visible'] ?? 0) === 1);
check('the banners sit back to back at the top', (int) ($first['sort_order'] ?? 0) === 1 && (int) ($second['sort_order'] ?? 0) === 2);
$config = json_decode((string) ($second['config'] ?? ''), true);
check('the second banner has its own headline', is_array($config) && ($config['headline'] ?? '') === 'New season, new silhouettes', (string) ($second['config'] ?? ''));

// ---- what a visitor gets ----------------------------------------------------------------------------------------
Appearance::useFileForTesting(new ThemeFile($tmp . '/assets'));
$home = Shop::make()->home();
$track = preg_match('/data-slides>(.*?)class="hero-ctl"/s', $home, $m) === 1 ? $m[1] : '';
check('the seeded home renders one slider track', substr_count($home, 'data-slides') === 1);
check('the track holds both banners', substr_count($track, 'class="hero-slide"') === 2, (string) substr_count($track, 'class="hero-slide"'));
check('the slider has one set of arrows, dots and a pause button', substr_count($home, 'data-hero-prev') === 1
    && substr_count($home, 'data-hero-next') === 1 && substr_count($home, 'data-hero-dots') === 1 && substr_count($home, 'data-hero-pause') === 1);

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

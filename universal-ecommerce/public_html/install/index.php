<?php
declare(strict_types=1);

/**
 * Browser installer. Steps: requirements -> database -> (extra steps, see extra-steps.php) -> finish.
 * After "finish" a lock file is written and this page refuses to run. Delete the install/ folder afterwards.
 */

use App\Core\Db;
use App\Core\Env;
use App\Core\Migrator;
use App\Core\Requirements;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page(string $title, string $body, int $status = 200): never
{
    http_response_code($status);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' - Shop setup</title><style>'
        . 'body{font:16px/1.5 system-ui,sans-serif;margin:0;background:#f4f5f7;color:#1a1d21}'
        . 'main{max-width:560px;margin:0 auto;padding:16px}'
        . '.card{background:#fff;border:1px solid #d5d9de;border-radius:8px;padding:16px 20px;margin-bottom:16px}'
        . 'h1{font-size:1.4rem;margin:8px 0 12px}h2{font-size:1.1rem;margin:0 0 8px}'
        . 'label{display:block;font-weight:600;margin:14px 0 4px}'
        . 'input,select{width:100%;box-sizing:border-box;min-height:44px;padding:8px 10px;font:inherit;border:1px solid #6b7280;border-radius:6px;background:#fff;color:inherit}'
        . 'input:focus,select:focus,button:focus,a:focus{outline:3px solid #1d4ed8;outline-offset:2px}'
        . 'button,.btn{display:inline-block;min-height:44px;padding:10px 20px;margin-top:18px;font:inherit;font-weight:600;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer;text-decoration:none}'
        . '.hint{color:#4b5563;font-size:.9rem;margin:4px 0 0}'
        . '.err{color:#991b1b;font-weight:600;margin:4px 0 0}'
        . '.box-err{background:#fef2f2;border:1px solid #991b1b;color:#7f1d1d;padding:10px 14px;border-radius:6px;margin-bottom:12px}'
        . '.box-ok{background:#f0fdf4;border:1px solid #166534;color:#14532d;padding:10px 14px;border-radius:6px;margin-bottom:12px}'
        . 'ul.checks{list-style:none;padding:0;margin:0}ul.checks li{padding:8px 0;border-bottom:1px solid #e5e7eb}'
        . '@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}'
        . '</style></head><body><main><h1>Shop setup</h1>' . $body . '</main></body></html>';
    exit;
}

// ---- find the private folder and load the class loader ----
$private = null;
foreach ([dirname(__DIR__, 2) . '/private', dirname(__DIR__) . '/private'] as $dir) {
    if (is_file($dir . '/app/bootstrap.php')) {
        $private = $dir;
        break;
    }
}
if ($private === null) {
    page('Problem', '<div class="card"><div class="box-err">The "private" folder was not found. Upload the whole package, then reload this page.</div></div>', 500);
}
require $private . '/app/bootstrap.php';

// ---- locked after use ----
$lockFile = $private . '/storage/installed.lock';
if (is_file($lockFile)) {
    page('Already installed', '<div class="card"><h2>Setup is already finished</h2>'
        . '<p>For safety this page will not run again. Please delete the <strong>install</strong> folder from your hosting file manager.</p></div>', 403);
}

// ---- session (for the form security token and step progress) ----
$sessDir = $private . '/storage/sessions';
if (is_dir($sessDir) && is_writable($sessDir)) {
    session_save_path($sessDir);
}
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443'
    || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('shop_install');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https, 'path' => '/']);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$_SESSION['done'] ??= [];

$extra = require __DIR__ . '/extra-steps.php';
$extraById = [];
foreach ($extra as $s) {
    $extraById[$s['id']] = $s;
}
$order = array_merge(['requirements', 'database'], array_keys($extraById), ['finish']);

function done_step(string $id): bool
{
    return !empty($_SESSION['done'][$id]);
}

function install_redirect(string $step): never
{
    header('Location: ?step=' . rawurlencode($step), true, 303);
    exit;
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function steps_nav(array $order, string $current): string
{
    $i = array_search($current, $order, true);
    return '<p class="hint">Step ' . ((int) $i + 1) . ' of ' . count($order) . '</p>';
}

$step = (string) ($_GET['step'] ?? 'requirements');
if (!in_array($step, $order, true)) {
    $step = 'requirements';
}
// Do not allow jumping ahead.
$idx = array_search($step, $order, true);
for ($i = 0; $i < $idx; $i++) {
    if (!done_step($order[$i])) {
        install_redirect($order[$i]);
    }
}

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
    page('Please try again', '<div class="card"><div class="box-err">The page expired. Go back, reload it, and try again.</div></div>', 403);
}

// ===================================================================
if ($step === 'requirements') {
    $rows = Requirements::check($private);
    $ok = Requirements::allPass($rows);
    if ($post && $ok) {
        $_SESSION['done']['requirements'] = true;
        install_redirect('database');
    }
    $html = steps_nav($order, $step) . '<div class="card"><h2>Does your hosting meet the needs?</h2><ul class="checks">';
    foreach ($rows as $r) {
        $html .= '<li>' . ($r['ok'] ? '<strong>Pass</strong> - ' : '<strong style="color:#991b1b">Fail</strong> - ') . h($r['label'])
            . ($r['ok'] ? '' : '<div class="err">' . h($r['help']) . '</div>') . '</li>';
    }
    $html .= '</ul>';
    $html .= $ok
        ? '<form method="post" action="?step=requirements">' . csrf_field() . '<button type="submit">Continue</button></form>'
        : '<div class="box-err" style="margin-top:14px">Fix the items marked Fail, then reload this page.</div>';
    page('Server check', $html . '</div>');
}

// ===================================================================
if ($step === 'database') {
    $errors = [];
    $old = [
        'app_url' => ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => '',
        'mode' => 'production', 'timezone' => Env::DEFAULT_TIMEZONE,
    ];
    $general = '';
    if ($post) {
        foreach (array_keys($old) as $k) {
            $old[$k] = trim((string) ($_POST[$k] ?? $old[$k]));
        }
        $dbPass = (string) ($_POST['db_password'] ?? '');
        $old['app_url'] = rtrim($old['app_url'], '/');

        if (!preg_match('~^https?://[^\s/]+[^\s]*$~i', $old['app_url'])) {
            $errors['app_url'] = 'Enter the full web address, starting with https:// (for example https://myshop.com).';
        }
        if ($old['db_host'] === '') { $errors['db_host'] = 'Enter the database host. On most hosts this is "localhost".'; }
        if (!ctype_digit($old['db_port']) || (int) $old['db_port'] < 1 || (int) $old['db_port'] > 65535) { $errors['db_port'] = 'Enter a number such as 3306.'; }
        if ($old['db_name'] === '') { $errors['db_name'] = 'Enter the database name from your hosting panel.'; }
        if ($old['db_user'] === '') { $errors['db_user'] = 'Enter the database user name from your hosting panel.'; }
        if (!in_array($old['mode'], ['production', 'development'], true)) { $errors['mode'] = 'Choose one of the options.'; }
        if (!in_array($old['timezone'], DateTimeZone::listIdentifiers(), true)) { $errors['timezone'] = 'Enter a time zone name such as Asia/Dhaka.'; }
        foreach (['app_url' => $old['app_url'], 'db_host' => $old['db_host'], 'db_name' => $old['db_name'], 'db_user' => $old['db_user'], 'db_password' => $dbPass] as $field => $val) {
            if (preg_match('/[\r\n\0]/', $val)) {
                $errors[$field] = 'This value cannot contain line breaks.';
            }
        }

        if (!$errors) {
            $cfg = ['host' => $old['db_host'], 'port' => $old['db_port'], 'name' => $old['db_name'], 'user' => $old['db_user'], 'password' => $dbPass];
            try {
                $pdo = Db::connect($cfg);
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? $e->getCode());
                $general = match (true) {
                    $code === 1045 => 'The database user name or password is wrong. Check them in your hosting panel.',
                    $code === 1049 => 'There is no database with that name. Create an empty database in your hosting panel first, then enter its name here.',
                    $code === 1044 => 'This database user is not allowed to use that database. Add the user to the database in your hosting panel.',
                    in_array($code, [2002, 2003, 2006], true) => 'Cannot reach the database server. Check the host and port (most hosts use "localhost" and 3306).',
                    default => 'Could not connect to the database (error code ' . $code . '). Check all the details above.',
                };
            }
            if (!$general) {
                // Keep the same APP_KEY if this step is repeated after a failure, so nothing saved becomes unreadable.
                $envFile = $private . '/.env';
                $appKey = null;
                if (is_file($envFile)) {
                    $existing = Env::parse((string) file_get_contents($envFile));
                    $k = base64_decode($existing['APP_KEY'] ?? '', true);
                    $appKey = ($k !== false && strlen($k) === 32) ? $existing['APP_KEY'] : null;
                }
                $appKey ??= Env::generateAppKey();
                $text = Env::format([
                    'APP_ENV' => $old['mode'], 'APP_URL' => $old['app_url'], 'APP_KEY' => $appKey, 'APP_TIMEZONE' => $old['timezone'],
                    'DB_HOST' => $old['db_host'], 'DB_PORT' => $old['db_port'], 'DB_NAME' => $old['db_name'],
                    'DB_USER' => $old['db_user'], 'DB_PASSWORD' => $dbPass,
                ]);
                if (@file_put_contents($envFile, $text, LOCK_EX) === false) {
                    $general = 'Could not write the settings file private/.env. Make the private folder writable and try again.';
                } else {
                    @chmod($envFile, 0600);
                    try {
                        (new Migrator($pdo, $private . '/migrations'))->run();
                        $_SESSION['done']['database'] = true;
                        install_redirect($order[$idx + 1]);
                    } catch (Throwable $e) {
                        \App\Core\Logger::error('Installer migration failed: ' . $e->getMessage());
                        $general = 'The database tables could not be created. ' . $e->getMessage();
                    }
                }
            }
        }
    }
    $field = static function (string $name, string $label, string $value, string $type = 'text', string $hint = '', string $auto = 'off') use ($errors): string {
        $e = $errors[$name] ?? '';
        return '<label for="' . $name . '">' . h($label) . '</label>'
            . '<input id="' . $name . '" name="' . $name . '" type="' . $type . '" value="' . h($value) . '" autocomplete="' . $auto . '"'
            . ($e ? ' aria-invalid="true" aria-describedby="' . $name . '-e"' : '') . '>'
            . ($hint ? '<p class="hint">' . h($hint) . '</p>' : '')
            . ($e ? '<p class="err" id="' . $name . '-e">' . h($e) . '</p>' : '');
    };
    $html = steps_nav($order, $step);
    if ($general) {
        $html .= '<div class="box-err" role="alert">' . h($general) . '</div>';
    }
    $html .= '<div class="card"><h2>Database details</h2><p class="hint">Create an empty database in your hosting panel, then enter its details. You can find them there.</p>'
        . '<form method="post" action="?step=database" novalidate>' . csrf_field()
        . $field('app_url', 'Web address of your shop', $old['app_url'], 'url', 'Starts with https://, no slash at the end.')
        . $field('db_host', 'Database host', $old['db_host'])
        . $field('db_port', 'Database port', $old['db_port'], 'text', 'Most hosts use 3306.')
        . $field('db_name', 'Database name', $old['db_name'])
        . $field('db_user', 'Database user name', $old['db_user'])
        . '<label for="db_password">Database password</label><input id="db_password" name="db_password" type="password" autocomplete="new-password">'
        . $field('timezone', 'Time zone for showing times', $old['timezone'], 'text', 'Bangladesh is Asia/Dhaka.')
        . '<label for="mode">Site mode</label><select id="mode" name="mode">'
        . '<option value="production"' . ($old['mode'] === 'production' ? ' selected' : '') . '>Live shop (recommended)</option>'
        . '<option value="development"' . ($old['mode'] === 'development' ? ' selected' : '') . '>Testing (shows more error detail)</option></select>'
        . '<button type="submit">Save and create tables</button></form></div>';
    page('Database', $html);
}

// ===================================================================
if ($step === 'finish') {
    // Everything must really be in place before we lock.
    try {
        Env::load($private . '/.env');
        $pdo = Db::connect([
            'host' => (string) Env::get('DB_HOST'), 'port' => (string) Env::get('DB_PORT'), 'name' => (string) Env::get('DB_NAME'),
            'user' => (string) Env::get('DB_USER'), 'password' => (string) Env::get('DB_PASSWORD'),
        ]);
        if ((new Migrator($pdo, $private . '/migrations'))->pending()) {
            throw new RuntimeException('Some database tables are still missing. Go back to the Database step.');
        }
    } catch (Throwable $e) {
        page('Cannot finish', '<div class="card"><div class="box-err">Setup is not complete yet: ' . h($e->getMessage()) . '</div><a class="btn" href="?step=database">Back to the database step</a></div>', 500);
    }
    if ($post) {
        if (@file_put_contents($lockFile, 'installed ' . gmdate('c') . "\n", LOCK_EX) === false) {
            page('Cannot finish', '<div class="card"><div class="box-err">Could not write the lock file in private/storage. Make that folder writable and try again.</div></div>', 500);
        }
        $_SESSION = [];
        page('Finished', '<div class="card"><div class="box-ok" role="status">Setup is finished.</div>'
            . '<p>For safety, delete the <strong>install</strong> folder from your hosting file manager now. This page will not run again.</p></div>');
    }
    page('Finish', steps_nav($order, $step) . '<div class="card"><h2>Ready to finish</h2><p>Everything is in place. Finishing locks this setup page.</p>'
        . '<form method="post" action="?step=finish">' . csrf_field() . '<button type="submit">Finish setup</button></form></div>');
}

// ===================================================================
// Extra step added by a later task (see extra-steps.php).
$s = $extraById[$step];
$ctx = null;
try {
    Env::load($private . '/.env');
    $ctx = ['private' => $private, 'pdo' => Db::connect([
        'host' => (string) Env::get('DB_HOST'), 'port' => (string) Env::get('DB_PORT'), 'name' => (string) Env::get('DB_NAME'),
        'user' => (string) Env::get('DB_USER'), 'password' => (string) Env::get('DB_PASSWORD'),
    ])];
} catch (Throwable $e) {
    page('Problem', '<div class="card"><div class="box-err">Could not read the database settings: ' . h($e->getMessage()) . '</div></div>', 500);
}
$errors = [];
$old = [];
if ($post) {
    $old = $_POST;
    unset($old['csrf']);
    $errors = ($s['handle'])($_POST, $ctx);
    if (!$errors) {
        $_SESSION['done'][$step] = true;
        install_redirect($order[$idx + 1]);
    }
}
$html = steps_nav($order, $step);
if ($errors) {
    $html .= '<div class="box-err" role="alert">Please fix the problems below.</div>';
}
$html .= '<div class="card"><h2>' . h($s['title']) . '</h2><form method="post" action="?step=' . h(rawurlencode($step)) . '" novalidate>'
    . csrf_field() . ($s['render'])($ctx, $errors, $old, 'h') . '<button type="submit">Continue</button></form></div>';
page($s['title'], $html);

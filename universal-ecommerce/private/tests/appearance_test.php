<?php
declare(strict_types=1);

// Run: php private/tests/appearance_test.php     (no web server, no MySQL: SQLite in memory)
// Task 12: style packs, fonts, overrides and contrast, theme.css, menus, announcement, social links, footer, admin API rules.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Appearance\Address;
use App\Appearance\Admin\AppearanceController;
use App\Appearance\Appearance;
use App\Appearance\Config;
use App\Appearance\Contrast;
use App\Appearance\MenuValidator;
use App\Appearance\Menus;
use App\Appearance\Packs;
use App\Appearance\Theme;
use App\Appearance\ThemeFile;
use App\Appearance\ThemeWriteException;
use App\Auth\HttpResult;
use App\Auth\Permissions;
use App\Core\App;
use App\Core\Crypto;
use App\Core\Logger;
use App\Http\Request;
use App\Services\Settings;
use App\Settings\FieldValidator;
use App\Settings\Admin\SettingsController;
use App\Settings\Registry;
use App\Settings\SettingsService;
use App\Storefront\Look;

date_default_timezone_set('UTC');
$logDir = sys_get_temp_dir() . '/appearance-test-logs-' . bin2hex(random_bytes(3));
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
function rrmdir(string $d): void
{
    foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/.[!.]*') ?: []) as $f) {
        is_dir($f) ? rrmdir($f) : @unlink($f);
    }
    @rmdir($d);
}

// ---- database: settings, admin_users, audit_log and menu_items from the REAL migration files ----
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_key TEXT NOT NULL UNIQUE, setting_value TEXT, is_secret INTEGER NOT NULL DEFAULT 0, group_name TEXT NOT NULL DEFAULT 'general', updated_by INTEGER, created_at TEXT, updated_at TEXT)");
$mig = dirname(__DIR__) . '/migrations/';
MysqlToSqlite::apply($pdo, [$mig . '0200_create_admin_users.sql', $mig . '0202_create_audit_log.sql', $mig . '1200_create_menu_items.sql']);
$settings = new Settings($pdo, new Crypto(base64_encode(random_bytes(32))));
App::useForTesting($pdo, $settings);
$pdo->exec("INSERT INTO admin_users (id, email, password_hash, role, name, is_active, must_change_password, session_version, created_at, updated_at) VALUES (1, 'o@example.com', 'x', 'owner', 'Owner', 1, 0, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

$assets = sys_get_temp_dir() . '/appearance-test-assets-' . bin2hex(random_bytes(3));
mkdir($assets, 0755, true);
$file = new ThemeFile($assets);
Appearance::useFileForTesting($file);
$svc = SettingsService::make();
$app = Appearance::make();

// ============================================================ 1. packs
echo "\n1. Style packs\n";
$loaded = Packs::load();
check('the three starter packs load (clean, warm, dark) and nothing is skipped', array_keys($loaded['packs']) === ['clean-light', 'midnight-dark', 'warm-light'] && $loaded['errors'] === [], json_encode($loaded['errors']));
check('every pack has an empty reference_note, a name and a description', array_reduce($loaded['packs'], fn($c, $p) => $c && $p['reference_note'] === '' && $p['name'] !== '' && $p['description'] !== '', true));
$dark = $loaded['packs']['midnight-dark']['tokens']['colors'];
check('the dark pack really is dark and the others light', Contrast::luminance($dark['background']) < 0.05 && Contrast::luminance($loaded['packs']['clean-light']['tokens']['colors']['background']) > 0.8 && Contrast::luminance($loaded['packs']['warm-light']['tokens']['colors']['background']) > 0.8);
check('every pack token is present and legal (11 colours, 2 fonts, 6 choices)', array_reduce($loaded['packs'], function ($c, $p) {
    $t = $p['tokens'];
    return $c && count($t['colors']) === 11 && isset(Config::fonts()[$t['heading_font']], Config::fonts()[$t['body_font']])
        && array_reduce(Config::CHOICE_TOKENS, fn($ok, $k) => $ok && isset(Config::choices($k)[$t[$k]]), true);
}, true));

$good = json_decode((string) file_get_contents(Packs::defaultDir() . '/clean-light.json'), true);
$mk = function (callable $change) use ($good): array { $d = $good; $change($d); return $d; };
$bad = [
    'not json' => '{ this is not json',
    'missing token' => json_encode($mk(function (&$d) { unset($d['tokens']['radius']); })),
    'missing colour' => json_encode($mk(function (&$d) { unset($d['tokens']['colors']['danger']); })),
    'bad hex' => json_encode($mk(function (&$d) { $d['tokens']['colors']['primary'] = 'blue'; })),
    'css in a colour' => json_encode($mk(function (&$d) { $d['tokens']['colors']['primary'] = '#fff;}body{display:none'; })),
    'font not in the list' => json_encode($mk(function (&$d) { $d['tokens']['heading_font'] = 'comic-sans'; })),
    'illegal choice' => json_encode($mk(function (&$d) { $d['tokens']['shadow'] = 'huge'; })),
    'extra key' => json_encode($mk(function (&$d) { $d['tokens']['extra'] = 'x'; })),
    'unreadable text' => json_encode($mk(function (&$d) { $d['tokens']['colors']['text'] = '#fefefe'; })),
    'id differs from file name' => json_encode($mk(function (&$d) { $d['id'] = 'something-else'; })),
    'no reference_note' => json_encode($mk(function (&$d) { unset($d['reference_note']); })),
    'too big' => json_encode($mk(function (&$d) { $d['description'] = str_repeat('x', 30000); })),
];
$dir = sys_get_temp_dir() . '/appearance-test-packs-' . bin2hex(random_bytes(3));
mkdir($dir);
$i = 0;
foreach ($bad as $label => $json) {
    file_put_contents($dir . '/' . sprintf('bad-%02d', $i++) . '.json', $json);
}
file_put_contents($dir . '/ok-pack.json', json_encode($mk(function (&$d) { $d['id'] = 'ok-pack'; $d['name'] = 'Ok pack'; })));
Packs::reset();
$mixed = Packs::load($dir);
check('a folder with 12 broken files and one good file loads only the good one', array_keys($mixed['packs']) === ['ok-pack'] && count($mixed['errors']) === 12, json_encode(array_keys($mixed['errors'])));
$logged = (string) @file_get_contents(glob($logDir . '/app-*.log')[0] ?? '');
check('every skipped file is logged with its name', substr_count($logged, 'Style pack file skipped') >= 12 && str_contains($logged, 'bad-00.json'));
check('choices from a folder with no good file still give one safe pack', (function () {
    $empty = sys_get_temp_dir() . '/appearance-test-empty-' . bin2hex(random_bytes(3));
    mkdir($empty);
    Packs::reset();
    $c = Packs::choices($empty);
    $g = Packs::get('nope', $empty);
    rmdir($empty);
    return array_keys($c) === ['clean-light'] && $g['id'] === 'clean-light';
})());
Packs::reset();
rrmdir($dir);
check('the real registry offers exactly the loaded packs', array_keys(Registry::load()->field('appearance_pack')['choices']) === ['clean-light', 'midnight-dark', 'warm-light']);

// ============================================================ 2. fonts
echo "\n2. Fonts\n";
$fontDir = dirname(__DIR__, 2) . '/public_html/assets/fonts';
$fontOk = true;
foreach (Config::fonts() as $id => $f) {
    $path = $fontDir . '/' . $f['file'];
    $fontOk = $fontOk && is_file($path) && filesize($path) > 5000 && filesize($path) < 60000 && file_get_contents($path, false, null, 0, 4) === 'wOF2'
        && is_file($fontDir . '/OFL-' . $id . '.txt') && preg_match('/^[a-z0-9-]+$/D', $id) === 1 && $f['fallback'] !== '';
}
check('every allowed font has a small woff2 file, its licence text and a fallback stack', $fontOk);
check('six families are allowed', count(Config::fonts()) === 6);
$css = ThemeFile::css(Theme::resolve($loaded['packs']['warm-light'], [])['tokens']);
check('the generated CSS never mentions another website', !preg_match('~https?:|//|@import|googleapis|gstatic~i', $css));
check('fonts are loaded from fonts/<file>.woff2 next to theme.css', substr_count($css, 'url("fonts/') === 2 && str_contains($css, 'lora-latin-var.woff2') && str_contains($css, 'source-sans-3-latin-var.woff2'));
check('font-display swap, so text shows at once', substr_count($css, 'font-display:swap') === 2);

// ============================================================ 3. contrast and Theme::resolve
echo "\n3. Contrast\n";
check('black on white is 21 to 1, a colour on itself is 1 to 1', abs(Contrast::ratio('#000000', '#ffffff') - 21.0) < 0.01 && abs(Contrast::ratio('#336699', '#336699') - 1.0) < 0.001);
check('readable text: light yellow gets black, navy gets white', Contrast::readableOn('#ffe066') === '#000000' && Contrast::readableOn('#0a1f44') === '#ffffff');
$clean = $loaded['packs']['clean-light'];
$r = Theme::resolve($clean, ['primary_color' => '#ffe066']);
check('a light primary colour gets dark button text automatically, with a notice', $r['errors'] === [] && $r['tokens']['colors']['on_primary'] === '#000000' && count($r['notices']) >= 1 && str_contains($r['notices'][0], 'black'), json_encode($r));
check('a light primary also keeps links readable (primary_text falls back to the text colour)', $r['tokens']['colors']['primary_text'] === $clean['tokens']['colors']['text']);
$r = Theme::resolve($clean, ['primary_color' => '#0a1f44']);
check('a dark primary colour keeps white text and says nothing', $r['tokens']['colors']['on_primary'] === '#ffffff' && $r['tokens']['colors']['primary_text'] === '#0a1f44' && $r['notices'] === []);
$r = Theme::resolve($clean, []);
check('no overrides: the pack\'s own values come out unchanged', $r['tokens']['colors']['primary'] === '#1d4ed8' && $r['tokens']['radius'] === 'soft' && $r['errors'] === [] && $r['notices'] === []);
$r = Theme::resolve($clean, ['accent_color' => '#fffff0']);
check('an accent colour that is unreadable on the page background is refused', isset($r['errors']['accent_color']) && str_contains($r['errors']['accent_color'], 'hard to read'));
$r = Theme::resolve($clean, ['accent_color' => '#ffffff']);
check('white accent on a white page is refused', isset($r['errors']['accent_color']));
$r = Theme::resolve($loaded['packs']['midnight-dark'], ['accent_color' => '#1a1a1a']);
check('a dark accent on the dark pack is refused too', isset($r['errors']['accent_color']));
$r = Theme::resolve($clean, ['accent_color' => '#7a1010']);
check('a readable accent is accepted', $r['errors'] === [] && $r['tokens']['colors']['accent'] === '#7a1010');
$brokenPack = $clean;
$brokenPack['tokens']['colors']['text'] = '#fafafa';
check('a pack whose body text is unreadable is refused at resolve time as well', isset(Theme::resolve($brokenPack, [])['errors']['_text']));
$r = Theme::resolve($clean, ['heading_font' => 'lora', 'body_font' => 'bitter', 'radius' => 'round', 'density' => 'airy', 'button_style' => 'pill']);
check('overrides replace font, corners, spacing and buttons', $r['tokens']['heading_font'] === 'lora' && $r['tokens']['body_font'] === 'bitter' && $r['tokens']['radius'] === 'round' && $r['tokens']['density'] === 'airy' && $r['tokens']['button_style'] === 'pill' && $r['tokens']['card_style'] === 'bordered');
check('an empty override means the pack\'s value', Theme::resolve($clean, ['heading_font' => '', 'primary_color' => ''])['tokens']['heading_font'] === 'dm-sans');
check('unknown font, unknown choice and a made-up override key are refused', isset(Theme::resolve($clean, ['heading_font' => 'comic'])['errors']['heading_font']) && isset(Theme::resolve($clean, ['radius' => 'huge'])['errors']['radius']) && isset(Theme::resolve($clean, ['colour' => 'red'])['errors']['colour']));

// ============================================================ 4. hostile values
echo "\n4. Hostile values\n";
$colorField = $svc->registry()->field('appearance_primary_color');
$fontField = $svc->registry()->field('appearance_heading_font');
$hostileColors = ['red;}body{display:none', '#fff;}', '#ffffff;}', 'url(http://evil.test/x.png)', 'expression(alert(1))', '#12345', '#1234567', '#GGGGGG', "#fff\0fff", 'rgb(1,2,3)', '</style><script>alert(1)</script>', str_repeat('a', 10 * 1024 * 1024), ['#ffffff'], 12, true, '#ffffff ; color: red'];
$allRefused = true;
foreach ($hostileColors as $h) {
    [, $e] = FieldValidator::check($colorField, $h);
    $allRefused = $allRefused && $e !== [];
}
check('hostile colour values are all refused (CSS, url(), too long, 10 MB, arrays, numbers)', $allRefused);
$hostileFonts = ['Inter;}', '"; } body { background: url(//x) } "', 'dm-sans;}', '../../etc/passwd', 'DM Sans', 'dm-sans ', "dm-sans\n", str_repeat('x', 10 * 1024 * 1024), ['dm-sans'], 'url(x)'];
$allRefused = true;
foreach ($hostileFonts as $h) {
    [, $e] = FieldValidator::check($fontField, $h);
    $allRefused = $allRefused && $e !== [];
}
check('hostile font names are all refused (only an id from the list passes)', $allRefused);
[$v, $e] = FieldValidator::check($colorField, '  #AABBCC ');
check('a good colour is trimmed and stored in lower case; empty is allowed', $e === [] && $v === '#aabbcc' && FieldValidator::check($colorField, '')[1] === []);
foreach (['appearance_radius', 'appearance_density', 'appearance_button_style'] as $k) {
    $f = $svc->registry()->field($k);
    $allRefused = FieldValidator::check($f, 'x;}')[1] !== [] && FieldValidator::check($f, '')[1] === [];
    check("$k: junk is refused, empty means the pack's value", $allRefused);
}
$p = $app->preview('clean-light', ['appearance_primary_color' => 'red;}body{display:none']);
check('preview refuses a hostile colour and says which field', $p['ok'] === false && isset($p['errors']['appearance_primary_color']));
$p = $app->preview('clean-light', ['appearance_primary_color' => '#ffe066', 'appearance_heading_font' => 'lora']);
check('preview returns tokens, variables and the notice, and saves nothing', $p['ok'] === true && $p['data']['tokens']['colors']['on_primary'] === '#000000' && $p['data']['vars']['--color-primary'] === '#ffe066' && count($p['data']['notices']) >= 1 && $svc->raw('appearance_primary_color') === '' && !$file->exists());
check('preview refuses an unknown pack and an unknown override key', $app->preview('nope', [])['ok'] === false && $app->preview('clean-light', ['appearance_x' => 'y'])['ok'] === false && $app->preview('clean-light', 'x')['ok'] === false);

// Save hostile values through the real save path, then look at the file.
$beforeFile = $file->contents();
[$clean1, , $err] = $svc->validateGroup('appearance', ['appearance_primary_color' => '#fff;}body{display:none', 'appearance_heading_font' => 'x;}'], null);
check('the settings validation refuses the hostile values before anything is written', isset($err['appearance_primary_color']) && isset($err['appearance_heading_font']) && $clean1 === []);
[$clean2, , $err2] = $svc->validateGroup('appearance', ['appearance_pack' => 'warm-light', 'appearance_primary_color' => '#1B5E20', 'appearance_accent_color' => '#7A1010', 'appearance_heading_font' => 'bitter', 'appearance_radius' => 'sharp'], null);
check('good values pass validation', $err2 === [] && $clean2['appearance_primary_color'] === '#1b5e20');
$res = $app->save($clean2, 1);
check('a good save succeeds and writes theme.css', $res['ok'] === true && $file->exists() && $res['version'] === ThemeFile::version((string) $file->contents()));
$written = (string) $file->contents();
$lines = explode("\n", rtrim($written, "\n"));
$expected = true;
foreach ($lines as $ln) {
    $ok = $ln === ''
        || str_starts_with($ln, '/* Generated by the shop')
        || preg_match('/^@font-face\{font-family:"[A-Za-z0-9 ]+";font-style:normal;font-weight:400 700;font-display:swap;src:url\("fonts\/[a-z0-9-]+\.woff2"\) format\("woff2"\);\}$/D', $ln) === 1
        || $ln === ':root{' || $ln === '}'
        || preg_match('/^  --(color|font|radius|button|space|shadow)-[a-z-]+: [^;{}<>\\\\]+;$/D', $ln) === 1;
    $expected = $expected && $ok;
}
check('theme.css holds only the expected lines: a comment, font-face rules and custom properties', $expected);
check('none of the hostile text is in the file', !str_contains($written, 'display:none') && !str_contains($written, 'x;}') && !str_contains($written, '<') && substr_count($written, 'url(') === substr_count($written, '@font-face'));
check('the owner\'s colours and fonts are in it', str_contains($written, '--color-primary: #1b5e20;') && str_contains($written, '--color-accent: #7a1010;') && str_contains($written, 'font-family:"Bitter"') && str_contains($written, '--radius-md: 2px;'));
check('the pack\'s other colours came from the warm pack', str_contains($written, '--color-background: #fffaf3;'));

// ============================================================ 5. atomic write and version
echo "\n5. theme.css write\n";
$v1 = ThemeFile::version((string) $file->contents());
$again = $app->save($clean2, 1);
check('saving the same look again leaves the file and its version unchanged', $again['ok'] && $again['version'] === $v1 && $file->contents() === $written);
[$clean3] = $svc->validateGroup('appearance', ['appearance_primary_color' => '#0d47a1'], null);
$third = $app->save($clean3, 1);
check('a different look gives a different version', $third['ok'] && $third['version'] !== $v1 && str_contains((string) $file->contents(), '#0d47a1'));
$good3 = (string) $file->contents();
$failing = new ThemeFile($assets, fn(string $a, string $b): bool => false);
Appearance::useFileForTesting($failing);
$app2 = Appearance::make();
[$clean4] = $svc->validateGroup('appearance', ['appearance_primary_color' => '#880e4f'], null);
$threw = false;
try {
    $app2->save($clean4, 1);
} catch (ThemeWriteException $e) {
    $threw = true;
}
check('a failed write throws a clear error', $threw);
check('the old theme.css is untouched', $file->contents() === $good3);
check('no half-written temporary file is left behind', glob($assets . '/*.tmp') === []);
check('the setting was rolled back too (still the old colour)', $svc->raw('appearance_primary_color') === '#0d47a1');
$noDir = new ThemeFile($assets . '/missing/deeper');
$threw = false;
try {
    $noDir->write($app->current()['tokens']);
    $threw = false; // mkdir (recursive) may succeed on a writable temp folder; then the file exists
} catch (ThemeWriteException $e) {
    $threw = true;
}
check('a missing folder is created, or a clear error is thrown', $threw || is_file($assets . '/missing/deeper/theme.css'));
Appearance::useFileForTesting($file);
$app = Appearance::make();
check('reset to the pack\'s look: empty overrides write the pack\'s own colours', (function () use ($svc, $app, $file): bool {
    [$c] = $svc->validateGroup('appearance', ['appearance_primary_color' => '', 'appearance_accent_color' => '', 'appearance_heading_font' => '', 'appearance_radius' => ''], null);
    $r = $app->save($c, 1);
    return $r['ok'] && str_contains((string) $file->contents(), '--color-primary: #9a3412;') && str_contains((string) $file->contents(), '--radius-md: 16px;');
})());

// ============================================================ 6. storefront function
echo "\n6. Storefront read\n";
$sf = $app->storefront();
check('storefront(): tokens, theme address with version, preload list, variant flags', isset($sf['tokens']['colors']['primary']) && preg_match('~^/assets/theme\.css\?v=[0-9a-f]{10}$~D', $sf['css_url']) === 1 && $sf['version'] === ThemeFile::version((string) $file->contents()) && $sf['file_ready'] === true);
check('preload: only our own font files, as font/woff2', count($sf['preload']) === 2 && array_reduce($sf['preload'], fn($c, $p) => $c && str_starts_with($p['href'], '/assets/fonts/') && $p['type'] === 'font/woff2' && $p['as'] === 'font', true));
check('variant flags: header, card and button style', $sf['variants'] === ['header_style' => 'centered', 'card_style' => 'raised', 'button_style' => 'pill']);
@unlink($file->path());
$sf2 = $app->storefront();
check('a missing theme.css is written again on the next read', $file->exists() && $sf2['file_ready'] === true && $sf2['version'] === $sf['version']);
$stale = new ThemeFile($assets . '/ro');
mkdir($assets . '/ro');
file_put_contents($assets . '/ro/theme.css', 'old');
chmod($assets . '/ro', 0555);
$running_as_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
if (!$running_as_root) {
    Appearance::useFileForTesting($stale);
    $sf3 = Appearance::make()->storefront();
    check('a folder that cannot be written does not crash the storefront read, and file_ready says false', $sf3['file_ready'] === false && isset($sf3['css_url']));
    Appearance::useFileForTesting($file);
} else {
    echo "SKIP read-only folder test: running as root\n";
}
chmod($assets . '/ro', 0755);
$pdo->exec("UPDATE settings SET setting_value = 'deleted-pack' WHERE setting_key = 'appearance_pack'");
$sf4 = Appearance::make()->storefront();
check('a saved pack that no longer exists falls back to a loaded pack instead of breaking', isset($sf4['tokens']['colors']['background']));
$pdo->exec("UPDATE settings SET setting_value = 'warm-light' WHERE setting_key = 'appearance_pack'");

// ============================================================ 7. menus
echo "\n7. Menus\n";
$item = fn(array $o = []): array => $o + ['label' => 'Shop', 'type' => 'link', 'target' => '/shop', 'visible' => true, 'new_tab' => false];
[$c, $e] = MenuValidator::check('header', [$item(), $item(['label' => 'Home', 'type' => 'home', 'target' => '']), $item(['label' => 'Clothes', 'type' => 'category', 'target' => '7', 'children' => [$item(['label' => 'Shirts', 'type' => 'category', 'target' => '8'])]]), $item(['label' => 'About', 'type' => 'page', 'target' => 'about-us'])]);
check('a good header menu passes with one level of sub-items', $e === [] && count($c) === 4 && $c[2]['children'][0]['label'] === 'Shirts');
$linkTests = ['javascript:alert(1)' => false, 'JavaScript:alert(1)' => false, 'data:text/html,<script>alert(1)</script>' => false, 'http://example.com' => false, '//evil.test/x' => false, 'ftp://example.com' => false, 'https://example.com/a b' => false, 'https://user:pw@example.com' => false, 'https://example.com:8080/x' => false, 'https:///nohost' => false, "/path\nHeader: x" => false, '/a\\b' => false, '/shop?x="><script>' => false, 'mailto:a@b.co' => false, 'tel:+8801700000000' => false, '' => false, 'shop' => false, str_repeat('/a', 200) => false,
    '/' => true, '/shop' => true, '/category/shirts?sort=price&page=2#top' => true, 'https://example.com' => true, 'https://www.example.com/a/b?c=d' => true, 'HTTPS://EXAMPLE.COM/x' => true, 'https://example.com:443/x' => true];
$linkOk = true;
$bad = '';
foreach ($linkTests as $addr => $should) {
    $got = Address::check($addr) === null;
    if ($got !== $should) { $linkOk = false; $bad .= ' [' . substr(str_replace("\n", '\n', (string) $addr), 0, 30) . ']'; }
    $ei = MenuValidator::check('footer_1', [$item(['target' => $addr])])[1] === [];
    if ($ei !== $should) { $linkOk = false; $bad .= ' (menu ' . substr((string) $addr, 0, 20) . ')'; }
}
check('menu addresses: javascript:, data:, http:, // and junk refused; / and https:// pass', $linkOk, $bad);
$tests = [
    'label empty' => [$item(['label' => ''])], 'label 41 chars' => [$item(['label' => str_repeat('a', 41)])], 'label with <' => [$item(['label' => 'a<b'])],
    'unknown type' => [$item(['type' => 'script'])], 'category id not a number' => [$item(['type' => 'category', 'target' => 'abc'])], 'category id zero' => [$item(['type' => 'category', 'target' => '0'])],
    'page slug with space' => [$item(['type' => 'page', 'target' => 'a b'])], 'visible not a flag' => [$item(['visible' => 'maybe'])], 'item is a list' => [['a', 'b']],
];
$allRefused = true;
foreach ($tests as $label => $items) {
    $allRefused = $allRefused && MenuValidator::check('header', $items)[1] !== [];
}
check('bad labels, types, targets and flags are refused', $allRefused);
check('13 top-level items are refused; 12 pass', MenuValidator::check('header', array_fill(0, 13, $item()))[1] !== [] && MenuValidator::check('header', array_fill(0, 12, $item()))[1] === []);
check('sub-items are refused in the footer, and below a sub-item', MenuValidator::check('footer_1', [$item(['children' => [$item()]])])[1] !== [] && MenuValidator::check('header', [$item(['children' => [$item(['children' => [$item()]])]])])[1] !== []);
[, $e] = MenuValidator::check('header', [$item(), $item(['label' => '']), $item(['target' => 'javascript:1'])]);
check('errors name the item and the field', isset($e['items.1.label']) && isset($e['items.2.target']) && !isset($e['items.0.label']), json_encode(array_keys($e)));
check('an unknown location is refused', MenuValidator::check('sidebar', [])[1] !== []);
check('labels are trimmed and spaces collapsed', MenuValidator::check('header', [$item(['label' => "  New   arrivals \n"])])[0][0]['label'] === 'New arrivals');

$menus = Menus::make();
[$c] = MenuValidator::check('header', [
    $item(['label' => 'Home', 'type' => 'home', 'target' => '']),
    $item(['label' => 'Clothes', 'type' => 'category', 'target' => '7', 'children' => [$item(['label' => 'Shirts', 'type' => 'category', 'target' => '8']), $item(['label' => 'Hidden child', 'visible' => false])]]),
    $item(['label' => 'Secret', 'visible' => false, 'children' => [$item(['label' => 'Under secret'])]]),
    $item(['label' => 'About', 'type' => 'page', 'target' => 'about-us', 'new_tab' => true]),
]);
$menus->save('header', $c);
$tree = $menus->tree('header', true);
check('saved in order; hidden items and the sub-items of a hidden item are not in the public tree', array_column($tree, 'label') === ['Home', 'Clothes', 'About'] && array_column($tree[1]['children'], 'label') === ['Shirts']);
check('the admin tree has everything, hidden ones included', count($menus->tree('header', false)) === 4 && count($menus->tree('header', false)[1]['children']) === 2);
check('a category that does not exist and a page are flagged unresolved but kept', $tree[1]['unresolved'] === true && $tree[2]['unresolved'] === true && $tree[0]['unresolved'] === false && $tree[0]['href'] === '/');
$pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, parent_id INTEGER, is_visible INTEGER NOT NULL DEFAULT 1)");
$pdo->exec("INSERT INTO categories (id, name) VALUES (7, 'Clothes')");
Menus::setPageResolver(fn(string $slug): bool => $slug === 'about-us');
$tree = $menus->tree('header', true);
check('once the category and the page exist they resolve; the other category stays unresolved', $tree[1]['unresolved'] === false && $tree[1]['children'][0]['unresolved'] === true && $tree[2]['unresolved'] === false && $tree[2]['new_tab'] === true);
Menus::setPageResolver(null);
check('the target pickers list the categories and no pages yet', $menus->targets()['categories'] === [['id' => 7, 'name' => 'Clothes']] && $menus->targets()['pages'] === []);
[$c2] = MenuValidator::check('header', [$item(['label' => 'Only one'])]);
$menus->save('header', $c2);
check('saving again replaces the whole location', count($menus->tree('header', false)) === 1 && (int) $pdo->query("SELECT COUNT(*) FROM menu_items WHERE location = 'header'")->fetchColumn() === 1);
$menus->save('footer_1', [$item(['label' => 'Delivery', 'target' => '/delivery'])]);
check('locations are separate', count($menus->tree('footer_1', true)) === 1 && count($menus->tree('footer_2', true)) === 0 && count($menus->tree('header', true)) === 1);
$before = $pdo->query('SELECT label FROM menu_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$failed = false;
try {
    $menus->save('footer_2', [$item(['label' => 'Ok']), ['label' => null, 'type' => 'link', 'target' => '/x', 'visible' => true, 'new_tab' => false, 'children' => []]]);
} catch (Throwable $e) {
    $failed = true;
}
check('a save that fails half way leaves nothing behind (one transaction)', $failed && $pdo->query('SELECT label FROM menu_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === $before);

// ============================================================ 8. announcement, social links, footer
echo "\n8. Announcement, social links, footer\n";
$val = fn(array $v): array => $svc->validateGroup('appearance', $v, null);
check('social links: only the platform\'s own host, https only', $val(['social_facebook' => 'https://www.facebook.com/shop'])[2] === [] && $val(['social_instagram' => 'https://instagram.com/shop'])[2] === [] && $val(['social_youtube' => 'https://youtu.be/abc'])[2] === [] && $val(['social_tiktok' => 'https://www.tiktok.com/@shop'])[2] === []);
$wrong = ['social_facebook' => 'https://www.instagram.com/shop', 'social_instagram' => 'https://facebook.com/shop', 'social_youtube' => 'https://youtube.com.evil.test/x', 'social_tiktok' => 'http://tiktok.com/@shop'];
$allRefused = true;
foreach ($wrong as $k => $v) { $allRefused = $allRefused && isset($val([$k => $v])[2][$k]); }
foreach (['javascript:alert(1)', 'https://evilfacebook.com/x', 'https://facebook.com@evil.test/x', 'https://facebook.com:8080/x', '//facebook.com/x'] as $v) { $allRefused = $allRefused && isset($val(['social_facebook' => $v])[2]['social_facebook']); }
check('a wrong host, a look-alike host, http:, javascript: and user info are refused', $allRefused);
check('announcement link: relative or https only', $val(['announcement_link' => '/category/sale'])[2] === [] && $val(['announcement_link' => 'https://example.com/x'])[2] === [] && isset($val(['announcement_link' => 'javascript:alert(1)'])[2]['announcement_link']) && isset($val(['announcement_link' => 'http://example.com'])[2]['announcement_link']));
check('announcement text up to 160 characters, no markup', $val(['announcement_text' => str_repeat('a', 160)])[2] === [] && isset($val(['announcement_text' => str_repeat('a', 161)])[2]['announcement_text']) && isset($val(['announcement_text' => '<b>Sale</b>'])[2]['announcement_text']));
check('footer text: about up to 300 characters, plain text; copyright plain text', $val(['footer_about' => str_repeat('a', 300)])[2] === [] && isset($val(['footer_about' => str_repeat('a', 301)])[2]['footer_about']) && isset($val(['footer_about' => 'Hello <script>alert(1)</script>'])[2]['footer_about']) && isset($val(['footer_copyright' => '<i>(c)</i>'])[2]['footer_copyright']));
[$c] = $val(['announcement_enabled' => true, 'announcement_text' => 'Free delivery this week', 'announcement_link' => '/sale', 'social_facebook' => 'https://www.facebook.com/shop', 'footer_about' => 'We sell things.', 'footer_copyright' => '© 2026 Shop']);
check('saving them works and does not need the look to change', $app->save($c, 1)['ok'] === true);
$pub = $app->publicData();
check('public read: announcement, social links (filled ones only), footer text, menus for three locations', $pub['announcement'] === ['enabled' => true, 'text' => 'Free delivery this week', 'link' => '/sale'] && $pub['social'] === ['facebook' => 'https://www.facebook.com/shop'] && $pub['footer']['about'] === 'We sell things.' && $pub['footer']['copyright'] === '© 2026 Shop' && array_keys($pub['menus']) === ['header', 'footer_1', 'footer_2']);
[$c] = $val(['announcement_enabled' => false]);
$app->save($c, 1);
check('with the bar switched off the public read gives no text and no link', $app->publicData()['announcement'] === ['enabled' => false, 'text' => '', 'link' => '']);
check('the settings service shows the bar text publicly only while the bar is on', !isset($svc->publicSettings()['announcement_text']) && isset($svc->publicSettings()['footer_about']));
$pdo->exec('DROP TABLE menu_items');
check('a menu table problem gives empty menus, never an error, on the public read', $app->publicData()['menus'] === ['header' => [], 'footer_1' => [], 'footer_2' => []]);
MysqlToSqlite::apply($pdo, [$mig . '1200_create_menu_items.sql']);

// ============================================================ 9. admin API: permission, login, CSRF, audit
echo "\n9. Admin API\n";
$owner = ['user' => ['id' => 1, 'role' => 'owner'], 'permissions' => Permissions::all(), 'csrf' => 'x'];
$staff = ['user' => ['id' => 2, 'role' => 'staff'], 'permissions' => Permissions::forRole('staff'), 'csrf' => 'x'];
check('appearance.manage is a known permission, held by the owner and never by staff', Permissions::isKnown('appearance.manage') && Permissions::roleHas('owner', 'appearance.manage') && !Permissions::roleHas('staff', 'appearance.manage') && in_array('appearance.manage', Permissions::neverForStaff(), true));
$router = new \App\Http\Router();
(require dirname(__DIR__) . '/app/routes/admin_appearance.php')($router);
$mine = array_values(array_filter(\App\Auth\Guard::registry(), fn($r) => str_contains($r['pattern'], '/admin/appearance')));
check('seven appearance routes, all through Guard with appearance.manage, all needing login', count($mine) === 7 && array_reduce($mine, fn($c, $r) => $c && $r['permission'] === 'appearance.manage' && $r['public'] === false, true));
check('every unsafe appearance route needs the CSRF header', array_reduce($mine, fn($c, $r) => $c && (!in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) || $r['csrf'] === true), true));
$routes = [['GET', '/admin/appearance'], ['POST', '/admin/appearance/preview'], ['GET', '/admin/appearance/storefront'], ['POST', '/admin/appearance/storefront/preview'], ['PUT', '/admin/appearance/storefront'], ['GET', '/admin/appearance/menus/header'], ['PUT', '/admin/appearance/menus/header']];
$all401 = true;
foreach ($routes as [$m, $path]) {
    $resp = $router->dispatch(new Request($m, $path));
    $all401 = $all401 && $resp->status === 401;
}
check('no login: 401 on every appearance route', $all401);
check('Guard.requirePermission: a staff account gets 403 for appearance.manage', call(fn() => \App\Auth\Guard::requirePermission($staff, 'appearance.manage'))[0] === 403 && call(fn() => \App\Auth\Guard::requirePermission($owner, 'appearance.manage'))[0] === 0);
foreach (['GET', 'PUT'] as $m) {
    [$st] = call(fn() => $m === 'GET' ? SettingsController::show(['group' => 'appearance'], $staff) : SettingsController::update(['group' => 'appearance'], $staff));
    check("settings group appearance: staff gets 403 on $m", $st === 403);
}
[$st, $p] = call(fn() => SettingsController::index([], $owner));
check('the owner sees the appearance group in the settings list', $st === 200 && in_array('appearance', array_column($p['data']['groups'], 'key'), true));
[$st, $p] = call(fn() => SettingsController::index([], $staff));
check('staff sees no groups at all', $st === 200 && $p['data']['groups'] === []);
[$st, $p] = call(fn() => AppearanceController::overview([], $owner));
check('overview: packs with swatches, fonts, options, current look and theme status', $st === 200 && count($p['data']['packs']) === 3 && count($p['data']['packs'][0]['swatches']) === 5 && count($p['data']['fonts']) === 6 && isset($p['data']['options']['radius'], $p['data']['current']['vars'], $p['data']['theme']['version']));
[$st, $p] = call(fn() => AppearanceController::menusShow(['location' => 'header'], $owner));
check('menus show: items, targets, types, limits', $st === 200 && isset($p['data']['items'], $p['data']['targets'], $p['data']['types']) && $p['data']['limits']['top'] === 12 && $p['data']['limits']['sub_items'] === true);
[$st] = call(fn() => AppearanceController::menusShow(['location' => 'nope'], $owner));
check('an unknown menu location is 404', $st === 404);

// Controller calls need a JSON body: Http::body() reads php://input, so drive the save through the service the same way the controller does.
$pdo->exec('DELETE FROM audit_log');
[$c] = $val(['appearance_pack' => 'midnight-dark', 'appearance_primary_color' => '#112233', 'footer_copyright' => 'x']);
[$st, $p] = call(fn() => AppearanceController::saveSettings($svc, $c, $owner));
check('saveSettings: 200; a dark primary on the dark pack switches the button text to white and the answer says so', $st === 200 && count($p['data']['notices']) >= 1 && isset($p['data']['appearance']['current']) && in_array('appearance_pack', $p['data']['changed'], true) && str_contains((string) $file->contents(), '--color-on-primary: #ffffff;'), json_encode($p));
$audit = $pdo->query('SELECT action, detail FROM audit_log ORDER BY id')->fetchAll();
$actions = array_column($audit, 'action');
check('audit: a pack change, an override change and the other settings are each logged', in_array('appearance_pack_changed', $actions, true) && in_array('appearance_overrides_changed', $actions, true) && in_array('settings_changed', $actions, true));
$details = implode(' | ', array_column($audit, 'detail'));
check('audit details hold pack ids and setting keys, never the typed colour', str_contains($details, 'warm-light -> midnight-dark') && str_contains($details, 'appearance_primary_color') && !str_contains($details, '#112233'), $details);
// the shop is on the dark pack at this point, so an ivory accent is readable (accepted) and a navy accent is not (refused)
[$st] = call(fn() => AppearanceController::saveSettings($svc, ['appearance_accent_color' => '#112233'], $owner));
check('saveSettings refuses an unreadable accent colour with 422 and saves nothing', $st === 422 && $svc->raw('appearance_accent_color') === '');
[$st] = call(fn() => AppearanceController::saveSettings($svc, ['appearance_accent_color' => "#fffff0\n"], $owner));
// the save path may either refuse the value or store it clean; it must never store the line break
check('a colour with a stray line break is refused or stored clean, never stored with the break', ($st === 422 && $svc->raw('appearance_accent_color') === '') || ($st === 200 && $svc->raw('appearance_accent_color') === '#fffff0'));
Appearance::useFileForTesting(new ThemeFile($assets, fn(string $a, string $b): bool => false));
[$st, $p] = call(fn() => AppearanceController::saveSettings($svc, ['appearance_primary_color' => '#445566'], $owner));
check('saveSettings: a failed file write answers 500 theme_write_failed and saves nothing', $st === 500 && ($p['error']['code'] ?? '') === 'theme_write_failed' && $svc->raw('appearance_primary_color') === '#112233');
Appearance::useFileForTesting($file);

// ============================================================ 10. the settings list in the real registry
echo "\n10. Registry\n";
$real = Registry::load();
$keys = ['appearance_pack', 'appearance_primary_color', 'appearance_accent_color', 'appearance_heading_font', 'appearance_body_font', 'appearance_radius', 'appearance_density', 'appearance_button_style', 'announcement_enabled', 'announcement_text', 'announcement_link', 'social_facebook', 'social_instagram', 'social_youtube', 'social_tiktok', 'footer_about', 'footer_copyright'];
check('all 17 appearance keys exist in group appearance, and the group needs appearance.manage', array_reduce($keys, fn($c, $k) => $c && ($real->field($k)['group'] ?? '') === 'appearance', true) && $real->group('appearance')['permission'] === 'appearance.manage');
check('no appearance field is a secret', array_reduce($keys, fn($c, $k) => $c && !$real->field($k)['secret'], true));
check('every appearance field is public-readable by the registry rules (no secrets), and the bar text only while the bar is on', array_reduce($keys, fn($c, $k) => $c && $real->field($k)['public'], true) && ($real->field('announcement_text')['public_when'] ?? '') === 'announcement_enabled' && ($real->field('announcement_link')['public_when'] ?? '') === 'announcement_enabled');

// ============================================================ 11. storefront look (the 11-axis look)
echo "\n11. Storefront look\n";
$lookKeys = ['storefront_axes', 'storefront_colors'];
check('the two look settings are json in group appearance, server-side only and not secret', array_reduce($lookKeys, fn($c, $k) => $c && ($real->field($k)['type'] ?? '') === 'json' && ($real->field($k)['group'] ?? '') === 'appearance' && !$real->field($k)['public'] && !$real->field($k)['secret'], true));
[$stored, $jsonErrors] = FieldValidator::check($real->field('storefront_axes'), ['palette' => 'ocean']);
check('a json setting accepts an object and stores JSON text', $jsonErrors === [] && $stored === '{"palette":"ocean"}');
check('a json setting refuses text that is not JSON', FieldValidator::check($real->field('storefront_axes'), 'nope')[1] !== []);
check('a json setting refuses more than 4096 characters', FieldValidator::check($real->field('storefront_axes'), '"' . str_repeat('a', 5000) . '"')[1] !== []);

[$st, $p] = call(fn() => AppearanceController::storefrontShow([], $owner));
check('storefront show: 15 axes, 17 palettes with swatches, 12 colour boxes, 12 presets and the current look', $st === 200
    && count($p['data']['axes']) === 15 && count($p['data']['palettes']) === 17 && count($p['data']['tokens']) === 12
    && count($p['data']['presets']) === 12 && isset($p['data']['current']['axes'], $p['data']['current']['tokens'], $p['data']['current']['contrast']['fails'], $p['data']['theme']['file_ready']));
check('every axis carries its label, help and options, so the admin never hardcodes the list', array_reduce($p['data']['axes'], fn($c, $a) => $c && $a['label'] !== '' && $a['help'] !== '' && count($a['options']) >= 2, true) && count($p['data']['palettes'][0]['swatches']) === 4);
$storefrontRoutes = array_values(array_filter($mine, fn($r) => str_contains($r['pattern'], '/storefront')));
check('the three storefront routes ask Guard for appearance.manage', count($storefrontRoutes) === 3 && array_reduce($storefrontRoutes, fn($c, $r) => $c && $r['permission'] === 'appearance.manage', true));

$lookFile = sys_get_temp_dir() . '/appearance-test-look-' . bin2hex(random_bytes(3)) . '.json';
Look::useFileForTesting(null);
Look::useStorePathForTesting($lookFile);
$defaults = Look::defaults();
$res = Look::save(['palette' => 'ocean'] + $defaults, ['primary' => '#123456'], 1);
check('saving the look writes the two settings (and the JSON copy)', $res['ok'] && $svc->raw('storefront_axes') !== '' && str_contains($svc->raw('storefront_colors'), '#123456') && is_file($lookFile));
check('the saved look is read back from the settings', Look::current()['axes']['palette'] === 'ocean' && Look::current()['tokens']['primary'] === '#123456');
$svc->apply('appearance', ['storefront_axes' => (string) json_encode(['palette' => 'graphite'] + $defaults)], [], 1);
Look::useFileForTesting(null);
check('the settings table is the source once it has a look', Look::current()['axes']['palette'] === 'graphite');
$badLook = Look::save(['palette' => 'nope'] + $defaults, [], 1);
check('a refused look changes nothing', !$badLook['ok'] && Look::current()['axes']['palette'] === 'graphite');
$low = Look::contrastWarnings(Look::tokens($defaults, ['ink' => '#fefefe']));
check('low contrast is reported as a warning, never refused', $low !== [] && isset($low[0]['name'], $low[0]['ratio']));
check('the readable minimum comes from the catalogue', Look::minContrast() === 4.5);
@unlink($lookFile);
Look::useStorePathForTesting(null);

// clear the test look again, so the real shop starts from its defaults (and any old look file)
$svc->apply('appearance', ['storefront_axes' => '', 'storefront_colors' => ''], [], 1);

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
rrmdir($assets);
exit($fails === 0 ? 0 : 1);

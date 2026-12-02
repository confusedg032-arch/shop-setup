<?php
declare(strict_types=1);

// Run: php private/tests/auth_unit_test.php   (no database, no web server needed)
// Covers: permission map, staff 403 matrix over every registered route, password rules,
// CSRF compare, lockout rule.
require dirname(__DIR__) . '/app/bootstrap.php';          // task 01 class loader and constants
require dirname(__DIR__) . '/app/Auth/bootstrap.php';

use App\Auth\{Guard, Passwords, Permissions, Session, Throttle};

$fails = 0;
function check(string $name, bool $ok): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    $fails += $ok ? 0 : 1;
}

// Register the real route files on a real task 01 router.
$router = new \App\Http\Router();
foreach (glob(dirname(__DIR__) . '/app/routes/*.php') as $file) {
    $register = require $file;
    if (is_callable($register)) {
        $register($router);
    }
}

// 1. Permission map
check('12 permission names', count(Permissions::all()) === 12);
check('owner has every permission', Permissions::forRole('owner') === Permissions::all());
$staff = ['dashboard.view', 'products.manage', 'orders.manage', 'coupons.manage', 'customers.view'];
check('staff has exactly the five allowed permissions', Permissions::forRole('staff') === $staff);
check('unknown role has nothing', Permissions::forRole('guest') === []);
$threw = false;
try { Permissions::roleHas('owner', 'typo.name'); } catch (\LogicException $e) { $threw = true; }
check('unknown permission name throws', $threw);

// 2. Staff 403 matrix over every route registered through Guard
$reg = Guard::registry();
check('routes were registered', count($reg) >= 8);
foreach ($reg as $r) {
    $label = $r['method'] . ' ' . $r['pattern'];
    $isAdmin = str_starts_with($r['pattern'], '/api/v1/admin/');
    if ($isAdmin) {
        check("$label requires login", $r['public'] === false);
    }
    if ($r['public'] === false && in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        check("$label requires CSRF", $r['csrf'] === true);
    }
    if ($r['permission'] !== null && in_array($r['permission'], Permissions::neverForStaff(), true)) {
        check("$label denies staff (403)", Guard::roleAllowed('staff', $r['permission']) === false);
        check("$label allows owner", Guard::roleAllowed('owner', $r['permission']) === true);
    }
    if (str_starts_with($r['pattern'], '/api/v1/admin/users')) {
        check("$label needs users.manage", $r['permission'] === 'users.manage');
    }
}
foreach (Permissions::neverForStaff() as $p) {
    check("staff lacks $p", !Permissions::roleHas('staff', $p));
}
$login = array_values(array_filter($reg, fn ($r) => $r['pattern'] === '/api/v1/auth/login'))[0] ?? null;
check('login is public and has no CSRF', $login !== null && $login['public'] === true && $login['csrf'] === false);

// 3. Passwords
check('common list has 100 entries', Passwords::commonCount() === 100);
check('short password rejected', Passwords::validate('abc12345', 'a@b.co') !== null);
check('common password rejected', Passwords::validate('Password123', 'a@b.co') !== null || Passwords::validate('password123', 'a@b.co') !== null);
check('password equal to email rejected', Passwords::validate('owner@example.com', 'OWNER@example.com') !== null);
check('long password rejected', Passwords::validate(str_repeat('a', 80), 'a@b.co') !== null);
check('good password accepted', Passwords::validate('tr1cky-Horse-staple', 'a@b.co') === null);
$h = Passwords::hash('tr1cky-Horse-staple');
check('hash verifies and is not the password', Passwords::verify('tr1cky-Horse-staple', $h) && $h !== 'tr1cky-Horse-staple' && !Passwords::verify('wrong', $h));
check('fresh hash needs no rehash', Passwords::needsRehash($h) === false);
check('old bcrypt hash is flagged for rehash when argon2id is the setting',
    !defined('PASSWORD_ARGON2ID') || Passwords::needsRehash(password_hash('x', PASSWORD_BCRYPT)) === true);

// 4. CSRF compare
check('csrf equal tokens match', Session::tokensMatch('abc', 'abc'));
check('csrf different tokens fail', !Session::tokensMatch('abc', 'abd'));
check('csrf missing token fails', !Session::tokensMatch('abc', null) && !Session::tokensMatch('abc', ''));
check('csrf empty session token fails', !Session::tokensMatch('', ''));

// 5. Lockout rule
$now = 1_000_000;
check('4 failures: not locked', Throttle::lockRemaining([$now, $now - 10, $now - 20, $now - 30], 5, $now) === 0);
check('5 failures in 15 min: locked', Throttle::lockRemaining([$now, $now - 60, $now - 120, $now - 180, $now - 240], 5, $now) === 900);
check('lock counts down', Throttle::lockRemaining([$now - 300, $now - 360, $now - 420, $now - 480, $now - 540], 5, $now) === 600);
check('5 failures spread over 16 min: not locked', Throttle::lockRemaining([$now, $now - 200, $now - 400, $now - 800, $now - 960 - 1], 5, $now) === 0);
check('lock ends after 15 min', Throttle::lockRemaining([$now - 901, $now - 902, $now - 903, $now - 904, $now - 905], 5, $now) === 0);
check('lock message says minutes', str_contains(Throttle::message(601), '11 minutes') && str_contains(Throttle::message(30), '1 minute.'));

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

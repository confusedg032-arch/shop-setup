<?php
declare(strict_types=1);

// Run against a freshly installed site (needs the first owner from the installer):
//   php private/tests/auth_flow_test.php https://your-site.example OWNER_EMAIL OWNER_PASSWORD
// Creates throwaway staff accounts named qa-*@example.test. Do not run it twice inside 15 minutes
// from the same IP (the per-IP lockout would trip). Idle/absolute timeouts are NOT covered here.
if ($argc < 4) {
    fwrite(STDERR, "Usage: php auth_flow_test.php BASE_URL OWNER_EMAIL OWNER_PASSWORD\n");
    exit(2);
}
[$_, $base, $ownerEmail, $ownerPw] = $argv;
$base = rtrim($base, '/');
$fails = 0;
function check(string $name, bool $ok): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    $fails += $ok ? 0 : 1;
}
function call(string $jar, string $method, string $path, ?array $body = null, ?string $csrf = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($raw, true) ?? [], $raw];
}
$jarO = tempnam(sys_get_temp_dir(), 'o');
$jarS = tempnam(sys_get_temp_dir(), 's');
$rand = bin2hex(random_bytes(4));
$staffEmail = "qa-$rand@example.test";
$tempPw = 'Temp-' . $rand . '-pass';
$newPw = 'Fresh-' . $rand . '-word!';

// Same message for wrong email and wrong password
[$c1, $b1] = call($jarO, 'POST', '/api/v1/auth/login', ['email' => "nobody-$rand@example.test", 'password' => 'Wrong-password-1']);
[$c2, $b2] = call($jarO, 'POST', '/api/v1/auth/login', ['email' => $ownerEmail, 'password' => 'Wrong-password-1']);
check('wrong email and wrong password give the same status and message', $c1 === 401 && $c1 === $c2 && ($b1['error'] ?? null) === ($b2['error'] ?? 1));

// Login, me, CSRF
[$c, $b, $raw] = call($jarO, 'POST', '/api/v1/auth/login', ['email' => $ownerEmail, 'password' => $ownerPw]);
check('owner login works', $c === 200 && ($b['ok'] ?? false) === true);
$csrf = $b['data']['csrf_token'] ?? '';
check('login response has no hash or password', !str_contains($raw, 'password_hash') && !str_contains($raw, $ownerPw));
[$c, $b] = call($jarO, 'GET', '/api/v1/auth/me');
check('me returns 12 permissions and a CSRF token', $c === 200 && count($b['data']['permissions'] ?? []) === 12 && ($b['data']['csrf_token'] ?? '') === $csrf);
$payload = ['name' => 'QA Staff', 'email' => $staffEmail, 'role' => 'staff', 'temporary_password' => $tempPw];
[$c, $b] = call($jarO, 'POST', '/api/v1/admin/users', $payload);
check('POST without CSRF header is rejected with 403 csrf_invalid', $c === 403 && ($b['error']['code'] ?? '') === 'csrf_invalid');
[$c, $b, $raw] = call($jarO, 'POST', '/api/v1/admin/users', $payload, $csrf);
check('POST with CSRF header works (201)', $c === 201 && ($b['data']['must_change_password'] ?? false) === true);
check('create response has no password or hash', !str_contains($raw, $tempPw) && !str_contains($raw, 'password_hash'));
$staffId = (int) ($b['data']['id'] ?? 0);

// Must-change-password blocks everything else
[$c, $b] = call($jarS, 'POST', '/api/v1/auth/login', ['email' => $staffEmail, 'password' => $tempPw]);
$csrfS = $b['data']['csrf_token'] ?? '';
check('staff can log in with the temporary password', $c === 200);
[$c, $b] = call($jarS, 'GET', '/api/v1/admin/users');
check('must-change flag blocks other endpoints', $c === 403 && ($b['error']['code'] ?? '') === 'password_change_required');
[$c] = call($jarS, 'GET', '/api/v1/auth/me');
check('me still works while a change is required', $c === 200);
[$c] = call($jarS, 'POST', '/api/v1/auth/change-password', ['current_password' => $tempPw, 'new_password' => $newPw], $csrfS);
check('change-password works and clears the flag', $c === 200);
[$c, $b] = call($jarS, 'GET', '/api/v1/admin/users');
check('staff gets 403 forbidden on users.manage', $c === 403 && ($b['error']['code'] ?? '') === 'forbidden');
[$c] = call($jarS, 'POST', '/api/v1/admin/users/' . $staffId . '/reset-password', ['temporary_password' => 'Another-Temp-1'], null);
check('staff cannot reset passwords (403)', $c === 403);

// Last owner and self rules
[$c, $b] = call($jarO, 'GET', '/api/v1/auth/me');
$ownerId = (int) ($b['data']['user']['id'] ?? 0);
[$c, $b] = call($jarO, 'PATCH', '/api/v1/admin/users/' . $ownerId, ['is_active' => false], $csrf);
check('owner cannot deactivate self', $c === 409);
[$c, $b] = call($jarO, 'PATCH', '/api/v1/admin/users/' . $ownerId, ['role' => 'staff'], $csrf);
check('last active owner cannot be demoted', $c === 409 && ($b['error']['code'] ?? '') === 'last_owner');

// Lockout: 5 wrong passwords, then the correct one is also refused
$jarL = tempnam(sys_get_temp_dir(), 'l');
for ($i = 0; $i < 4; $i++) {
    call($jarL, 'POST', '/api/v1/auth/login', ['email' => $staffEmail, 'password' => 'Wrong-password-' . $i]);
}
[$c, $b] = call($jarL, 'POST', '/api/v1/auth/login', ['email' => $staffEmail, 'password' => 'Wrong-password-5']);
check('5th wrong password locks with a clear message', $c === 429 && str_contains($b['error']['message'] ?? '', 'minute'));
[$c] = call($jarL, 'POST', '/api/v1/auth/login', ['email' => $staffEmail, 'password' => $newPw]);
check('correct password during the lock is refused', $c === 429);

// Logout
[$c] = call($jarO, 'POST', '/api/v1/auth/logout', [], $csrf);
check('logout works', $c === 200);
[$c] = call($jarO, 'GET', '/api/v1/auth/me');
check('me after logout is 401', $c === 401);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);

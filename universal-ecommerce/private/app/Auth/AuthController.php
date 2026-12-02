<?php
declare(strict_types=1);

namespace App\Auth;

final class AuthController
{
    private static function sessionData(array $auth): array
    {
        return [
            'user' => $auth['user'],
            'permissions' => $auth['permissions'],
            'csrf_token' => $auth['csrf'],
            'must_change_password' => $auth['user']['must_change_password'],
        ];
    }

    public static function login(array $params, array $auth): void
    {
        $body = Http::body();
        $email = Users::normalizeEmail(Http::str($body, 'email'));
        $password = Http::str($body, 'password', false);
        $bucket = Users::validEmail($email) ? $email : ''; // never store text that may be a mistyped password
        $ip = Http::ip();

        $wait = Throttle::lockedFor($bucket, $ip);
        if ($wait > 0) {
            Throttle::lockedResponse($wait); // refused before any password check, so a correct password is refused too
        }

        $user = $bucket !== '' ? Users::findByEmail($bucket) : null;
        $honeypotHit = Http::str($body, Guard::HONEYPOT) !== '';
        if ($user !== null) {
            $passwordOk = $password !== '' && Passwords::verify($password, (string) $user['password_hash']);
        } else {
            Passwords::burn(); // about the same time as a real check
            $passwordOk = false;
        }

        if (!$passwordOk || !(int) $user['is_active'] || $honeypotHit) {
            Throttle::record($bucket, $ip, false);
            Audit::log(Audit::LOGIN_FAILURE, $user !== null ? (int) $user['id'] : null, $bucket !== '' ? 'email ' . $bucket : 'invalid email');
            $wait = Throttle::lockedFor($bucket, $ip);
            if ($wait > 0) {
                Audit::log(Audit::LOGIN_LOCKOUT, $user !== null ? (int) $user['id'] : null, $bucket !== '' ? 'email ' . $bucket : 'ip only');
                Throttle::lockedResponse($wait);
            }
            Http::fail(401, 'login_failed', 'The email or password is not correct.');
        }

        $rehash = Passwords::needsRehash((string) $user['password_hash']) ? $password : '';
        Users::markLogin((int) $user['id'], $rehash);
        $csrf = Session::login($user);
        Throttle::record($bucket, $ip, true);
        Audit::log(Audit::LOGIN_SUCCESS, (int) $user['id']);

        $fresh = Users::findById((int) $user['id']) ?? $user;
        Http::ok(self::sessionData([
            'user' => Users::view($fresh),
            'permissions' => Permissions::forRole((string) $fresh['role']),
            'csrf' => $csrf,
        ]));
    }

    public static function logout(array $params, array $auth): void
    {
        Audit::log(Audit::LOGOUT, $auth['user']['id']);
        Session::destroy();
        Http::ok(['logged_out' => true]);
    }

    public static function me(array $params, array $auth): void
    {
        Http::ok(self::sessionData($auth));
    }

    public static function changePassword(array $params, array $auth): void
    {
        $body = Http::body();
        $current = Http::str($body, 'current_password', false);
        $new = Http::str($body, 'new_password', false);
        $userId = (int) $auth['user']['id'];
        $email = (string) $auth['user']['email'];

        $wait = Throttle::lockedFor($email, Http::ip());
        if ($wait > 0) {
            Throttle::lockedResponse($wait);
        }
        $row = Users::findById($userId);
        if ($row === null || $current === '' || !Passwords::verify($current, (string) $row['password_hash'])) {
            Throttle::record($email, Http::ip(), false); // a stolen session must not be able to guess the old password
            Http::fail(422, 'validation_failed', 'The current password is not correct.', ['current_password' => 'Enter your current password.']);
        }
        $error = Passwords::validate($new, $email);
        if ($error === null && hash_equals($current, $new)) {
            $error = 'Choose a password that is different from the current one.';
        }
        if ($error !== null) {
            Http::fail(422, 'validation_failed', 'The new password was not accepted.', ['new_password' => $error]);
        }

        $version = Users::setPassword($userId, $new, false);
        Session::rotate($version);
        Audit::log(Audit::PASSWORD_CHANGE, $userId);
        Http::ok(['changed' => true]);
    }
}

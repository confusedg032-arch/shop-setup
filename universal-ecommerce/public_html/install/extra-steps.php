<?php
declare(strict_types=1);

/**
 * Extra installer steps (see the hook description kept in private/app/CONVENTIONS.md).
 * Task 02: create the first owner account. Runs after the database step, before Finish.
 */
return [
    [
        'id' => 'owner',
        'title' => 'Create the owner account',
        'render' => static function (array $ctx, array $errors, array $old, callable $h): string {
            require_once $ctx['private'] . '/app/Auth/bootstrap.php';
            \App\Core\App::useForTesting($ctx['pdo']); // reuse the installer's connection
            if (\App\Auth\Users::ownerExists()) {
                return '<p>An owner account already exists. Press Continue.</p>';
            }
            $e = static fn (string $k): string => isset($errors[$k]) ? '<p class="box-err" role="alert">' . $h($errors[$k]) . '</p>' : '';
            $v = static fn (string $k): string => $h((string) ($old[$k] ?? ''));
            return '<p>This is the account you use to sign in to the admin panel.</p>'
                . '<label for="owner-name">Your name</label><input id="owner-name" name="name" value="' . $v('name') . '" autocomplete="name" required>' . $e('name')
                . '<label for="owner-email">Email address</label><input id="owner-email" name="email" type="email" value="' . $v('email') . '" autocomplete="username" required>' . $e('email')
                . '<label for="owner-password">Password (at least 10 characters)</label><input id="owner-password" name="password" type="password" autocomplete="new-password" required>' . $e('password')
                . '<label for="owner-password2">Type the password again</label><input id="owner-password2" name="password2" type="password" autocomplete="new-password" required>' . $e('password2')
                . $e('form');
        },
        'handle' => static function (array $post, array $ctx): array {
            require_once $ctx['private'] . '/app/Auth/bootstrap.php';
            \App\Core\App::useForTesting($ctx['pdo']);
            if (\App\Auth\Users::ownerExists()) {
                return []; // already done, never create a second first-owner
            }
            $name = trim((string) ($post['name'] ?? ''));
            $email = \App\Auth\Users::normalizeEmail((string) ($post['email'] ?? ''));
            $pw = (string) ($post['password'] ?? '');
            $pw2 = (string) ($post['password2'] ?? '');
            $errors = [];
            if ($name === '' || mb_strlen($name) > 100) {
                $errors['name'] = 'Enter your name (up to 100 characters).';
            }
            if (!\App\Auth\Users::validEmail($email)) {
                $errors['email'] = 'Enter a valid email address.';
            }
            if (($msg = \App\Auth\Passwords::validate($pw, $email)) !== null) {
                $errors['password'] = $msg;
            } elseif ($pw !== $pw2) {
                $errors['password2'] = 'The two passwords do not match.';
            }
            if ($errors) {
                return $errors;
            }
            try {
                if (!\App\Auth\Users::createFirstOwner($name, $email, $pw)) {
                    return []; // lost a race with another request: an owner exists now
                }
                \App\Auth\Audit::log(\App\Auth\Audit::USER_CREATED, null, 'first owner created by installer');
            } catch (\Throwable $e) {
                return ['form' => 'The account could not be saved. Check that the database step finished, then try again.'];
            }
            return [];
        },
    ],
];

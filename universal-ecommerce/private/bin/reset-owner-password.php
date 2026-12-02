<?php
declare(strict_types=1);

// Usage (terminal):  php private/bin/reset-owner-password.php
// Resets an OWNER password, re-activates the account, forces a password change at next login,
// ends its open sessions and clears its failed-login lockout. Asks questions; nothing goes on the command line.
require __DIR__ . '/_cli.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';

use App\Auth\{Audit, Bridge, Users};

Bridge::boot();
$email = Users::normalizeEmail(cli_prompt('Owner email: '));
$user = Users::validEmail($email) ? Users::findByEmail($email) : null;
if ($user === null || $user['role'] !== 'owner') {
    fwrite(STDERR, "No owner account with that email.\n");
    exit(1);
}
$pw = cli_password($email);

$db = Bridge::db();
Users::setPassword((int) $user['id'], $pw, true);
$db->prepare('UPDATE admin_users SET is_active = 1 WHERE id = ?')->execute([(int) $user['id']]);
$db->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
Audit::log('password_reset_cli', (int) $user['id'], 'owner password reset from command line');
echo "Done. Sign in with the new password; you will be asked to change it.\n";

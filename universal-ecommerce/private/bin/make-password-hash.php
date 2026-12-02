<?php
declare(strict_types=1);

// Usage (terminal on ANY computer with PHP 8.1+, no database needed):  php private/bin/make-password-hash.php
// Prints a password hash to paste into phpMyAdmin. See CONVENTIONS section "Emergency access".
require __DIR__ . '/_cli.php';
require dirname(__DIR__) . '/app/Auth/Passwords.php';

use App\Auth\Passwords;

$pw = cli_prompt('New password (at least 10 characters): ', true);
if (($error = Passwords::validate($pw, '')) !== null) {
    fwrite(STDERR, "Not accepted: $error\n");
    exit(1);
}
if ($pw !== cli_prompt('Type it again: ', true)) {
    fwrite(STDERR, "The two passwords do not match.\n");
    exit(1);
}
echo "\nPaste this value into password_hash:\n" . Passwords::hash($pw) . "\n";

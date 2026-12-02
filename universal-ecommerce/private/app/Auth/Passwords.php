<?php
declare(strict_types=1);

namespace App\Auth;

final class Passwords
{
    public const MIN_LENGTH = 10;
    public const MAX_BYTES = 72; // bcrypt ignores everything after 72 bytes, so refuse longer input

    private static ?array $common = null;

    public static function algo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algo());
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }

    /** Burns about the same time as a real check, for unknown accounts. */
    public static function burn(): void
    {
        self::hash(bin2hex(random_bytes(8)));
    }

    public static function commonCount(): int
    {
        return count(self::common());
    }

    private static function common(): array
    {
        return self::$common ??= require __DIR__ . '/common_passwords.php';
    }

    /** Returns an error message to show next to the field, or null when the password is acceptable. */
    public static function validate(string $password, string $email): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Use at least ' . self::MIN_LENGTH . ' characters.';
        }
        if (strlen($password) > self::MAX_BYTES) {
            return 'Use at most ' . self::MAX_BYTES . ' bytes (about 70 characters).';
        }
        $lower = mb_strtolower($password);
        if ($email !== '' && $lower === mb_strtolower($email)) {
            return 'The password must not be the same as the email address.';
        }
        if (in_array($lower, self::common(), true)) {
            return 'That password is too common. Choose something harder to guess.';
        }
        return null;
    }
}

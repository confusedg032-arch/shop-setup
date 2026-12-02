<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Core\App;
use App\Customers\Customers;
use App\Orders\OrderRepository;
use App\Orders\Phone;

/**
 * Storefront accounts: a customer registers with a phone number and a password, signs in, and sees their own orders.
 *
 * The `customers` table is filled by every order (Customers::recordOrder), so a person who ordered as a guest already
 * has a row. Registration never silently takes over such a row: it may only be claimed when the email on the guest row
 * is known and the same one is given here. Otherwise the person is asked to contact the shop, which is the safe answer
 * without an SMS code.
 *
 * Sessions hold the customer id only. Passwords are stored with password_hash() and never logged.
 */
final class Account
{
    private const MAX_FAILS = 5;
    private const FAIL_WINDOW = 600; // seconds

    private function __construct()
    {
    }

    public static function id(): ?int
    {
        return Session::customerId();
    }

    public static function signedIn(): bool
    {
        return self::id() !== null;
    }

    /** The signed-in customer's public row, or null. Read again on every request so a name change shows up. */
    public static function customer(): ?array
    {
        $id = self::id();
        if ($id === null) {
            return null;
        }
        try {
            $st = App::db()->prepare('SELECT id, name, phone, email, is_registered FROM customers WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) {
            Session::setCustomer(null, null);
            return null;
        }
        return [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'phone' => (string) $row['phone'],
            'email' => (string) ($row['email'] ?? ''), 'is_registered' => (bool) $row['is_registered'],
        ];
    }

    /** Orders of the signed-in customer, newest first. Empty when not signed in. */
    public static function orders(int $limit = 20): array
    {
        $id = self::id();
        if ($id === null) {
            return [];
        }
        try {
            return (new OrderRepository(App::db()))->forCustomer($id, $limit);
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('Storefront order history could not be read: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string,mixed> $post
     * @return array{ok:bool,problems:array<string,string>,values:array<string,string>}
     */
    public static function register(array $post): array
    {
        $values = self::values($post, ['name', 'phone', 'email']);
        $problems = [];
        $name = trim($values['name']);
        $phone = Phone::normalize($values['phone']);
        $email = mb_strtolower(trim($values['email']));
        $password = is_string($post['password'] ?? null) ? (string) $post['password'] : '';
        $confirm = is_string($post['password_confirm'] ?? null) ? (string) $post['password_confirm'] : '';

        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            $problems['name'] = Strings::get('account.err_name');
        }
        if ($phone === null) {
            $problems['phone'] = Strings::get('account.err_phone');
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $problems['email'] = Strings::get('account.err_email');
        }
        if (mb_strlen($password) < 8 || strlen($password) > 72) {
            $problems['password'] = Strings::get('account.err_password');
        } elseif ($password !== $confirm) {
            $problems['password_confirm'] = Strings::get('account.err_confirm');
        }
        if ($problems !== []) {
            return ['ok' => false, 'problems' => $problems, 'values' => $values];
        }

        $pdo = App::db();
        $existing = Customers::byPhone($pdo, $phone);
        $now = gmdate('Y-m-d H:i:s');
        $hash = password_hash($password, PASSWORD_DEFAULT);

        try {
            if ($existing === null) {
                $pdo->prepare('INSERT INTO customers (name, phone, email, password_hash, is_registered, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)')
                    ->execute([$name, $phone, ($email === '' ? null : $email), $hash, $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } else {
                $rowEmail = mb_strtolower(trim((string) ($existing['email'] ?? '')));
                if (trim((string) ($existing['password_hash'] ?? '')) !== '') {
                    return ['ok' => false, 'problems' => ['phone' => Strings::get('account.err_exists')], 'values' => $values];
                }
                if ($rowEmail === '' || ($email !== '' && $email !== $rowEmail)) {
                    return ['ok' => false, 'problems' => ['phone' => Strings::get('account.err_guest')], 'values' => $values];
                }
                $pdo->prepare('UPDATE customers SET name = ?, password_hash = ?, is_registered = 1, updated_at = ? WHERE id = ?')
                    ->execute([$name, $hash, $now, (int) $existing['id']]);
                $id = (int) $existing['id'];
            }
        } catch (\PDOException $e) {
            \App\Core\Logger::warning('Storefront registration failed: ' . $e->getMessage());
            return ['ok' => false, 'problems' => ['phone' => Strings::get('account.err_exists')], 'values' => $values];
        }

        Session::setCustomer($id, $name);
        Session::flash('ok', Strings::get('account.welcome'));
        return ['ok' => true, 'problems' => [], 'values' => $values];
    }

    /**
     * @param array<string,mixed> $post
     * @return array{ok:bool,problems:array<string,string>,values:array<string,string>}
     */
    public static function login(array $post): array
    {
        $values = self::values($post, ['phone']);
        $password = is_string($post['password'] ?? null) ? (string) $post['password'] : '';
        $problems = [];
        $phone = Phone::normalize($values['phone']);

        if (self::tooManyFails()) {
            return ['ok' => false, 'problems' => ['form' => Strings::get('account.err_too_many')], 'values' => $values];
        }
        if ($phone === null) {
            $problems['phone'] = Strings::get('account.err_phone');
        }
        if ($password === '') {
            $problems['password'] = Strings::get('account.err_required');
        }
        if ($problems !== []) {
            return ['ok' => false, 'problems' => $problems, 'values' => $values];
        }

        $row = Customers::byPhone(App::db(), $phone);
        $hash = $row === null ? '' : trim((string) ($row['password_hash'] ?? ''));
        if ($row === null || $hash === '' || !password_verify($password, $hash)) {
            self::noteFail();
            return ['ok' => false, 'problems' => ['form' => Strings::get('account.err_login')], 'values' => $values];
        }

        self::clearFails();
        Session::setCustomer((int) $row['id'], (string) $row['name']);
        Session::flash('ok', Strings::get('account.welcome'));
        return ['ok' => true, 'problems' => [], 'values' => $values];
    }

    public static function logout(): void
    {
        Session::setCustomer(null, null);
    }

    /** @param array<string,mixed> $post @param string[] $keys @return array<string,string> */
    private static function values(array $post, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $raw = $post[$key] ?? '';
            $out[$key] = is_scalar($raw) ? mb_substr(trim((string) $raw), 0, 190) : '';
        }
        return $out;
    }

    private static function tooManyFails(): bool
    {
        $count = (int) ($_SESSION['login_fails'] ?? 0);
        $since = (int) ($_SESSION['login_fails_at'] ?? 0);
        return $count >= self::MAX_FAILS && (time() - $since) < self::FAIL_WINDOW;
    }

    private static function noteFail(): void
    {
        $count = (int) ($_SESSION['login_fails'] ?? 0);
        $since = (int) ($_SESSION['login_fails_at'] ?? 0);
        if ((time() - $since) >= self::FAIL_WINDOW) {
            $count = 0;
        }
        $_SESSION['login_fails'] = $count + 1;
        $_SESSION['login_fails_at'] = time();
    }

    private static function clearFails(): void
    {
        unset($_SESSION['login_fails'], $_SESSION['login_fails_at']);
    }
}

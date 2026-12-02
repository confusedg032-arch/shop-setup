<?php
declare(strict_types=1);

namespace App\Storefront;

/**
 * The storefront session: its own cookie (shop_sid), separate from the admin's shop_admin_sid,
 * SameSite=Lax so a link from another site still carries it, HttpOnly, and Secure on HTTPS.
 * It holds the cart, the coupon, flash messages and one CSRF token per session.
 */
final class Session
{
    public const NAME = 'shop_sid';
    public const CSRF_FIELD = '_token';

    private static bool $started = false;

    public static function start(): void
    {
        if (self::$started && session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;
            return;
        }
        $dir = PRIVATE_PATH . '/storage/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // In a command-line test the output may already have started; the session still has to work there.
        if (!headers_sent()) {
            if (is_dir($dir) && is_writable($dir)) {
                session_save_path($dir);
            }
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');
            ini_set('session.gc_maxlifetime', '86400');
            session_cache_limiter('');
            session_name(self::NAME);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_start();
        self::$started = true;
    }

    public static function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string) $https) !== 'off') {
            return true;
        }
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public static function csrf(): string
    {
        self::start();
        if (!isset($_SESSION['csrf']) || !is_string($_SESSION['csrf']) || $_SESSION['csrf'] === '') {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="' . self::CSRF_FIELD . '" value="' . htmlspecialchars(self::csrf(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /** True when the posted token is the session's own. Never compares an empty token. */
    public static function csrfValid(): bool
    {
        self::start();
        $sent = $_POST[self::CSRF_FIELD] ?? '';
        $mine = $_SESSION['csrf'] ?? '';
        return is_string($sent) && is_string($mine) && $mine !== '' && $sent !== '' && hash_equals($mine, $sent);
    }

    /** @return array<int,array{key:string,product_id:int,variant_id:?int,quantity:int}> */
    public static function cart(): array
    {
        self::start();
        $lines = $_SESSION['cart'] ?? [];
        if (!is_array($lines)) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !isset($line['product_id'])) {
                continue;
            }
            $out[] = [
                'key' => (string) ($line['key'] ?? ''),
                'product_id' => (int) $line['product_id'],
                'variant_id' => isset($line['variant_id']) && $line['variant_id'] !== null ? (int) $line['variant_id'] : null,
                'quantity' => max(1, min(20, (int) ($line['quantity'] ?? 1))),
            ];
        }
        return $out;
    }

    /** @param array<int,array{key:string,product_id:int,variant_id:?int,quantity:int}> $lines */
    public static function setCart(array $lines): void
    {
        self::start();
        $_SESSION['cart'] = array_slice(array_values($lines), 0, 30);
    }

    public static function cartCount(): int
    {
        $count = 0;
        foreach (self::cart() as $line) {
            $count += $line['quantity'];
        }
        return $count;
    }

    /** The signed-in customer's id, or null. Stored as an id only, never as a name or a token. */
    public static function customerId(): ?int
    {
        self::start();
        $id = $_SESSION['customer_id'] ?? null;
        return is_int($id) && $id > 0 ? $id : null;
    }

    /** Sign in (id) or sign out (null). */
    public static function setCustomer(?int $id, ?string $name): void
    {
        self::start();
        if ($id === null) {
            unset($_SESSION['customer_id'], $_SESSION['customer_name']);
            return;
        }
        if (!headers_sent()) {
            session_regenerate_id(true); // a fresh session id when the signed-in state changes
        }
        $_SESSION['customer_id'] = $id;
        $_SESSION['customer_name'] = (string) $name;
    }

    public static function customerName(): string
    {
        self::start();
        $name = $_SESSION['customer_name'] ?? '';
        return is_string($name) ? $name : '';
    }

    public static function coupon(): ?string
    {
        self::start();
        $code = $_SESSION['coupon'] ?? null;
        return is_string($code) && $code !== '' ? $code : null;
    }

    public static function setCoupon(?string $code): void
    {
        self::start();
        if ($code === null || $code === '') {
            unset($_SESSION['coupon']);
            return;
        }
        $_SESSION['coupon'] = strtoupper(substr($code, 0, 40));
    }

    public static function flash(string $type, string $message): void
    {
        self::start();
        $allowed = in_array($type, ['ok', 'warn', 'error'], true) ? $type : 'ok';
        $_SESSION['flash'][] = ['type' => $allowed, 'text' => $message];
    }

    /** @return array<int,array{type:string,text:string}> read once */
    public static function takeFlash(): array
    {
        self::start();
        $all = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        $out = [];
        foreach (is_array($all) ? $all : [] as $m) {
            if (is_array($m) && isset($m['text'])) {
                $out[] = ['type' => (string) ($m['type'] ?? 'ok'), 'text' => (string) $m['text']];
            }
        }
        return $out;
    }

    /** An idempotency key for one checkout form, kept so a refresh cannot make a second order. */
    public static function idempotencyKey(): string
    {
        self::start();
        if (!isset($_SESSION['checkout_key']) || !is_string($_SESSION['checkout_key']) || $_SESSION['checkout_key'] === '') {
            $_SESSION['checkout_key'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['checkout_key'];
    }

    public static function newIdempotencyKey(): string
    {
        self::start();
        $_SESSION['checkout_key'] = bin2hex(random_bytes(16));
        return $_SESSION['checkout_key'];
    }

    /** The typed checkout values, kept when the order is refused so nothing has to be retyped. */
    public static function setCheckoutDraft(array $values): void
    {
        self::start();
        $_SESSION['checkout_draft'] = $values;
    }

    public static function checkoutDraft(): array
    {
        self::start();
        $d = $_SESSION['checkout_draft'] ?? [];
        return is_array($d) ? $d : [];
    }

    public static function clearCheckout(): void
    {
        self::start();
        unset($_SESSION['checkout_draft'], $_SESSION['checkout_key'], $_SESSION['cart'], $_SESSION['coupon']);
    }

    /** Session id without regenerating (used by tests). */
    public static function id(): string
    {
        self::start();
        return session_id() ?: '';
    }
}

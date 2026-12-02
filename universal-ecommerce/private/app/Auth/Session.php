<?php
declare(strict_types=1);

namespace App\Auth;

final class Session
{
    public const NAME = 'shop_admin_sid';
    public const CSRF_HEADER = 'X-CSRF-Token';

    private static bool $expired = false;

    public static function hasCookie(): bool
    {
        return isset($_COOKIE[self::NAME]) && is_string($_COOKIE[self::NAME]) && $_COOKIE[self::NAME] !== '';
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $dir = Bridge::privatePath('storage/sessions');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            Bridge::log('error', 'session folder is missing or not writable');
            Http::fail(500, 'server_error', 'The server could not start a session. Ask your developer to check folder permissions.');
        }
        $idle = Bridge::settingInt('admin_idle_minutes', 30);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.gc_maxlifetime', (string) ($idle * 60 + 300));
        session_cache_limiter('');
        session_name(self::NAME);
        session_save_path($dir);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => Http::isHttps(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        if (!session_start()) {
            Http::fail(500, 'server_error', 'The server could not start a session.');
        }
    }

    /** Start a new logged-in session. Returns the CSRF token. */
    public static function login(array $user): string
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION = [
            'uid' => (int) $user['id'],
            'created' => time(),
            'last' => time(),
            'ver' => (int) $user['session_version'],
            'csrf' => bin2hex(random_bytes(32)),
        ];
        return $_SESSION['csrf'];
    }

    /**
     * Returns the stored session data when it is valid and inside both timeouts, else null.
     * wasExpired() tells the caller whether null means "timed out" or "never logged in".
     * @return array{uid:int,ver:int,csrf:string}|null
     */
    public static function current(): ?array
    {
        self::$expired = false;
        if (!self::hasCookie()) {
            return null;
        }
        self::start();
        $s = $_SESSION ?? [];
        if (!isset($s['uid'], $s['created'], $s['last'], $s['csrf'], $s['ver'])) {
            return null;
        }
        $idle = Bridge::settingInt('admin_idle_minutes', 30) * 60;
        $max = Bridge::settingInt('admin_max_hours', 12) * 3600;
        $now = time();
        if ($now - (int) $s['last'] > $idle || $now - (int) $s['created'] > $max) {
            self::$expired = true;
            self::destroy();
            return null;
        }
        $_SESSION['last'] = $now;
        return ['uid' => (int) $s['uid'], 'ver' => (int) $s['ver'], 'csrf' => (string) $s['csrf']];
    }

    public static function wasExpired(): bool
    {
        return self::$expired;
    }

    public static function csrf(): string
    {
        return (string) ($_SESSION['csrf'] ?? '');
    }

    public static function tokensMatch(string $expected, ?string $given): bool
    {
        return $expected !== '' && $given !== null && $given !== '' && hash_equals($expected, $given);
    }

    public static function csrfValid(): bool
    {
        $given = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', self::CSRF_HEADER))] ?? null;
        return self::tokensMatch(self::csrf(), is_string($given) ? $given : null);
    }

    /** After a password change: new ID, and this session carries the new version. */
    public static function rotate(int $newVersion): void
    {
        session_regenerate_id(true);
        $_SESSION['ver'] = $newVersion;
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        if (!headers_sent()) {
            setcookie(self::NAME, '', [
                'expires' => time() - 86400,
                'path' => '/',
                'secure' => Http::isHttps(),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
        }
        session_destroy();
    }
}

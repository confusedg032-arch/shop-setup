<?php
declare(strict_types=1);

namespace App\Auth;

/**
 * Route protection. Later tasks register routes like this:
 *
 *   Guard::route('GET', '/api/v1/admin/products', ['permission' => 'products.manage'], $handler);
 *
 * Handler signature: function (array $pathParams, array $auth): void
 *   $auth = ['user' => safe user array, 'permissions' => string[], 'csrf' => string]
 * Options: permission (name from permissions.php), public (skip login and CSRF),
 *          csrf (default true for POST/PUT/PATCH/DELETE), allow_must_change (default false).
 */
final class Guard
{
    public const HONEYPOT = 'website';
    private const UNSAFE = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var array<int,array{method:string,pattern:string,public:bool,permission:?string,csrf:bool}> */
    private static array $registry = [];

    public static function registry(): array
    {
        return self::$registry;
    }

    public static function route(string $method, string $pattern, array $opts, callable $handler): void
    {
        $method = strtoupper($method);
        $opts += ['public' => false, 'permission' => null, 'csrf' => null, 'allow_must_change' => false];
        if ($opts['permission'] !== null && !Permissions::isKnown($opts['permission'])) {
            throw new \LogicException('Unknown permission name: ' . $opts['permission']);
        }
        $opts['csrf'] = $opts['csrf'] ?? (!$opts['public'] && in_array($method, self::UNSAFE, true));
        self::$registry[] = [
            'method' => $method,
            'pattern' => $pattern,
            'public' => (bool) $opts['public'],
            'permission' => $opts['permission'],
            'csrf' => (bool) $opts['csrf'],
        ];
        Bridge::route($method, $pattern, self::wrap($handler, $opts));
    }

    public static function wrap(callable $handler, array $opts): callable
    {
        return function (array $params = []) use ($handler, $opts): void {
            Http::headers();
            if (!empty($opts['public'])) {
                $handler($params, []);
                return;
            }
            $auth = self::requireLogin(!empty($opts['allow_must_change']));
            if (!empty($opts['csrf'])) {
                self::requireCsrf();
            }
            if (!empty($opts['permission'])) {
                self::requirePermission($auth, (string) $opts['permission']);
            }
            $handler($params, $auth);
        };
    }

    /** Middleware: valid session, active account, current session version, no pending password change. */
    public static function requireLogin(bool $allowMustChange = false): array
    {
        $s = Session::current();
        if ($s === null) {
            if (Session::wasExpired()) {
                Http::fail(401, 'session_expired', 'Your session has expired. Sign in again.');
            }
            Http::fail(401, 'unauthenticated', 'Sign in to continue.');
        }
        $user = Users::findById($s['uid']);
        if ($user === null || !(int) $user['is_active'] || (int) $user['session_version'] !== $s['ver']) {
            Session::destroy();
            Http::fail(401, 'session_expired', 'Your session has ended. Sign in again.');
        }
        if ((int) $user['must_change_password'] === 1 && !$allowMustChange) {
            Http::fail(403, 'password_change_required', 'You must change your password before doing anything else.');
        }
        return [
            'user' => Users::view($user),
            'permissions' => Permissions::forRole((string) $user['role']),
            'csrf' => $s['csrf'],
        ];
    }

    /** Middleware: CSRF header must match the session token (constant-time compare). */
    public static function requireCsrf(): void
    {
        if (!Session::csrfValid()) {
            Http::fail(403, 'csrf_invalid', 'The security token is missing or wrong. Reload the page and try again.');
        }
    }

    /** Middleware: the logged-in user's role must hold the named permission. */
    public static function requirePermission(array $auth, string $permission): void
    {
        if (!self::roleAllowed((string) $auth['user']['role'], $permission)) {
            Http::fail(403, 'forbidden', 'You do not have permission to do this.');
        }
    }

    public static function roleAllowed(string $role, ?string $permission): bool
    {
        return $permission === null || Permissions::roleHas($role, $permission);
    }
}

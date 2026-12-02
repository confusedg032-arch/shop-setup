<?php
declare(strict_types=1);

namespace App\Auth;

use App\Core\App;
use App\Core\Logger;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;

/**
 * The ONLY file in task 02 that touches task 01 code. (Stitched against task 01's real classes.)
 * Task 01 pieces used: App::db(), App::settings(), Logger, Router, Request, Response.
 */
final class Bridge
{
    private static ?Router $router = null;

    public static function privatePath(string $sub = ''): string
    {
        $base = dirname(__DIR__, 2); // private/app/Auth -> private
        return $sub === '' ? $base : $base . '/' . ltrim($sub, '/');
    }

    /** Load task 01 when running outside the front controller (CLI scripts, installer step). */
    public static function boot(): void
    {
        require_once self::privatePath('app/bootstrap.php');
        App::boot();
    }

    public static function db(): \PDO
    {
        return App::db();
    }

    public static function setting(string $key, string $default): string
    {
        try {
            $v = App::settings()->get($key, null);
            if ($v !== null && $v !== '') {
                return (string) $v;
            }
        } catch (\Throwable $e) {
            self::log('warning', 'settings read failed for ' . $key);
        }
        return $default;
    }

    public static function settingInt(string $key, int $default, int $min = 1): int
    {
        $v = (int) self::setting($key, (string) $default);
        return $v >= $min ? $v : $default;
    }

    /** Never pass passwords, hashes, tokens or session IDs here. */
    public static function log(string $level, string $message): void
    {
        match ($level) {
            'error' => Logger::error($message),
            'warning' => Logger::warning($message),
            default => Logger::info($message),
        };
    }

    /** Route files call this once with the router task 01 passes them. */
    public static function useRouter(Router $router): void
    {
        self::$router = $router;
    }

    /** Pattern is written with the full /api/v1 prefix; task 01's router wants it without. */
    public static function route(string $method, string $pattern, callable $handler): void
    {
        if (self::$router === null) {
            throw new \LogicException('Bridge::useRouter() must run before routes are registered.');
        }
        $path = preg_replace('~^/api/v1~', '', $pattern) ?: '/';
        self::$router->add($method, $path, static fn (Request $req): Response => self::run($handler, $req));
    }

    /** Runs a task 02 handler and turns its HttpResult into a Response. */
    private static function run(callable $handler, Request $req): Response
    {
        try {
            $handler($req->params);
        } catch (HttpResult $r) {
            $headers = [];
            foreach ($r->extraHeaders as $line) {
                [$n, $v] = array_pad(explode(':', $line, 2), 2, '');
                if (trim($n) !== '' && strcasecmp(trim($n), 'Content-Type') !== 0) {
                    $headers[trim($n)] = trim($v);
                }
            }
            return new Response($r->status, $r->payload, $headers);
        }
        throw new \LogicException('A task 02 handler finished without sending a response.');
    }
}

<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\Settings;
use PDO;

/** Tiny service holder. Call App::boot() once per request or script. */
final class App
{
    private static ?PDO $pdo = null;
    private static ?Settings $settings = null;
    private static ?string $requestId = null;
    private static bool $booted = false;

    /** Load .env, set UTC, point the logger at storage/logs. Throws ConfigException on bad config. */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        date_default_timezone_set('UTC'); // internal time is always UTC; Env::timezone() is for display only
        Logger::configure(PRIVATE_PATH . '/storage/logs');
        Env::load(PRIVATE_PATH . '/.env');
        self::$booted = true;
    }

    public static function isProduction(): bool
    {
        return Env::get('APP_ENV', 'production') !== 'development';
    }

    public static function requestId(): string
    {
        return self::$requestId ??= 'req_' . bin2hex(random_bytes(8));
    }

    public static function db(): PDO
    {
        return self::$pdo ??= Db::connect([
            'host' => (string) Env::get('DB_HOST'),
            'port' => (string) Env::get('DB_PORT'),
            'name' => (string) Env::get('DB_NAME'),
            'user' => (string) Env::get('DB_USER'),
            'password' => (string) Env::get('DB_PASSWORD'),
        ]);
    }

    public static function settings(): Settings
    {
        return self::$settings ??= new Settings(self::db(), new Crypto((string) Env::get('APP_KEY')));
    }

    public static function migrator(): Migrator
    {
        return new Migrator(self::db(), PRIVATE_PATH . '/migrations');
    }

    /** For tests: replace the shared connection or settings service. */
    public static function useForTesting(?PDO $pdo, ?Settings $settings = null): void
    {
        self::$pdo = $pdo;
        self::$settings = $settings;
    }
}

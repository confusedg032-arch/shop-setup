<?php
declare(strict_types=1);

namespace App\Providers;

/** Registers the providers this shop ships with. Called from routes/admin_providers.php on every API request. */
final class Wiring
{
    private static bool $done = false;

    public static function register(bool $force = false): void
    {
        if (self::$done && !$force) {
            return;
        }
        self::$done = true;

        Registry::courier('fake', static fn(ProviderSettings $s): CourierProvider => new FakeCourier($s));
        Registry::sms('fake', static fn(ProviderSettings $s): SmsProvider => new FakeSms($s));
    }
}

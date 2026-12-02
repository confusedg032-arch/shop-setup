<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * Registers the providers this shop ships with. Called from routes/admin_providers.php on every API
 * request; registering the same name again replaces it, so running this twice is harmless.
 */
final class Wiring
{
    public static function register(): void
    {
        Registry::courier('fake', static fn(ProviderSettings $s): CourierProvider => new FakeCourier($s));
        Registry::sms('fake', static fn(ProviderSettings $s): SmsProvider => new FakeSms($s));
    }
}

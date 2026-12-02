<?php
declare(strict_types=1);

namespace App\Providers\Admin;

use App\Auth\Http;
use App\Providers\ProviderService;

/** Admin endpoints for the courier and SMS providers (foundation F3). Routes are in routes/admin_providers.php. */
final class ProvidersController
{
    private const TEST_LIMIT = 5; // tests per person per minute

    /** GET /admin/providers: what this shop can talk to, the chosen ones, and the last calls. */
    public static function index(array $p, array $auth): void
    {
        $svc = ProviderService::make();
        Http::ok([
            'couriers' => $svc->available('courier'),
            'sms' => $svc->available('sms'),
            'calls' => $svc->calls('', 20),
        ]);
    }

    /** POST /admin/providers/{kind}/test: the test button. Talks to the chosen provider and books/sends nothing. */
    public static function test(array $p, array $auth): void
    {
        $kind = (string) ($p['kind'] ?? '');
        if (!in_array($kind, ProviderService::KINDS, true)) {
            Http::fail(404, 'not_found', 'That kind of provider does not exist.');
        }
        $svc = ProviderService::make();
        if (!$svc->ready($kind)) {
            Http::fail(422, 'provider_not_ready', ($kind === 'courier' ? 'Courier' : 'SMS gateway') . ' is not set up. Choose one under Settings, fill in its details, save, then test again.');
        }
        $uid = (int) $auth['user']['id'];
        if ($svc->recentTests($kind, $uid) >= self::TEST_LIMIT) {
            Http::fail(429, 'rate_limited', 'Too many tests. Wait a minute and try again.');
        }
        $res = $svc->test($kind, $uid);
        Http::ok([
            'ok' => $res->ok,
            'message' => $res->ok
                ? ($kind === 'courier' ? 'The courier answered. Booking is ready.' : 'The SMS gateway answered. Sending is ready.')
                : $res->error,
        ]);
    }
}

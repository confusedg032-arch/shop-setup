<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Orders\Hooks;

/** Plugs notifications into task 05's order events. Called from routes/admin_notifications.php (loaded on every API request). */
final class Wiring
{
    private static bool $done = false;

    public static function register(bool $force = false): void
    {
        if (self::$done && !$force) {
            return;
        }
        self::$done = true;

        Hooks::listen('created', static function (array $order): void {
            $id = (int) ($order['id'] ?? 0);
            if ($id <= 0) {
                return;
            }
            Runner::raise(Events::NEW_ORDER, $id);
            if (($order['payment_status'] ?? '') === 'pending_verification') {
                Runner::raise(Events::PAYMENT_NEEDS_VERIFICATION, $id);
            }
            Runner::opportunistic();
        });

        Hooks::listen('status_changed', static function (array $order, string $from, string $to): void {
            $id = (int) ($order['id'] ?? 0);
            if ($id > 0 && $to === 'cancelled') {
                Runner::raise(Events::ORDER_CANCELLED, $id);
            }
        });
    }
}

<?php
declare(strict_types=1);

namespace App\Notifications;

/** The alerts version 1 can raise. Labels are shown to the owner. */
final class Events
{
    public const NEW_ORDER = 'new_order';
    public const PAYMENT_NEEDS_VERIFICATION = 'payment_needs_verification';
    public const ORDER_CANCELLED = 'order_cancelled';

    public const LABELS = [
        self::NEW_ORDER => 'New order',
        self::PAYMENT_NEEDS_VERIFICATION => 'Payment needs checking',
        self::ORDER_CANCELLED => 'Order cancelled',
    ];

    public static function known(string $event): bool
    {
        return isset(self::LABELS[$event]);
    }
}

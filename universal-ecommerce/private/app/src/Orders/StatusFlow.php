<?php
declare(strict_types=1);

namespace App\Orders;

/** The one place that knows which order status moves are allowed. */
final class StatusFlow
{
    public const ALL = ['new', 'confirmed', 'packed', 'shipped', 'delivered', 'cancelled'];
    public const PAYMENT_STATUSES = ['unpaid', 'pending_verification', 'paid', 'failed', 'refunded'];
    public const PAYMENT_METHODS = ['cod', 'bkash', 'nagad'];
    public const PAYMENT_MODES = ['none', 'gateway', 'manual'];

    private const MOVES = [
        'new' => ['confirmed', 'cancelled'],
        'confirmed' => ['packed', 'cancelled'],
        'packed' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    /** @return string[] */
    public static function next(string $from): array
    {
        return self::MOVES[$from] ?? [];
    }

    public static function canMove(string $from, string $to): bool
    {
        return in_array($to, self::next($from), true);
    }

    public static function isFinal(string $status): bool
    {
        return self::next($status) === [] && isset(self::MOVES[$status]);
    }

    /** Cancelling an order that has already shipped needs a written reason. */
    public static function needsNote(string $from, string $to): bool
    {
        return $to === 'cancelled' && $from === 'shipped';
    }

    /** Customer and address text may be edited until the parcel leaves. */
    public static function canEditDetails(string $status): bool
    {
        return in_array($status, ['new', 'confirmed', 'packed'], true);
    }
}

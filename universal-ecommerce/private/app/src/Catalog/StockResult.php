<?php
declare(strict_types=1);

namespace App\Catalog;

/** Answer of Stock::reserve(). Not an exception: "not enough stock" is a normal outcome the caller handles. */
final class StockResult
{
    public const OK = 'ok';
    public const NOT_ENOUGH = 'not_enough_stock';
    public const NOT_FOUND = 'not_found';
    public const INVALID = 'invalid';

    public function __construct(
        public bool $ok,
        public string $code,
        public string $message,
        /** Quantity left after a successful change, or the quantity that was available on a failure (null when unknown). */
        public ?int $available = null,
    ) {
    }

    public static function ok(int $quantityAfter): self
    {
        return new self(true, self::OK, 'Stock updated.', $quantityAfter);
    }

    public static function fail(string $code, string $message, ?int $available = null): self
    {
        return new self(false, $code, $message, $available);
    }
}

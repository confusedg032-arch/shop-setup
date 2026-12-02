<?php
declare(strict_types=1);

namespace App\Notifications;

/** What a channel answers after one send attempt. */
final class SendResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $error,       // plain words for the owner; the engine redacts it again before saving
        public readonly bool $retryable,     // can trying again help?
        public readonly int $retryAfter      // seconds the other side asked us to wait (0 = no request)
    ) {
    }

    public static function ok(): self
    {
        return new self(true, '', false, 0);
    }

    public static function fail(string $error, bool $retryable, int $retryAfter = 0): self
    {
        return new self(false, $error, $retryable, max(0, $retryAfter));
    }
}

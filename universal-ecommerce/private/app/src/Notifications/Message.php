<?php
declare(strict_types=1);

namespace App\Notifications;

/** What the engine hands to a channel: a subject and plain text. Each channel formats it for itself (HTML escaping included). */
final class Message
{
    public function __construct(
        public readonly string $subject,
        public readonly string $text,
        public readonly string $event = '',   // set for real alerts; empty for a test message
        public readonly int $orderId = 0       // channels with a fixed template (WhatsApp) read the order fields from it
    )
    {
    }
}

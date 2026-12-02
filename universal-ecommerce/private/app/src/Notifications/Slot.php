<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * A channel that is one of several "slots" of the same route name (WhatsApp has one slot per owner number, so every number
 * gets its own outbox row and its own retries). occupied() is false for a slot with nothing in it, which then gets no row at all.
 */
interface Slot
{
    public function occupied(): bool;
}

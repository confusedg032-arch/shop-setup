<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * One way to reach the owner. Task 08 has Telegram and Email; task 09 adds WhatsApp and Messenger through this same interface.
 * To add one: implement this, register it in Runner::channels(), add its name to the "channels" list of the
 * notification_routes setting in config/settings.php.
 */
interface Channel
{
    /** Short machine name used in the outbox and in notification_routes, for example "telegram". */
    public function name(): string;

    /** Name shown to people, for example "Telegram". */
    public function label(): string;

    /** Switched on AND every required setting filled in. A channel that is not ready never sends. */
    public function isReady(): bool;

    /** One attempt. Must not throw for expected problems (bad token, network): return SendResult::fail with plain words. */
    public function send(Message $message): SendResult;

    /** Secret values this channel uses, so error texts can be cleaned before they are saved. */
    public function secrets(): array;
}

<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * One SMS gateway (foundation F3). An SMS add-on implements this and registers itself with
 * Registry::sms() from its wiring file.
 */
interface SmsProvider
{
    /** The name in the sms_provider setting, for example "bulksmsbd". */
    public function name(): string;

    /** Owner-facing name. */
    public function label(): string;

    /** Saved values that must never show up in a stored error message. @return string[] */
    public function secrets(): array;

    /** Send one text message. $phone is already normalised to 01XXXXXXXXX. */
    public function send(string $phone, string $text): ProviderResult;

    /** Check the saved settings by sending nothing. The test button calls this. */
    public function test(): ProviderResult;
}

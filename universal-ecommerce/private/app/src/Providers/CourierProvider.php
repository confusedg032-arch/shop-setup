<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * One parcel service (foundation F3). A courier add-on implements this and registers itself with
 * Registry::courier() from its wiring file; nothing else in the shop knows the service by name.
 */
interface CourierProvider
{
    /** The name in the courier_provider setting, for example "pathao". */
    public function name(): string;

    /** Owner-facing name, for example "Pathao". */
    public function label(): string;

    /** Saved values that must never show up in a stored error message. @return string[] */
    public function secrets(): array;

    /** Book one parcel for a saved order (the array OrderRepository::view() returns). */
    public function book(array $order): ProviderResult;

    /** Ask where a parcel is, by the consignment number this provider gave when booking. */
    public function track(string $consignment): ProviderResult;

    /** Check the saved settings without booking anything. The test button calls this. */
    public function test(): ProviderResult;
}

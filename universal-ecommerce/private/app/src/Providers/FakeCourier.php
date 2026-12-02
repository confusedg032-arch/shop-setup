<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * The test courier (foundation F3). It books nothing and calls nothing: it exists so the framework,
 * the test button and later add-ons have a working courier before a real one is written.
 */
final class FakeCourier implements CourierProvider
{
    public function __construct(private ProviderSettings $settings)
    {
    }

    public function name(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Test courier (no real parcel)';
    }

    public function secrets(): array
    {
        return array_values(array_filter([$this->settings->get('courier_api_key'), $this->settings->get('courier_api_secret')], static fn(string $v): bool => $v !== ''));
    }

    public function book(array $order): ProviderResult
    {
        $missing = $this->missing();
        if ($missing !== null) {
            return ProviderResult::fail($missing);
        }
        $number = (int) ($order['order_number'] ?? 0);
        if ($number <= 0) {
            return ProviderResult::fail('This order has no order number yet.');
        }
        return ProviderResult::ok('FAKE-' . $number, ['status' => 'booked']);
    }

    public function track(string $consignment): ProviderResult
    {
        if ($this->missing() !== null) {
            return ProviderResult::fail((string) $this->missing());
        }
        if (preg_match('/^FAKE-\d{1,12}$/D', $consignment) !== 1) {
            return ProviderResult::fail('The test courier does not know that consignment number.');
        }
        return ProviderResult::ok($consignment, ['status' => 'in_transit']);
    }

    public function test(): ProviderResult
    {
        $missing = $this->missing();
        return $missing === null ? ProviderResult::ok(null, ['status' => 'ready']) : ProviderResult::fail($missing);
    }

    private function missing(): ?string
    {
        if ($this->settings->get('courier_api_key') === '') {
            return 'The courier API key is missing. Fill it in under Settings, save, then test again.';
        }
        return null;
    }
}

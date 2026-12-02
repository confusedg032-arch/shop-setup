<?php
declare(strict_types=1);

namespace App\Providers;

use App\Orders\Phone;

/**
 * The test SMS gateway (foundation F3). It sends nothing: it exists so the framework, the test
 * button and later add-ons have a working gateway before a real one is written.
 */
final class FakeSms implements SmsProvider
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
        return 'Test SMS gateway (no message sent)';
    }

    public function secrets(): array
    {
        $v = $this->settings->get('sms_api_key');
        return $v === '' ? [] : [$v];
    }

    public function send(string $phone, string $text): ProviderResult
    {
        $missing = $this->missing();
        if ($missing !== null) {
            return ProviderResult::fail($missing);
        }
        if (Phone::normalize($phone) === null) {
            return ProviderResult::fail('That is not a phone number we can text.');
        }
        if (trim($text) === '') {
            return ProviderResult::fail('The message is empty.');
        }
        return ProviderResult::ok('FAKE-SMS-' . bin2hex(random_bytes(4)));
    }

    public function test(): ProviderResult
    {
        $missing = $this->missing();
        return $missing === null ? ProviderResult::ok(null, ['status' => 'ready']) : ProviderResult::fail($missing);
    }

    private function missing(): ?string
    {
        if ($this->settings->get('sms_api_key') === '') {
            return 'The SMS API key is missing. Fill it in under Settings, save, then test again.';
        }
        return null;
    }
}

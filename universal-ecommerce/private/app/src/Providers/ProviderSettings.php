<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\App;
use App\Core\Logger;
use App\Services\Settings;
use App\Settings\Registry as SettingsRegistry;
use App\Settings\SettingsService;

/**
 * Reads the `providers` settings group (foundation F3). Secret values are read here, on the server,
 * and are registered with the Logger so they cannot reach a log line.
 */
final class ProviderSettings
{
    public function __construct(private SettingsService $svc, private Settings $settings)
    {
    }

    public static function default(): self
    {
        return new self(SettingsService::make(), App::settings());
    }

    /** The chosen courier, or '' when none is set up. */
    public function courier(): string
    {
        return trim($this->svc->raw('courier_provider'));
    }

    /** The chosen SMS gateway, or '' when none is set up. */
    public function sms(): string
    {
        return trim($this->svc->raw('sms_provider'));
    }

    public function senderId(): string
    {
        return trim($this->svc->raw('sms_sender_id'));
    }

    /** One saved value. A secret is decrypted here and nowhere else. */
    public function get(string $key): string
    {
        $f = SettingsRegistry::load()->field($key);
        if ($f === null) {
            return '';
        }
        if ($f['secret']) {
            $v = (string) ($this->settings->get($key, '') ?? '');
            Logger::addSecret($v);
            return $v;
        }
        return (string) $this->svc->raw($key);
    }

    /** Every secret of the group, for cleaning an error before it is saved. @return string[] */
    public function secrets(): array
    {
        $out = [];
        foreach (SettingsRegistry::load()->fields('providers') as $key => $f) {
            if ($f['secret']) {
                $v = $this->get($key);
                if ($v !== '') {
                    $out[] = $v;
                }
            }
        }
        return $out;
    }
}

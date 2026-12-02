<?php
declare(strict_types=1);

namespace App\Payments;

use App\Core\App;
use App\Services\Settings;
use App\Settings\SettingsService;

/** Reads the `payments` settings group. Secrets are read here, on the server, and nowhere else. */
final class PaymentSettings
{
    public function __construct(private SettingsService $svc, private Settings $settings)
    {
    }

    public static function default(): self
    {
        return new self(SettingsService::make(), App::settings());
    }

    public function codEnabled(): bool
    {
        return $this->svc->typed('cod_enabled') === true;
    }

    public function codLabel(): string
    {
        $l = trim((string) $this->svc->typed('cod_label'));
        return $l === '' ? 'Cash on delivery' : $l;
    }

    public function bkashEnabled(): bool
    {
        return $this->svc->typed('bkash_enabled') === true;
    }

    /** 'manual' or 'gateway' */
    public function bkashMode(): string
    {
        return $this->svc->typed('bkash_mode') === 'gateway' ? 'gateway' : 'manual';
    }

    public function sandbox(): bool
    {
        return $this->svc->typed('bkash_sandbox') === true;
    }

    public function manualNumber(): string
    {
        return trim((string) $this->svc->typed('bkash_manual_number'));
    }

    public function manualNote(): string
    {
        return trim((string) $this->svc->typed('bkash_manual_note'));
    }

    /** @return array{app_key:string,app_secret:string,username:string,password:string} server side only */
    public function credentials(): array
    {
        $out = [];
        foreach (['app_key', 'app_secret', 'username', 'password'] as $k) {
            $out[$k] = (string) ($this->settings->get('bkash_' . $k, '') ?? '');
        }
        return $out;
    }

    public function credentialsComplete(): bool
    {
        foreach ($this->credentials() as $v) {
            if ($v === '') {
                return false;
            }
        }
        return true;
    }

    /** bKash can be offered at checkout: switched on and set up for the chosen mode. */
    public function bkashReady(): bool
    {
        if (!$this->bkashEnabled()) {
            return false;
        }
        return $this->bkashMode() === 'gateway' ? $this->credentialsComplete() : $this->manualNumber() !== '';
    }

    // ---- Nagad (task 11) ----

    public function nagadEnabled(): bool
    {
        return $this->svc->typed('nagad_enabled') === true;
    }

    /** 'manual' or 'gateway' */
    public function nagadMode(): string
    {
        return $this->svc->typed('nagad_mode') === 'gateway' ? 'gateway' : 'manual';
    }

    public function nagadSandbox(): bool
    {
        return $this->svc->typed('nagad_sandbox') === true;
    }

    public function nagadManualNumber(): string
    {
        return trim((string) $this->svc->typed('nagad_manual_number'));
    }

    public function nagadManualNote(): string
    {
        return trim((string) $this->svc->typed('nagad_manual_note'));
    }

    /** @return array{merchant_id:string,merchant_account:string,pg_public_key:string,private_key:string,sandbox:bool} server side only */
    public function nagadConfig(): array
    {
        $g = fn(string $k): string => (string) ($this->settings->get('nagad_' . $k, '') ?? '');
        return [
            'merchant_id' => $g('merchant_id'), 'merchant_account' => $g('merchant_account'),
            'pg_public_key' => $g('pg_public_key'), 'private_key' => $g('merchant_private_key'),
            'sandbox' => $this->nagadSandbox(),
        ];
    }

    public function nagadReady(): bool
    {
        if (!$this->nagadEnabled()) {
            return false;
        }
        if ($this->nagadMode() === 'manual') {
            return $this->nagadManualNumber() !== '';
        }
        $c = $this->nagadConfig();
        return $c['merchant_id'] !== '' && $c['merchant_account'] !== '' && $c['pg_public_key'] !== '' && $c['private_key'] !== '';
    }

    /**
     * What the storefront may show: label, mode and, for manual mode, the number and note. NEVER a secret.
     * @return list<array<string,string>>
     */
    public function publicMethods(): array
    {
        $out = [];
        if ($this->codEnabled()) {
            $out[] = ['id' => 'cod', 'label' => $this->codLabel(), 'mode' => 'none'];
        }
        if ($this->bkashReady()) {
            $m = ['id' => 'bkash', 'label' => 'bKash', 'mode' => $this->bkashMode()];
            if ($m['mode'] === 'manual') {
                $m['number'] = $this->manualNumber();
                $m['note'] = $this->manualNote();
            }
            $out[] = $m;
        }
        if ($this->nagadReady()) {
            $m = ['id' => 'nagad', 'label' => 'Nagad', 'mode' => $this->nagadMode()];
            if ($m['mode'] === 'manual') {
                $m['number'] = $this->nagadManualNumber();
                $m['note'] = $this->nagadManualNote();
            }
            $out[] = $m;
        }
        return $out;
    }
}

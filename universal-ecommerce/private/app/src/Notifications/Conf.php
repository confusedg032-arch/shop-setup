<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Core\App;
use App\Core\Logger;
use App\Settings\Registry;
use App\Settings\SettingsService;

/** Reads notification settings. Secrets come decrypted from the settings service (server side only) and are registered with the Logger. */
final class Conf
{
    /** @param (\Closure(string):string)|null $source tests give their own values */
    public function __construct(private ?\Closure $source = null)
    {
    }

    public function get(string $key): string
    {
        if ($this->source !== null) {
            return (string) ($this->source)($key);
        }
        $f = Registry::load()->field($key);
        if ($f === null) {
            return '';
        }
        if ($f['secret']) {
            $v = (string) (App::settings()->get($key, '') ?? '');
            Logger::addSecret($v);
            return $v;
        }
        return SettingsService::make()->raw($key);
    }

    public function on(string $key): bool
    {
        return $this->get($key) === '1';
    }
}

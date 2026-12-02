<?php
declare(strict_types=1);

namespace App\Settings;

use App\Core\App;
use App\Orders\Money;
use App\Services\Settings;

/**
 * Everything about the registry-driven settings: describe for the admin, validate, save, public read.
 * Secrets are never read here (only is_set is asked of the settings service), so nothing secret can leave through this class.
 */
final class SettingsService
{
    public function __construct(private Settings $settings, private Registry $registry)
    {
    }

    public static function make(): self
    {
        return new self(App::settings(), Registry::load());
    }

    public function registry(): Registry
    {
        return $this->registry;
    }

    // ---- reading ----------------------------------------------------------------------------------------------

    /** The stored text for a non-secret key, or the registry default. */
    public function raw(string $key): string
    {
        $f = $this->registry->field($key);
        if ($f === null) {
            throw new \InvalidArgumentException("Unknown setting: $key");
        }
        if ($f['secret']) {
            throw new \LogicException("Setting $key is a secret and cannot be read through the registry.");
        }
        return $this->settings->get($key, $f['default']) ?? $f['default'];
    }

    /** The value as the right PHP type: bool, int, array (rows), array|null (image) or string. */
    public function typed(string $key): bool|int|array|string|null
    {
        $f = $this->registry->field($key);
        $raw = $this->raw($key);
        return match ($f['type']) {
            'bool' => $raw === '1',
            'int' => (int) $raw,
            'rows' => $this->decodeRows($raw),
            'routes' => $this->decodeRoutes($raw),
            'image' => $this->decodeImage($raw),
            default => $raw,
        };
    }

    /** One group with its fields, current values and what the form needs. Secrets: only is_set. */
    public function describeGroup(string $group): array
    {
        $g = $this->registry->group($group);
        $fields = [];
        foreach ($this->registry->fields($group) as $key => $f) {
            $d = [
                'key' => $key,
                'label' => $f['label'],
                'help' => $f['help'],
                'type' => $f['type'],
                'required' => !empty($f['required']),
                'readonly' => $f['readonly'],
            ];
            foreach (['min', 'max', 'max_rows'] as $opt) {
                if (isset($f[$opt])) {
                    $d[$opt] = $f[$opt];
                }
            }
            if ($f['type'] === 'choice') {
                $d['choices'] = array_map(static fn($v, $l): array => ['value' => (string) $v, 'label' => (string) $l], array_keys($f['choices']), array_values($f['choices']));
            }
            if ($f['type'] === 'routes') {
                $d['events'] = array_map(static fn($k, $l): array => ['key' => (string) $k, 'label' => (string) $l], array_keys($f['events']), array_values($f['events']));
                $d['channels'] = array_map(static fn($k, $l): array => ['key' => (string) $k, 'label' => (string) $l], array_keys($f['channels']), array_values($f['channels']));
            }
            if ($f['type'] === 'rows') {
                $d['columns'] = array_map(static fn($k, $c): array => ['key' => $k, 'label' => (string) $c['label'], 'type' => (string) $c['type'], 'help' => (string) ($c['help'] ?? ''), 'max' => $c['max'] ?? null], array_keys($f['columns']), array_values($f['columns']));
            }
            if ($f['secret']) {
                $d['is_set'] = $this->settings->masked($key)['is_set'];
            } else {
                $d['value'] = $this->typed($key);
            }
            $fields[] = $d;
        }
        return ['key' => $group, 'label' => $g['label'], 'help' => (string) ($g['help'] ?? ''), 'fields' => $fields];
    }

    /** @param callable(string):bool $can does the signed-in person hold this permission? */
    public function describeAll(callable $can): array
    {
        $out = [];
        foreach ($this->registry->groups() as $name => $g) {
            if ($can($g['permission'])) {
                $out[] = $this->describeGroup($name);
            }
        }
        return $out;
    }

    /** What the admin screens need everywhere. */
    public function config(): array
    {
        $name = trim($this->raw('shop_name'));
        $tz = $this->raw('shop_timezone');
        $zones = array_map('strval', array_keys($this->registry->field('shop_timezone')['choices']));
        return [
            'shop_name' => $name !== '' ? $name : 'Shop',
            'shop_timezone' => in_array($tz, $zones, true) ? $tz : 'Asia/Dhaka',
            'currency' => 'BDT',
        ];
    }

    /**
     * For the storefront (task 06 and later). Only fields marked public, never a secret (checked again here), and a field with
     * public_when only while its switch is on. Logo is {path,width,height} with the path relative to /uploads/, or null.
     */
    public function publicSettings(): array
    {
        $out = [];
        foreach ($this->registry->fields() as $key => $f) {
            if (!$f['public'] || $f['secret']) {
                continue;
            }
            if (!empty($f['public_when']) && !$this->typed($f['public_when'])) {
                continue;
            }
            $out[$key] = $this->typed($key);
        }
        return $out;
    }

    // ---- writing ----------------------------------------------------------------------------------------------

    /**
     * Check everything first. Returns [clean, clearKeys, errors]. clean = key => stored text for fields that should be written.
     * A secret sent empty is skipped (keep the saved value). Nothing is written here.
     * @return array{0:array<string,string>,1:string[],2:array<string,string>}
     */
    public function validateGroup(string $group, mixed $values, mixed $clearSecrets): array
    {
        $fields = $this->registry->fields($group);
        $clean = [];
        $errors = [];
        if (!is_array($values) || ($values !== [] && array_is_list($values))) {
            return [[], [], ['values' => 'Send the settings as an object of key and value.']];
        }
        foreach ($values as $key => $v) {
            $key = (string) $key;
            $f = $fields[$key] ?? null;
            if ($f === null) {
                $errors[$key] = 'This setting does not exist in this group.';
                continue;
            }
            if ($f['readonly']) {
                $errors[$key] = 'This one cannot be changed here. Use its own button.';
                continue;
            }
            if ($f['secret'] && ($v === '' || $v === null)) {
                continue; // empty secret = keep what is saved
            }
            [$stored, $e] = FieldValidator::check($f, $v);
            if ($e) {
                foreach ($e as $path => $msg) {
                    $errors[$path === '' ? $key : $key . '.' . $path] = $msg;
                }
                continue;
            }
            $clean[$key] = $stored;
        }

        $clear = [];
        if ($clearSecrets !== null && (!is_array($clearSecrets) || !array_is_list($clearSecrets))) {
            $errors['clear_secrets'] = 'Send a list of setting keys.';
        } else {
            foreach ((array) $clearSecrets as $key) {
                $f = is_string($key) ? ($fields[$key] ?? null) : null;
                if ($f === null || !$f['secret']) {
                    $errors['clear_secrets'] = 'Only a saved secret of this group can be cleared.';
                } elseif (isset($clean[$key])) {
                    $errors[$key] = 'Send a new value or clear it, not both.';
                } else {
                    $clear[] = $key;
                }
            }
        }
        return [$clean, array_values(array_unique($clear)), $errors];
    }

    /**
     * Write validated values in one transaction. Returns the keys that really changed (keys only, never values, so it is safe for the audit log).
     * @param array<string,string> $clean
     * @param string[] $clearKeys
     * @return string[]
     */
    public function apply(string $group, array $clean, array $clearKeys, ?int $userId): array
    {
        $write = [];
        $secretKeys = [];
        $changed = [];
        foreach ($clean as $key => $stored) {
            $f = $this->registry->field($key);
            if ($f['secret']) {
                $write[$key] = $stored;
                $secretKeys[] = $key;
                $changed[] = $key;
            } elseif (!$this->same($f, $this->raw($key), $stored)) {
                $write[$key] = $stored;
                $changed[] = $key;
            }
        }
        foreach ($clearKeys as $key) {
            if ($this->settings->masked($key)['is_set']) {
                $write[$key] = '';
                $secretKeys[] = $key;
                $changed[] = $key;
            }
        }
        if ($write) {
            $this->settings->setMany($write, $group, $secretKeys, $userId);
        }
        return $changed;
    }

    // ---- logo (the image type is written only by the upload routes) -------------------------------------------

    /** @return array{path:string,width:int,height:int}|null */
    public function logo(): ?array
    {
        return $this->decodeImage($this->raw('shop_logo'));
    }

    public function setLogo(array $info, ?int $userId): void
    {
        $json = (string) json_encode(['path' => $info['path'], 'width' => (int) $info['width'], 'height' => (int) $info['height']]);
        $this->settings->set('shop_logo', $json, false, 'shop', $userId);
    }

    public function clearLogo(?int $userId): void
    {
        $this->settings->set('shop_logo', '', false, 'shop', $userId);
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    private function same(array $f, string $current, string $new): bool
    {
        if ($f['type'] === 'money') {
            return ($current === '' && $new === '') || ($current !== '' && $new !== '' && Money::cents($current) === Money::cents($new));
        }
        if ($f['type'] === 'rows') {
            return $this->decodeRows($current) === $this->decodeRows($new);
        }
        if ($f['type'] === 'routes') {
            return $this->decodeRoutes($current) === $this->decodeRoutes($new);
        }
        return $current === $new;
    }

    private function decodeRows(string $raw): array
    {
        $d = json_decode($raw, true);
        return is_array($d) && array_is_list($d) ? $d : [];
    }

    /** @return array<string,string[]> event => channels */
    private function decodeRoutes(string $raw): array
    {
        $d = json_decode($raw, true);
        return is_array($d) && !array_is_list($d) ? $d : [];
    }

    private function decodeImage(string $raw): ?array
    {
        $d = $raw === '' ? null : json_decode($raw, true);
        if (!is_array($d) || !isset($d['path']) || !is_string($d['path'])) {
            return null;
        }
        return ['path' => $d['path'], 'width' => (int) ($d['width'] ?? 0), 'height' => (int) ($d['height'] ?? 0)];
    }
}

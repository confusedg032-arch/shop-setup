<?php
declare(strict_types=1);

namespace App\Settings;

/**
 * Reads config/settings.php, checks it once and answers lookups. No database here.
 * A broken registry (unknown group, secret marked public, ...) throws LogicException at load time, so a typo is caught by the tests, not by a customer.
 */
final class Registry
{
    public const TYPES = ['text', 'textarea', 'int', 'money', 'bool', 'choice', 'email', 'phone', 'url', 'secret', 'rows', 'image', 'emails', 'phones', 'routes', 'color', 'link', 'json'];

    private static ?self $shared = null;

    /** @var array<string,array> */
    private array $groups = [];
    /** @var array<string,array> */
    private array $fields = [];

    public function __construct(?array $config = null)
    {
        $config ??= require APP_PATH . '/config/settings.php';
        $groups = $config['groups'] ?? [];
        uasort($groups, static fn(array $a, array $b): int => ($a['order'] ?? 100) <=> ($b['order'] ?? 100));
        foreach ($groups as $name => $g) {
            if (!is_string($name) || !preg_match('/^[a-z]+$/D', $name) || empty($g['label']) || empty($g['permission'])) {
                throw new \LogicException("Settings registry: group \"$name\" needs a lower-case name, a label and a permission.");
            }
            $this->groups[$name] = $g;
        }
        foreach (($config['fields'] ?? []) as $key => $f) {
            $this->fields[$key] = $this->checkField((string) $key, $f);
        }
        foreach ($this->fields as $key => $f) {
            if (!empty($f['public_when'])) {
                $w = $this->fields[$f['public_when']] ?? null;
                if ($w === null || $w['type'] !== 'bool') {
                    throw new \LogicException("Settings registry: \"$key\" has public_when pointing at \"{$f['public_when']}\", which is not an on/off setting.");
                }
            }
        }
    }

    public static function load(): self
    {
        return self::$shared ??= new self();
    }

    /** @return array<string,array> */
    public function groups(): array
    {
        return $this->groups;
    }

    public function groupExists(string $group): bool
    {
        return isset($this->groups[$group]);
    }

    public function group(string $group): array
    {
        return $this->groups[$group];
    }

    /** @return array<string,array> key => field definition, in registry order */
    public function fields(?string $group = null): array
    {
        if ($group === null) {
            return $this->fields;
        }
        return array_filter($this->fields, static fn(array $f): bool => $f['group'] === $group);
    }

    public function field(string $key): ?array
    {
        return $this->fields[$key] ?? null;
    }

    /** The permission needed to change one setting: its own, else its group's. */
    public function permissionOf(string $key): string
    {
        $f = $this->fields[$key];
        return $f['permission'] ?? $this->groups[$f['group']]['permission'];
    }

    private function checkField(string $key, mixed $f): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $key) || !is_array($f)) {
            throw new \LogicException("Settings registry: bad key \"$key\" (lower-case letters, digits and _ only).");
        }
        foreach (['group', 'label', 'type'] as $need) {
            if (empty($f[$need]) || !is_string($f[$need])) {
                throw new \LogicException("Settings registry: \"$key\" is missing \"$need\".");
            }
        }
        if (!isset($this->groups[$f['group']])) {
            throw new \LogicException("Settings registry: \"$key\" uses the unknown group \"{$f['group']}\".");
        }
        if (!in_array($f['type'], self::TYPES, true)) {
            throw new \LogicException("Settings registry: \"$key\" has the unknown type \"{$f['type']}\".");
        }
        $f['key'] = $key;
        $f['secret'] = $f['type'] === 'secret' || !empty($f['secret']);
        $f['public'] = !empty($f['public']);
        $f['readonly'] = !empty($f['readonly']) || $f['type'] === 'image';
        $f['default'] = (string) ($f['default'] ?? '');
        $f['help'] = (string) ($f['help'] ?? '');
        if ($f['secret'] && $f['public']) {
            throw new \LogicException("Settings registry: \"$key\" is a secret and cannot be public.");
        }
        if ($f['type'] === 'choice' && (empty($f['choices']) || !is_array($f['choices']))) {
            throw new \LogicException("Settings registry: \"$key\" is a choice without choices.");
        }
        if ($f['type'] === 'rows' && (empty($f['columns']) || !is_array($f['columns']))) {
            throw new \LogicException("Settings registry: \"$key\" is a list of rows without columns.");
        }
        if ($f['type'] === 'routes' && (empty($f['events']) || empty($f['channels']))) {
            throw new \LogicException("Settings registry: \"$key\" is a routes setting without events or channels.");
        }
        return $f;
    }
}

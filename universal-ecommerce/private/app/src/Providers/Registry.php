<?php
declare(strict_types=1);

namespace App\Providers;

/**
 * The list of couriers and SMS gateways this shop knows how to talk to.
 *
 * Providers register by name, so an add-on booted twice replaces its own entry instead of doubling it.
 * A factory receives the settings reader, which is the only way a provider gets its keys.
 */
final class Registry
{
    /** @var array<string, \Closure(ProviderSettings): CourierProvider> */
    private static array $couriers = [];
    /** @var array<string, \Closure(ProviderSettings): SmsProvider> */
    private static array $sms = [];

    /** @param \Closure(ProviderSettings): CourierProvider $factory */
    public static function courier(string $name, \Closure $factory): void
    {
        self::add(self::$couriers, $name, $factory);
    }

    /** @param \Closure(ProviderSettings): SmsProvider $factory */
    public static function sms(string $name, \Closure $factory): void
    {
        self::add(self::$sms, $name, $factory);
    }

    /** @return string[] */
    public static function courierNames(): array
    {
        return array_keys(self::$couriers);
    }

    /** @return string[] */
    public static function smsNames(): array
    {
        return array_keys(self::$sms);
    }

    public static function courierInstance(string $name, ProviderSettings $settings): ?CourierProvider
    {
        $factory = self::$couriers[$name] ?? null;
        return $factory === null ? null : $factory($settings);
    }

    public static function smsInstance(string $name, ProviderSettings $settings): ?SmsProvider
    {
        $factory = self::$sms[$name] ?? null;
        return $factory === null ? null : $factory($settings);
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$couriers = [];
        self::$sms = [];
    }

    /** @param array<string, \Closure> $bag */
    private static function add(array &$bag, string $name, \Closure $factory): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $name) !== 1) {
            throw new \InvalidArgumentException("A provider name is lower-case letters, digits and _ (max 40): \"$name\".");
        }
        $bag[$name] = $factory;
    }
}

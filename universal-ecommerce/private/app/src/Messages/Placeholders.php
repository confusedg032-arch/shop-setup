<?php
declare(strict_types=1);

namespace App\Messages;

/**
 * The words a customer message may fill in (foundation F4).
 *
 * One catalog, so the admin form, the save-time check and the renderer can never disagree about what
 * "{order_no}" means. A template that uses anything else is refused when it is saved.
 */
final class Placeholders
{
    /** name => [label, sample]. The sample fills the preview and is never sent to anyone. */
    public const ALL = [
        'name' => ['label' => 'Customer name', 'sample' => 'Rahim Uddin'],
        'first_name' => ['label' => 'Customer first name', 'sample' => 'Rahim'],
        'order_no' => ['label' => 'Order number', 'sample' => '1001'],
        'total' => ['label' => 'Order total', 'sample' => 'BDT 1,260.00'],
        'status' => ['label' => 'Order status', 'sample' => 'confirmed'],
        'courier' => ['label' => 'Courier name', 'sample' => 'Test courier'],
        'tracking_link' => ['label' => 'Parcel tracking link', 'sample' => 'https://shop.example/track/FAKE-1001'],
        'item_count' => ['label' => 'Number of items', 'sample' => '2'],
        'cart_link' => ['label' => 'Cart link', 'sample' => 'https://shop.example/cart'],
        'product_name' => ['label' => 'Product name', 'sample' => 'Cotton Panjabi'],
        'product_link' => ['label' => 'Product link', 'sample' => 'https://shop.example/product/panjabi'],
        'shop_name' => ['label' => 'Shop name', 'sample' => 'Example Shop'],
        'shop_phone' => ['label' => 'Shop phone', 'sample' => '01712345678'],
        'code' => ['label' => 'One-time code', 'sample' => '418203'],
        'minutes' => ['label' => 'Minutes the code works', 'sample' => '5'],
    ];

    public static function has(string $name): bool
    {
        return isset(self::ALL[$name]);
    }

    /** @return string[] */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    /** Every placeholder with its sample value, for a preview. @return array<string,string> */
    public static function samples(): array
    {
        return array_map(static fn(array $p): string => $p['sample'], self::ALL);
    }

    /** For the preview endpoint. */
    public static function describe(): array
    {
        return array_map(
            static fn(string $name, array $p): array => ['name' => $name, 'label' => $p['label'], 'sample' => $p['sample']],
            array_keys(self::ALL),
            array_values(self::ALL)
        );
    }

    /**
     * A settings pattern that accepts plain words and only these placeholders.
     * A lone brace or { name } with spaces is refused too, so a saved message never reaches a customer half-filled.
     * @param string[] $allowed
     */
    public static function pattern(array $allowed): string
    {
        $names = implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), $allowed));
        return '/^(?:[^{}]|\{(?:' . $names . ')\})*$/Du';
    }
}

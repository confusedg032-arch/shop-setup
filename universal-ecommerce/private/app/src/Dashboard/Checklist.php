<?php
declare(strict_types=1);

namespace App\Dashboard;

use App\Orders\Money;

/**
 * "Getting started": what is still missing before the shop is ready. Pure: it is given the stored settings and two facts about the
 * catalogue, so it is easy to test. The answer carries keys and addresses only; the words live in the admin (src/strings.js).
 * An address is null when the signed-in person may not open that page (then the screen says to ask the owner).
 */
final class Checklist
{
    /** Settings the checklist reads. All are plain (never secret). */
    public const SETTING_KEYS = [
        'shop_name', 'shop_email', 'shop_logo', 'delivery_charge_default', 'delivery_free_over', 'delivery_areas',
        'chat_whatsapp_url', 'chat_messenger_url', 'telegram_enabled', 'smtp_enabled', 'wa_enabled', 'fb_enabled',
        'cod_enabled', 'bkash_enabled', 'nagad_enabled',
    ];

    /** key => [admin address, permission needed to open it] */
    private const PAGES = [
        'shop_name' => ['/settings', 'settings.manage'],
        'delivery' => ['/settings', 'settings.manage'],
        'published_product' => ['/products/new', 'products.manage'],
        'product_photo' => ['/products', 'products.manage'],
        'payment_method' => ['/payments', 'payments.settings'],
        'alert_channel' => ['/notifications', 'notifications.settings'],
        'chat_links' => ['/chat-links', 'chat.settings'],
        'logo' => ['/settings', 'settings.manage'],
        'owner_email' => ['/settings', 'settings.manage'],
    ];

    /**
     * @param array<string,string> $s stored settings by key (a missing key means "never saved")
     * @param bool $hasPublished at least one published product that is not deleted
     * @param bool $hasPhoto at least one photo on a product that is not deleted
     * @param string[] $permissions what the signed-in person may do
     * @return array{complete:bool,done:int,total:int,items:array<int,array{key:string,done:bool,href:?string}>}
     */
    public static function build(array $s, bool $hasPublished, bool $hasPhoto, array $permissions): array
    {
        $text = static fn(string $k): string => trim((string) ($s[$k] ?? ''));
        $on = static fn(string $k): bool => ($s[$k] ?? '') === '1';

        $areas = json_decode($text('delivery_areas') ?: '[]', true);
        $hasAreas = is_array($areas) && $areas !== [];
        $logo = json_decode($text('shop_logo') ?: 'null', true);

        // Payment: cash on delivery is built in and always accepted until a payment page adds on/off switches.
        // As soon as any of these switches exists as a setting, at least one of them has to be on.
        $switches = array_values(array_filter(['cod_enabled', 'bkash_enabled', 'nagad_enabled'], static fn(string $k): bool => array_key_exists($k, $s)));
        $payment = $switches === [] ? true : (bool) array_filter($switches, $on);

        $done = [
            'shop_name' => $text('shop_name') !== '',
            // 0 is a real choice (free delivery), so a stored 0 does not count: add one area with charge 0 for free delivery.
            'delivery' => ((Money::cents($text('delivery_charge_default')) ?? 0) > 0) || $hasAreas || $text('delivery_free_over') !== '',
            'published_product' => $hasPublished,
            'product_photo' => $hasPhoto,
            'payment_method' => $payment,
            'alert_channel' => $on('telegram_enabled') || $on('smtp_enabled') || $on('wa_enabled') || $on('fb_enabled'),
            'chat_links' => $text('chat_whatsapp_url') !== '' || $text('chat_messenger_url') !== '',
            'logo' => is_array($logo) && !empty($logo['path']),
            'owner_email' => $text('shop_email') !== '',
        ];

        $items = [];
        foreach (self::PAGES as $key => [$href, $permission]) {
            $items[] = ['key' => $key, 'done' => $done[$key], 'href' => self::can($permissions, $permission) ? $href : null];
        }
        $count = count(array_filter($done));
        return ['complete' => $count === count($done), 'done' => $count, 'total' => count($done), 'items' => $items];
    }

    /** @param string[] $permissions */
    public static function can(array $permissions, string $permission): bool
    {
        return in_array($permission, $permissions, true);
    }
}

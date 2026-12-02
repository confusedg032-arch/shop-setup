<?php
declare(strict_types=1);

namespace App\Auth;

final class Audit
{
    public const LOGIN_SUCCESS = 'login_success';
    public const LOGIN_FAILURE = 'login_failure';
    public const LOGIN_LOCKOUT = 'login_lockout';
    public const LOGOUT = 'logout';
    public const PASSWORD_CHANGE = 'password_change';
    public const USER_CREATED = 'user_created';
    public const USER_CHANGED = 'user_changed';
    public const USER_DEACTIVATED = 'user_deactivated';
    public const PASSWORD_RESET = 'user_password_reset';
    // task 04: catalog
    public const PRODUCT_CREATED = 'product_created';
    public const PRODUCT_CHANGED = 'product_changed';
    public const PRODUCT_DELETED = 'product_deleted';
    public const CATEGORY_CREATED = 'category_created';
    public const CATEGORY_CHANGED = 'category_changed';
    public const CATEGORY_DELETED = 'category_deleted';
    public const STOCK_ADJUSTED = 'stock_adjusted';
    // task 07: settings (detail holds the group and the changed KEYS, never values)
    public const SETTINGS_CHANGED = 'settings_changed';
    // task 08
    public const NOTIFICATION_TEST = 'notification_test';
    public const NOTIFICATION_RETRY = 'notification_retry';
    // task 09
    public const MESSENGER_OWNER_CHOSEN = 'messenger_owner_chosen';
    // task 06: coupons
    public const COUPON_CREATED = 'coupon_created';
    public const COUPON_CHANGED = 'coupon_changed';
    public const COUPON_DELETED = 'coupon_deleted';
    public const COUPON_ACTIVATED = 'coupon_activated';
    public const COUPON_DEACTIVATED = 'coupon_deactivated';
    // task 12: appearance (details hold pack ids, setting keys and counts, never free text)
    public const APPEARANCE_PACK_CHANGED = 'appearance_pack_changed';
    public const APPEARANCE_OVERRIDES_CHANGED = 'appearance_overrides_changed';
    public const MENUS_SAVED = 'menus_saved';
    // the 11-axis storefront look (details hold axis values and colour KEYS, never typed hex values)
    public const STOREFRONT_LOOK_CHANGED = 'storefront_look_changed';
    // task 10: payments (details hold ids and amounts, never reasons or tokens)
    public const PAYMENT_REFUNDED = 'payment_refunded';
    public const BKASH_TEST = 'bkash_test';
    public const NAGAD_TEST = 'nagad_test'; // task 11

    /** $detail must be short and free of passwords, hashes and tokens. */
    public static function log(string $action, ?int $userId, string $detail = ''): void
    {
        try {
            $now = gmdate('Y-m-d H:i:s');
            $st = Bridge::db()->prepare(
                'INSERT INTO audit_log (user_id, action, detail, ip_address, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$userId, $action, mb_substr($detail, 0, 255), Http::ip(), $now, $now]);
        } catch (\Throwable $e) {
            Bridge::log('error', 'audit write failed for action ' . $action);
        }
    }
}

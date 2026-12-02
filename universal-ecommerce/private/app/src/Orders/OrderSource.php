<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\Env;

/**
 * Order source and device facts (foundation task F2).
 *
 * The checkout sends what it knows about where the buyer came from:
 *   'source' => ['channel' => 'landing', 'utm_source' => 'facebook', 'utm_medium' => 'cpc',
 *                'utm_campaign' => 'eid-2026', 'referrer' => 'https://example.com/ads'],
 *   'user_agent' => $_SERVER['HTTP_USER_AGENT'],
 * and the order keeps it. Everything here is optional: a clean order with no tracking is a
 * storefront order, and nothing is ever guessed from an empty field.
 */
final class OrderSource
{
    public const DEFAULT_CHANNEL = 'storefront';

    /** Channels the shop knows. An unknown one becomes the default instead of a validation error. */
    public const CHANNELS = ['storefront', 'landing', 'admin', 'api'];

    /**
     * The cleaned tracking facts, ready for the INSERT.
     *
     * @return array{channel: string, utm_source: ?string, utm_medium: ?string, utm_campaign: ?string, referrer: ?string, user_agent: ?string}
     */
    public static function clean(array $in): array
    {
        $s = is_array($in['source'] ?? null) ? $in['source'] : [];
        $channel = strtolower((string) self::text($s['channel'] ?? null, 20));

        return [
            'channel' => in_array($channel, self::CHANNELS, true) ? $channel : self::DEFAULT_CHANNEL,
            'utm_source' => self::text($s['utm_source'] ?? null, 100),
            'utm_medium' => self::text($s['utm_medium'] ?? null, 100),
            'utm_campaign' => self::text($s['utm_campaign'] ?? null, 100),
            'referrer' => self::referrer($s['referrer'] ?? null),
            'user_agent' => self::text($in['user_agent'] ?? null, 500),
        ];
    }

    /**
     * Which family of device sent the order, read from the user agent.
     * Deliberately coarse: the shield needs to spot bots, and people need phone, tablet or desktop.
     */
    public static function device(?string $ua): string
    {
        $ua = strtolower(trim((string) $ua));
        if ($ua === '') {
            return 'unknown';
        }
        foreach (['bot', 'crawler', 'spider', 'slurp', 'curl/', 'wget', 'python-requests', 'headless', 'facebookexternalhit'] as $needle) {
            if (str_contains($ua, $needle)) {
                return 'bot';
            }
        }
        if (preg_match('/ipad|tablet|playbook|silk|android(?!.*mobile)/', $ua) === 1) {
            return 'tablet';
        }
        if (str_contains($ua, 'mobile') || preg_match('/iphone|ipod|android|blackberry|opera mini|iemobile/', $ua) === 1) {
            return 'phone';
        }
        return 'desktop';
    }

    /**
     * HMAC of the address under APP_KEY. Stable for the same visitor, useless to anyone who
     * cannot read the key, and different from orders.ip_address already on the row.
     */
    public static function ipHash(?string $ip): ?string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return null;
        }
        return hash_hmac('sha256', $ip, (string) Env::get('APP_KEY'));
    }

    /** Trimmed, control characters flattened, cut to the column size. Empty becomes null. */
    private static function text(mixed $v, int $max): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Only a real web address is a referrer; anything else is dropped rather than stored. */
    private static function referrer(mixed $v): ?string
    {
        $v = self::text($v, 500);
        return $v !== null && preg_match('#^https?://#i', $v) === 1 ? $v : null;
    }
}

<?php
declare(strict_types=1);

namespace App\Appearance;

/** A link the owner types for a menu or the announcement bar: a path on this shop (/...) or an https:// address. Nothing else. */
final class Address
{
    public const MAX = 300;

    /** @return ?string null when the link is fine, else a message that says what to do */
    public static function check(mixed $v): ?string
    {
        if (!is_string($v) || $v === '') {
            return 'Enter a link.';
        }
        if (strlen($v) > self::MAX) {
            return 'This link is too long (at most ' . self::MAX . ' characters).';
        }
        // printable ASCII only, and none of the characters that can break out of an attribute or a script
        if (preg_match('/[^\x21-\x7E]/', $v) === 1 || preg_match('/[\\\\"<>`^{}|]/', $v) === 1) {
            return 'This link has spaces or characters that are not allowed. Copy it again from the browser address bar.';
        }
        if ($v[0] === '/') {
            return ($v[1] ?? '') === '/'
                ? 'A link that starts with // is not allowed. Use / for a page on this shop or https:// for another site.'
                : null;
        }
        if (preg_match('~^https://~i', $v) !== 1) {
            return 'The link must start with / (a page on this shop) or https:// (another site). Links like http:, javascript: and data: are not allowed.';
        }
        $p = parse_url($v);
        $host = is_array($p) ? strtolower((string) ($p['host'] ?? '')) : '';
        if ($p === false || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || $host === '' || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1) {
            return 'This is not a valid link. Copy it again from the browser address bar.';
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return 'Remove the user name or password from the link.';
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return 'Remove the port number from the link.';
        }
        return null;
    }
}

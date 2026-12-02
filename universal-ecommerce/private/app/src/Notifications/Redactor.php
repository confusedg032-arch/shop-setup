<?php
declare(strict_types=1);

namespace App\Notifications;

/** Cleans text before it is saved or shown: no tokens, passwords or URLs with secrets. Always used for error messages. */
final class Redactor
{
    /** @param string[] $secrets exact secret values to remove */
    public static function clean(string $text, array $secrets = [], int $max = 240): string
    {
        foreach ($secrets as $s) {
            if (is_string($s) && strlen($s) >= 4) {
                $text = str_replace($s, '[hidden]', $text);
            }
        }
        // bot tokens (123456:ABC...) in any form
        $text = (string) preg_replace('/(?:bot)?\d{5,}:[A-Za-z0-9_-]{16,}/i', '[hidden]', $text);
        // Meta access tokens (they start with EAA) and any Bearer value
        $text = (string) preg_replace('/\\bEAA[A-Za-z0-9]{12,}/', '[hidden]', $text);
        $text = (string) preg_replace('/\\bBearer\\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer [hidden]', $text);
        // any URL: keep the host only, the path and query may hold a token
        $text = (string) preg_replace('~(https?://[^/\s"\'<>]+)[^\s"\'<>]*~i', '$1/…', $text);
        // key=value or key: value for secret-looking names
        $text = (string) preg_replace('/\b(pass(?:word|wd)?|token|secret|api[_-]?key|authorization)\b(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|\S+)/i', '$1$2[hidden]', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}

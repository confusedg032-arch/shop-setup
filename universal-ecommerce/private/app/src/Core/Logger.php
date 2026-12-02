<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Daily log files: private/storage/logs/app-YYYY-MM-DD.log (UTC). Levels: error, warning, info.
 * Everything is redacted before it is written (see redact()). Files older than 14 days are deleted.
 */
final class Logger
{
    private const KEEP_DAYS = 14;
    private const SENSITIVE_KEY = '/pass(word|wd)?$|^pwd|token|secret|api[_-]?key|app[_-]?key|authorization|cookie|card|wallet|cvv|cvc|otp|signature|credential|private/i';

    private static ?string $dir = null;
    private static bool $cleaned = false;
    /** @var array<string,true> */
    private static array $secrets = [];

    public static function configure(string $dir): void
    {
        self::$dir = rtrim($dir, '/\\');
        self::$cleaned = false;
    }

    /** Remember a secret value so it is removed from any later log line. */
    public static function addSecret(string $value): void
    {
        if (strlen($value) >= 4) {
            self::$secrets[$value] = true;
        }
    }

    public static function error(string $msg, array $ctx = []): void { self::write('error', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::write('warning', $msg, $ctx); }
    public static function info(string $msg, array $ctx = []): void { self::write('info', $msg, $ctx); }

    private static function write(string $level, string $msg, array $ctx): void
    {
        $dir = self::$dir ?? (defined('PRIVATE_PATH') ? PRIVATE_PATH . '/storage/logs' : null);
        if ($dir === null) {
            return;
        }
        $rid = App::requestId();
        $line = sprintf(
            "[%s] %s %s %s%s\n",
            gmdate('Y-m-d H:i:s'),
            strtoupper($level),
            $rid,
            str_replace(["\r", "\n"], ' ', (string) self::redact($msg)),
            $ctx ? ' ' . json_encode(self::redact($ctx), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : ''
        );
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (@file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('shop: could not write to the log folder');
            return;
        }
        if (!self::$cleaned) {
            self::$cleaned = true;
            self::cleanOld($dir);
        }
    }

    private static function cleanOld(string $dir): void
    {
        $limit = gmdate('Y-m-d', time() - self::KEEP_DAYS * 86400);
        foreach (glob($dir . '/app-*.log') ?: [] as $file) {
            if (preg_match('/app-(\d{4}-\d{2}-\d{2})\.log$/', $file, $m) && $m[1] < $limit) {
                @unlink($file);
            }
        }
    }

    /** Remove passwords, tokens, keys, wallet/card numbers and known secret values from any string or array. */
    public static function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && preg_match(self::SENSITIVE_KEY, $key)) {
            return '[REDACTED]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::redact($v, is_string($k) ? $k : null);
            }
            return $out;
        }
        if ($value instanceof \Throwable) {
            return self::redact($value::class . ': ' . $value->getMessage());
        }
        if (!is_string($value)) {
            return is_scalar($value) || $value === null ? $value : '[object]';
        }
        foreach (array_keys(self::$secrets) as $secret) {
            $value = str_replace((string) $secret, '[REDACTED]', $value);
        }
        $value = preg_replace('/enc:v\d+:[A-Za-z0-9+\/=]+/', '[REDACTED]', $value);
        $value = preg_replace('/\b(password|passwd|pwd|token|secret|api[_-]?key|app[_-]?key|authorization|bearer)\b(\s*[=:]\s*|\s+)("[^"]*"|\'[^\']*\'|\S+)/i', '$1$2[REDACTED]', $value);
        $value = preg_replace('/\b(?:\+?88)?01[3-9]\d{8}\b/', '[REDACTED]', $value);   // Bangladesh mobile wallet numbers
        $value = preg_replace('/\b\d{13,19}\b/', '[REDACTED]', $value);                // card-like numbers
        return $value;
    }
}

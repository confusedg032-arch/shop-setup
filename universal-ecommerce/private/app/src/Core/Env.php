<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Reads private/.env. Values are plain strings.
 * Format: KEY=value or KEY="value" (inside quotes only \" and \\ are escapes). No variable expansion.
 */
final class Env
{
    /** Keys that must exist. DB_PASSWORD must exist but may be empty. */
    public const REQUIRED = [
        'APP_ENV', 'APP_URL', 'APP_KEY',
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD',
    ];
    public const DEFAULT_TIMEZONE = 'Asia/Dhaka';

    /** @var array<string,string> */
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new ConfigException('The settings file (private/.env) is missing or cannot be read. Run the installer or copy .env.example to .env.');
        }
        self::$values = self::parse((string) file_get_contents($file));
        self::validate(self::$values);
    }

    /** @return array<string,string> */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/^([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }
            $raw = $m[2];
            if ($raw !== '' && $raw[0] === '"' && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/', $raw, $q)) {
                $val = preg_replace('/\\\\(["\\\\])/', '$1', $q[1]);
            } elseif ($raw !== '' && $raw[0] === "'" && preg_match("/^'([^']*)'\s*(?:#.*)?$/", $raw, $q)) {
                $val = $q[1];
            } else {
                $val = trim(preg_replace('/\s+#.*$/', '', $raw));
            }
            $out[$m[1]] = $val;
        }
        return $out;
    }

    /** @param array<string,string> $pairs */
    public static function format(array $pairs): string
    {
        $lines = [];
        foreach ($pairs as $k => $v) {
            $lines[] = $k . '="' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"';
        }
        return implode("\n", $lines) . "\n";
    }

    /** @param array<string,string> $v */
    public static function validate(array $v): void
    {
        $missing = [];
        foreach (self::REQUIRED as $key) {
            if (!array_key_exists($key, $v) || ($key !== 'DB_PASSWORD' && $v[$key] === '')) {
                $missing[] = $key;
            }
        }
        if ($missing) {
            throw new ConfigException('These settings are missing in private/.env: ' . implode(', ', $missing) . '.');
        }
        if (!in_array($v['APP_ENV'], ['production', 'development'], true)) {
            throw new ConfigException('APP_ENV in private/.env must be "production" or "development".');
        }
        if (!preg_match('~^https?://[^\s/]+~i', $v['APP_URL'])) {
            throw new ConfigException('APP_URL in private/.env must start with http:// or https://.');
        }
        $key = base64_decode($v['APP_KEY'], true);
        if ($key === false || strlen($key) !== 32) {
            throw new ConfigException('APP_KEY in private/.env is not valid. It must be 32 random bytes, base64 encoded.');
        }
        if (!ctype_digit($v['DB_PORT']) || (int) $v['DB_PORT'] < 1 || (int) $v['DB_PORT'] > 65535) {
            throw new ConfigException('DB_PORT in private/.env must be a number between 1 and 65535.');
        }
        $tz = $v['APP_TIMEZONE'] ?? self::DEFAULT_TIMEZONE;
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            throw new ConfigException('APP_TIMEZONE in private/.env is not a known time zone name.');
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$values[$key] ?? $default;
    }

    public static function timezone(): string
    {
        return self::$values['APP_TIMEZONE'] ?? self::DEFAULT_TIMEZONE;
    }

    public static function generateAppKey(): string
    {
        return base64_encode(random_bytes(32));
    }
}

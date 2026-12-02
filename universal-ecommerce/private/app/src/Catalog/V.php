<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Http\ApiException;

/** Tiny input checks. Each one adds to $errors (field => message) and returns the cleaned value. */
final class V
{
    public static function fail(array $errors, string $message = 'Please fix the highlighted fields.'): never
    {
        throw new ApiException(422, 'validation_failed', $message, $errors);
    }

    public static function failIf(array $errors): void
    {
        if ($errors) {
            self::fail($errors);
        }
    }

    public static function notFound(string $what): never
    {
        throw new ApiException(404, 'not_found', "That $what does not exist.");
    }

    /** Text with length limits (characters). Returns null when empty and not required. */
    public static function text(array $in, string $key, int $max, bool $required, array &$errors, string $label, int $min = 1): ?string
    {
        $v = $in[$key] ?? null;
        if ($v !== null && !is_string($v)) {
            $errors[$key] = "$label must be text.";
            return null;
        }
        $v = $v === null ? '' : trim($v);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) {
            $errors[$key] = "$label contains characters that are not allowed.";
            return null;
        }
        if ($v === '') {
            if ($required) {
                $errors[$key] = "$label is required.";
            }
            return null;
        }
        $len = mb_strlen($v);
        if ($len < $min || $len > $max) {
            $errors[$key] = $min > 1 ? "$label must be $min to $max characters." : "$label must be at most $max characters.";
            return null;
        }
        return $v;
    }

    public static function bool(array $in, string $key, array &$errors, bool $default): bool
    {
        if (!array_key_exists($key, $in)) {
            return $default;
        }
        if (!is_bool($in[$key])) {
            $errors[$key] = 'Send true or false.';
            return $default;
        }
        return $in[$key];
    }

    /** Whole number within range. Accepts int or digit string. */
    public static function int(array $in, string $key, array &$errors, int $min, int $max, string $label, ?int $default = null): ?int
    {
        if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') {
            return $default;
        }
        $v = $in[$key];
        if (is_string($v) && preg_match('/^-?\d{1,10}$/D', trim($v))) {
            $v = (int) trim($v);
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            $errors[$key] = "$label must be a whole number from $min to $max.";
            return $default;
        }
        return $v;
    }

    /** Money input to cents. Empty (null or '') gives null when $nullable. */
    public static function money(array $in, string $key, array &$errors, string $label, bool $nullable): ?int
    {
        $v = $in[$key] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if (!$nullable && array_key_exists($key, $in)) {
                $errors[$key] = "$label is required.";
            }
            return null;
        }
        $c = Money::parse($v);
        if ($c === null) {
            $errors[$key] = "$label must be an amount like 1200 or 1200.50 (zero or more, two decimals at most).";
        }
        return $c;
    }

    public static function isDuplicateKey(\PDOException $e): bool
    {
        $code = (string) $e->getCode();
        $info = $e->errorInfo[1] ?? null;
        return $code === '23000' && ($info === 1062 || $info === 19 || $info === 2067 || $info === 1555 || str_contains($e->getMessage(), 'UNIQUE'));
    }
}

<?php
declare(strict_types=1);

namespace App\Auth;

/** Response envelope, body parsing and security headers. Envelope is fixed by the project brief. */
final class Http
{
    public const MAX_BODY = 65536;

    public static function headers(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store');
        header_remove('X-Powered-By');
    }

    public static function json(int $status, array $payload, array $extraHeaders = []): never
    {
        throw new HttpResult($status, $payload, $extraHeaders);
    }

    public static function ok(mixed $data, int $status = 200): never
    {
        self::json($status, ['ok' => true, 'data' => $data]);
    }

    public static function fail(int $status, string $code, string $message, ?array $fields = null, array $extraHeaders = []): never
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== null && $fields !== []) {
            $error['fields'] = $fields;
        }
        self::json($status, ['ok' => false, 'error' => $error], $extraHeaders);
    }

    /** Parsed JSON object body. Empty body gives an empty array. */
    public static function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if ($raw === false || $raw === '') {
            return [];
        }
        if (strlen($raw) > self::MAX_BODY) {
            self::fail(413, 'payload_too_large', 'The request is too large.');
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            self::fail(400, 'bad_json', 'The request body must be a JSON object.');
        }
        return $data;
    }

    /** A string field; anything that is not a string becomes ''. Passwords: pass $trim = false. */
    public static function str(array $body, string $key, bool $trim = true): string
    {
        $v = $body[$key] ?? '';
        if (!is_string($v)) {
            return '';
        }
        return $trim ? trim($v) : $v;
    }

    public static function ip(): string
    {
        // shortcut: REMOTE_ADDR only, forwarded headers are spoofable; add a trusted-proxy setting if the site sits behind a CDN.
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    public static function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string) $https) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        // Only used to switch the Secure cookie flag ON, so trusting it cannot weaken anything.
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /** @return array{0:int,1:int} page, per_page (capped at 100) */
    public static function paging(): array
    {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $per = (int) ($_GET['per_page'] ?? 20);
        $per = $per < 1 ? 20 : min(100, $per);
        return [$page, $per];
    }
}

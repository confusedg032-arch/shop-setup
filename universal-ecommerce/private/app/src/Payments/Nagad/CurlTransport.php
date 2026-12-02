<?php
declare(strict_types=1);

namespace App\Payments\Nagad;

/**
 * Real HTTP(S) with curl. Unlike the bKash and notification transports this one also allows plain http, because
 * UNVERIFIED: Nagad's test gateway is said to answer on http with an unusual port. The address always comes from constants
 * in Api.php, never from a request. No redirects, certificates are checked on https.
 */
final class CurlTransport implements Transport
{
    public function request(string $method, string $url, ?array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'The PHP curl extension is not installed on this server.'];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $opts[CURLOPT_HTTPHEADER] = array_merge(['Content-Type: application/json'], $headers);
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string) $body, 'error' => $error];
    }
}

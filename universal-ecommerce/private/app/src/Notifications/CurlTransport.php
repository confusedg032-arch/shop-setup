<?php
declare(strict_types=1);

namespace App\Notifications;

final class CurlTransport implements HttpTransport, JsonTransport
{
    public function post(string $url, array $form, int $connectTimeout = 5, int $timeout = 10): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'The PHP curl extension is not installed on this server.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string) $body, 'error' => $error];
    }

    public function postJson(string $url, array $payload, array $headers, int $connectTimeout = 5, int $timeout = 10): array
    {
        return $this->run($url, $headers, $connectTimeout, $timeout, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], ['Content-Type: application/json']);
    }

    public function getJson(string $url, array $headers, int $connectTimeout = 3, int $timeout = 5): array
    {
        return $this->run($url, $headers, $connectTimeout, $timeout, [CURLOPT_HTTPGET => true], []);
    }

    /** @param string[] $headers @param string[] $extra @param array<int,mixed> $opts */
    private function run(string $url, array $headers, int $connectTimeout, int $timeout, array $opts, array $extra): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'The PHP curl extension is not installed on this server.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts + [
            CURLOPT_HTTPHEADER => array_merge($extra, $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string) $body, 'error' => $error];
    }
}

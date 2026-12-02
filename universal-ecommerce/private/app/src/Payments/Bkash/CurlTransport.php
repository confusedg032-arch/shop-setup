<?php
declare(strict_types=1);

namespace App\Payments\Bkash;

/** Real HTTPS through the notifications engine's curl wrapper (https only, no redirects, certificate checked). */
final class CurlTransport implements Transport
{
    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array
    {
        return (new \App\Notifications\CurlTransport())->postJson($url, $payload, $headers, $connectTimeout, $timeout);
    }
}

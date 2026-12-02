<?php
declare(strict_types=1);

namespace App\Payments\Bkash;

/**
 * The only way the bKash code reaches the internet. The site uses CurlTransport; tests use a fake bKash.
 * Same shape as the notifications engine's JsonTransport.
 */
interface Transport
{
    /**
     * HTTPS POST with a JSON body and header lines ("Name: value").
     * @param string[] $headers
     * @return array{status:int,body:string,error:string} status 0 = no answer (error says why, for example a time-out)
     */
    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array;
}

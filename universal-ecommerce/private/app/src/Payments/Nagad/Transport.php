<?php
declare(strict_types=1);

namespace App\Payments\Nagad;

/** The only way the Nagad code reaches the internet. The site uses CurlTransport; tests use a fake Nagad. */
interface Transport
{
    /**
     * One HTTP call. $payload null = no body (GET). $headers are lines "Name: value".
     * @param string[] $headers
     * @return array{status:int,body:string,error:string} status 0 = no answer (error says why, for example a time-out)
     */
    public function request(string $method, string $url, ?array $payload, array $headers, int $connectTimeout, int $timeout): array;
}

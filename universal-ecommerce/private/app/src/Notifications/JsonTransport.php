<?php
declare(strict_types=1);

namespace App\Notifications;

/** HTTPS with a JSON body and headers (Meta wants a Bearer token header). Tests use a fake; the site uses CurlTransport. */
interface JsonTransport
{
    /** @return array{status:int,body:string,error:string} status 0 = no answer (error says why) */
    public function postJson(string $url, array $payload, array $headers, int $connectTimeout, int $timeout): array;

    /** @return array{status:int,body:string,error:string} */
    public function getJson(string $url, array $headers, int $connectTimeout, int $timeout): array;
}

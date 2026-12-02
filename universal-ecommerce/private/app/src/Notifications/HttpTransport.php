<?php
declare(strict_types=1);

namespace App\Notifications;

/** Sends one HTTPS POST. Tests use a fake; the site uses CurlTransport. */
interface HttpTransport
{
    /** @return array{status:int,body:string,error:string} status 0 = no answer (error says why) */
    public function post(string $url, array $form, int $connectTimeout, int $timeout): array;
}

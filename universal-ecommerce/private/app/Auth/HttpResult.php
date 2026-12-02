<?php
declare(strict_types=1);

namespace App\Auth;

/**
 * Thrown by Http::json/ok/fail instead of calling exit. Bridge::run() turns it into a task 01 Response,
 * so the front controller still adds the request ID and sends everything the same way.
 * Never catch this with a broad catch around code that calls Http::fail.
 */
final class HttpResult extends \RuntimeException
{
    /** @param string[] $extraHeaders raw "Name: value" lines */
    public function __construct(public readonly int $status, public readonly array $payload, public readonly array $extraHeaders = [])
    {
        parent::__construct('http result ' . $status);
    }
}

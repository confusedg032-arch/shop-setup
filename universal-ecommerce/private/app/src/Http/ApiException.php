<?php
declare(strict_types=1);

namespace App\Http;

/** Throw from any handler to answer with the error envelope. */
final class ApiException extends \RuntimeException
{
    /** @param array<string,string> $fields form field => message */
    public function __construct(public int $status, public string $errorCode, string $message, public array $fields = [], public array $headers = [])
    {
        parent::__construct($message);
    }
}

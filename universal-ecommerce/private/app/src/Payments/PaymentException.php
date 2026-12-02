<?php
declare(strict_types=1);

namespace App\Payments;

/** A payment problem written in plain words. status and errorCode follow the API envelope. */
final class PaymentException extends \RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

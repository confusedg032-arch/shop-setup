<?php
declare(strict_types=1);

namespace App\Orders;

/** A problem the admin API reports to the person (status, machine code, message, optional field errors). */
final class OrderException extends \RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

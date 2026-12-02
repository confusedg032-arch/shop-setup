<?php
declare(strict_types=1);

namespace App\Providers;

/** What a courier or SMS provider answers after one call. It never carries a secret. */
final class ProviderResult
{
    /** @param array<string,mixed> $data */
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $reference,   // what the provider calls it: consignment or message id
        public readonly string $error,        // plain words for the owner
        public readonly bool $retryable,      // can trying again help?
        public readonly array $data           // anything else the owner screen may show, never a secret
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function ok(?string $reference = null, array $data = []): self
    {
        return new self(true, $reference === '' ? null : $reference, '', false, $data);
    }

    public static function fail(string $error, bool $retryable = false, array $data = []): self
    {
        return new self(false, null, $error, $retryable, $data);
    }
}

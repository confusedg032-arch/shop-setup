<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Authenticated encryption (AES-256-GCM) for stored secrets.
 * Stored form:  enc:v1:<base64( nonce(12) . tag(16) . ciphertext )>
 * The "v1" prefix names the key version, so keys can be rotated later:
 * add a v2 key in keyFor() and encrypt() with it; old v1 values still decrypt.
 */
final class Crypto
{
    public const CURRENT = 'v1';
    private const PREFIX = 'enc:';

    private string $v1Key;

    public function __construct(string $appKeyBase64)
    {
        $raw = base64_decode($appKeyBase64, true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new CryptoException('APP_KEY is not valid (it must be 32 random bytes, base64 encoded).');
        }
        $this->v1Key = hash_hkdf('sha256', $raw, 32, 'shop-settings-encryption-v1');
    }

    public static function isEncrypted(string $value): bool
    {
        return strncmp($value, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    /** $aad is extra data that must match when decrypting (we pass the setting key). */
    public function encrypt(string $plain, string $aad = ''): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->keyFor(self::CURRENT), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false) {
            throw new CryptoException('Could not encrypt the value.');
        }
        return self::PREFIX . self::CURRENT . ':' . base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $stored, string $aad = ''): string
    {
        if (!preg_match('/^enc:(v\d+):([A-Za-z0-9+\/=]+)$/', $stored, $m)) {
            throw new CryptoException('A saved secret is not in the expected encrypted format.');
        }
        $key = $this->keyFor($m[1]);
        $bin = base64_decode($m[2], true);
        if ($bin === false || strlen($bin) < 28) {
            throw new CryptoException('A saved secret is damaged and cannot be read.');
        }
        $plain = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16), $aad);
        if ($plain === false) {
            throw new CryptoException('A saved secret could not be decrypted. APP_KEY in private/.env was probably changed. Restore the old APP_KEY or enter the secret again.');
        }
        return $plain;
    }

    private function keyFor(string $version): string
    {
        if ($version === 'v1') {
            return $this->v1Key;
        }
        throw new CryptoException('A saved secret uses an unknown key version (' . $version . ').');
    }
}

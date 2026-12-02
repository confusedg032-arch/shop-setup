<?php
declare(strict_types=1);

namespace App\Payments\Nagad;

/**
 * RSA key handling for Nagad: reading pasted keys, encrypting, signing. Needs PHP's OpenSSL extension.
 * Nothing here ever puts key text or decrypted data into an exception message or a return value meant for display.
 *
 * UNVERIFIED: padding (PKCS#1 v1.5 for encryption) and the signature hash. Both are single constants so they can be changed in one line.
 * SIGN_ALGO: SHA-256 is used. Nagad's older guide (v3.3) may say SHA-1; try OPENSSL_ALGO_SHA1 if Nagad refuses the signature.
 */
final class Keys
{
    public const SIGN_ALGO = OPENSSL_ALGO_SHA256;
    public const PADDING = OPENSSL_PKCS1_PADDING;
    public const MIN_BITS = 2048;

    public static function available(): bool
    {
        return extension_loaded('openssl') && function_exists('openssl_pkey_get_private');
    }

    /**
     * Turns pasted text into a clean PEM public key, or null. Accepts a full PEM block or just the base64 body
     * (Nagad hands out its public key without the header lines). A private key pasted here is refused.
     */
    public static function publicPem(string $text): ?string
    {
        $body = self::body($text, ['PUBLIC KEY', 'RSA PUBLIC KEY']);
        if ($body === null) {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($body, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $k = @openssl_pkey_get_public($pem);
        if ($k === false) {
            return null;
        }
        $d = openssl_pkey_get_details($k);
        return is_array($d) && ($d['type'] ?? null) === OPENSSL_KEYTYPE_RSA && (int) ($d['bits'] ?? 0) >= self::MIN_BITS ? $pem : null;
    }

    /** Clean PEM private key (PKCS#8 or PKCS#1), or null. A key with a passphrase, or a public key, gives null. */
    public static function privatePem(string $text): ?string
    {
        $t = trim($text);
        if (preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----|Proc-Type:\s*4,ENCRYPTED/i', $t)) {
            return null;
        }
        $body = self::body($t, ['PRIVATE KEY', 'RSA PRIVATE KEY']);
        if ($body === null) {
            return null;
        }
        $kinds = str_contains($t, 'RSA PRIVATE KEY') ? ['RSA PRIVATE KEY'] : (str_contains($t, '-----BEGIN') ? ['PRIVATE KEY'] : ['PRIVATE KEY', 'RSA PRIVATE KEY']);
        foreach ($kinds as $kind) {
            $pem = "-----BEGIN $kind-----\n" . chunk_split($body, 64, "\n") . "-----END $kind-----\n";
            $k = @openssl_pkey_get_private($pem);
            if ($k !== false) {
                $d = openssl_pkey_get_details($k);
                return is_array($d) && ($d['type'] ?? null) === OPENSSL_KEYTYPE_RSA && (int) ($d['bits'] ?? 0) >= self::MIN_BITS ? $pem : null;
            }
        }
        return null;
    }

    /** Public key PEM that belongs to a private key PEM, or null. */
    public static function publicFromPrivate(string $privatePem): ?string
    {
        $k = @openssl_pkey_get_private($privatePem);
        if ($k === false) {
            return null;
        }
        $d = openssl_pkey_get_details($k);
        return is_array($d) && is_string($d['key'] ?? null) ? $d['key'] : null;
    }

    /** RSA-encrypt (public key) in blocks, because one RSA block holds only a few hundred bytes. Base64 out, or null. */
    public static function encrypt(string $plain, string $publicPem): ?string
    {
        $k = @openssl_pkey_get_public($publicPem);
        $d = $k === false ? false : openssl_pkey_get_details($k);
        if ($d === false) {
            return null;
        }
        $max = intdiv((int) $d['bits'], 8) - 11; // PKCS#1 v1.5 overhead
        $out = '';
        foreach (str_split($plain, $max) as $chunk) {
            if (!@openssl_public_encrypt($chunk, $enc, $k, self::PADDING)) {
                return null;
            }
            $out .= $enc;
        }
        return base64_encode($out);
    }

    /** Decrypt base64 text with the private key. Plain text or null. */
    public static function decrypt(string $b64, string $privatePem): ?string
    {
        $raw = base64_decode($b64, true);
        $k = @openssl_pkey_get_private($privatePem);
        $d = $k === false ? false : openssl_pkey_get_details($k);
        if ($raw === false || $raw === '' || $d === false) {
            return null;
        }
        $size = intdiv((int) $d['bits'], 8);
        if (strlen($raw) % $size !== 0) {
            return null;
        }
        $out = '';
        foreach (str_split($raw, $size) as $chunk) {
            if (!@openssl_private_decrypt($chunk, $plain, $k, self::PADDING)) {
                return null;
            }
            $out .= $plain;
        }
        return $out;
    }

    public static function sign(string $data, string $privatePem): ?string
    {
        $k = @openssl_pkey_get_private($privatePem);
        if ($k === false || !@openssl_sign($data, $sig, $k, self::SIGN_ALGO)) {
            return null;
        }
        return base64_encode($sig);
    }

    public static function verify(string $data, string $b64Signature, string $publicPem): bool
    {
        $sig = base64_decode($b64Signature, true);
        $k = @openssl_pkey_get_public($publicPem);
        return $sig !== false && $k !== false && @openssl_verify($data, $sig, $k, self::SIGN_ALGO) === 1;
    }

    /** @param string[] $kinds allowed PEM labels. Returns the base64 body without whitespace, or null. */
    private static function body(string $text, array $kinds): ?string
    {
        $t = trim($text);
        if ($t === '' || strlen($t) > 8000) {
            return null;
        }
        if (str_contains($t, '-----')) {
            $labels = implode('|', array_map(static fn(string $k): string => preg_quote($k, '/'), $kinds));
            if (!preg_match('/^-----BEGIN (' . $labels . ')-----\s*(.+?)\s*-----END \1-----$/sD', $t, $m)) {
                return null;
            }
            $t = $m[2];
        }
        $t = preg_replace('/\s+/', '', $t) ?? '';
        return $t !== '' && preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $t) ? $t : null;
    }
}

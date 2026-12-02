<?php
declare(strict_types=1);

namespace App\Payments\Bkash;

use App\Core\Crypto;
use App\Core\CryptoException;
use App\Core\Db;
use App\Payments\PaymentException;
use PDO;

/**
 * bKash expects one token to be reused across customers. It is kept (encrypted) in payment_tokens, one row per
 * provider and environment, and renewed shortly before it expires. The renewal runs inside a transaction that locks the
 * row (MySQL: SELECT ... FOR UPDATE), so two checkouts at the same moment make one token request, not two.
 */
final class TokenManager
{
    /** A token with less than this many seconds left is renewed. */
    private const MARGIN = 120;

    public function __construct(private PDO $pdo, private Crypto $crypto, private Api $api)
    {
    }

    private function env(): string
    {
        return $this->api->sandbox() ? 'sandbox' : 'live';
    }

    /** @throws PaymentException in plain words when no token can be had */
    public function idToken(bool $forceNew = false): string
    {
        $env = $this->env();
        if (!$forceNew) {
            $tok = $this->usable($this->read($env, false));
            if ($tok !== null) {
                return $tok;
            }
        }
        $this->ensureRow($env);
        $result = Db::transaction($this->pdo, function () use ($env, $forceNew): array {
            $row = $this->read($env, true);
            if (!$forceNew) {
                $tok = $this->usable($row); // another request may have renewed it while this one waited for the lock
                if ($tok !== null) {
                    return ['token' => $tok, 'error' => ''];
                }
            }
            return $this->renew($env, $row, $forceNew);
        });
        if ($result['token'] === null || $result['token'] === '') {
            throw new PaymentException(502, 'payment_unavailable', $result['error'] !== '' ? $result['error'] : 'bKash did not give this shop a token.');
        }
        return $result['token'];
    }

    /** Always asks bKash for a brand new token (the Test connection button). */
    public function grantNow(): array
    {
        $env = $this->env();
        $this->ensureRow($env);
        return Db::transaction($this->pdo, function () use ($env): array {
            $this->read($env, true);
            $g = $this->api->grant();
            if (!$g['ok']) {
                return ['ok' => false, 'error' => $g['error']];
            }
            $this->save($env, $g);
            return ['ok' => true, 'error' => ''];
        });
    }

    /** @return array{token:?string,error:string} */
    private function renew(string $env, ?array $row, bool $forceNew): array
    {
        $now = $this->api->now();
        // 1. the refresh token, if there is one that has not expired
        if (!$forceNew && $row !== null && (string) $row['refresh_token'] !== '' && $this->unix($row['refresh_expires_at']) > $now + self::MARGIN) {
            try {
                $refresh = $this->crypto->decrypt((string) $row['refresh_token'], $this->aad($env, 'refresh'));
            } catch (CryptoException) {
                $refresh = '';
            }
            if ($refresh !== '') {
                $r = $this->api->refresh($refresh);
                if ($r['ok']) {
                    $this->save($env, $r);
                    return ['token' => $r['id_token'], 'error' => ''];
                }
            }
        }
        // 2. a new token from the username and password
        $g = $this->api->grant();
        if (!$g['ok']) {
            return ['token' => null, 'error' => $g['error']];
        }
        $this->save($env, $g);
        return ['token' => $g['id_token'], 'error' => ''];
    }

    /** @param array{id_token:string,refresh_token:string,expires_in:int} $t */
    private function save(string $env, array $t): void
    {
        $now = $this->api->now();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $refresh = $t['refresh_token'] !== '' ? $this->crypto->encrypt($t['refresh_token'], $this->aad($env, 'refresh')) : null;
        $st = $this->pdo->prepare('UPDATE payment_tokens SET token_value = ?, expires_at = ?, refresh_token = ?, refresh_expires_at = ?, updated_at = ? WHERE provider = ? AND environment = ?');
        $st->execute([
            $this->crypto->encrypt($t['id_token'], $this->aad($env, 'id')),
            gmdate('Y-m-d H:i:s', $now + $t['expires_in']),
            $refresh,
            $refresh === null ? null : gmdate('Y-m-d H:i:s', $now + Api::REFRESH_SECONDS),
            $stamp, Api::PROVIDER, $env,
        ]);
    }

    private function usable(?array $row): ?string
    {
        if ($row === null || (string) $row['token_value'] === '' || $this->unix($row['expires_at']) <= $this->api->now() + self::MARGIN) {
            return null;
        }
        try {
            return $this->crypto->decrypt((string) $row['token_value'], $this->aad($this->env(), 'id'));
        } catch (CryptoException) {
            return null; // APP_KEY changed: treat the saved token as expired and ask bKash again
        }
    }

    private function read(string $env, bool $lock): ?array
    {
        $sql = 'SELECT * FROM payment_tokens WHERE provider = ? AND environment = ?';
        if ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $st = $this->pdo->prepare($sql);
        $st->execute([Api::PROVIDER, $env]);
        $row = $st->fetch() ?: null;
        if ($row !== null) {
            // so any error text built later in this request hides these tokens too
            foreach (['token_value' => 'id', 'refresh_token' => 'refresh'] as $col => $kind) {
                if ((string) $row[$col] !== '') {
                    try {
                        $this->api->remember($this->crypto->decrypt((string) $row[$col], $this->aad($env, $kind)));
                    } catch (CryptoException) {
                    }
                }
            }
        }
        return $row;
    }

    /** The row must exist before it can be locked. A second request making it at the same time just hits the unique key. */
    private function ensureRow(string $env): void
    {
        if ($this->read($env, false) !== null) {
            return;
        }
        $stamp = gmdate('Y-m-d H:i:s', $this->api->now());
        try {
            $this->pdo->prepare('INSERT INTO payment_tokens (provider, environment, token_value, expires_at, refresh_token, refresh_expires_at, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, NULL, ?, ?)')
                ->execute([Api::PROVIDER, $env, '1970-01-01 00:00:00', $stamp, $stamp]);
        } catch (\PDOException) {
            // someone else created it first; that is fine
        }
    }

    private function unix(mixed $utc): int
    {
        $t = $utc === null || $utc === '' ? false : strtotime((string) $utc . ' UTC');
        return $t === false ? 0 : $t;
    }

    private function aad(string $env, string $kind): string
    {
        return 'payment_tokens:' . Api::PROVIDER . ':' . $env . ':' . $kind;
    }
}

<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\Db;
use App\Core\Logger;
use PDO;

/**
 * Settings stored in the `settings` table. Values are strings; callers convert.
 * Secret values are encrypted with Crypto before saving. Only masked() / maskedGroup()
 * may be used to build an API response.
 * Reads are cached for the current request only (instance memory).
 */
final class Settings
{
    /** @var array<string,array|false> raw rows by key (false = known missing) */
    private array $cache = [];

    public function __construct(private PDO $pdo, private Crypto $crypto)
    {
    }

    /** One value, decrypted if secret. Server-side use only. Throws CryptoException if a secret cannot be decrypted. */
    public function get(string $key, ?string $default = null): ?string
    {
        $row = $this->row($key);
        return $row === false ? $default : $this->plain($row);
    }

    /** All values of a group as key => value, decrypted. Server-side use only. @return array<string,string> */
    public function getMany(string $group): array
    {
        $out = [];
        foreach ($this->groupRows($group) as $row) {
            $out[$row['setting_key']] = $this->plain($row);
        }
        return $out;
    }

    /**
     * The only form that may reach an API response. For a secret, value is always null and
     * is_set says whether something is stored. Does not decrypt, so it works even if APP_KEY changed.
     * @return array<string,array{value:?string,is_secret:bool,is_set:bool}>
     */
    public function maskedGroup(string $group): array
    {
        $out = [];
        foreach ($this->groupRows($group) as $row) {
            $out[$row['setting_key']] = self::maskRow($row);
        }
        return $out;
    }

    /** @return array{value:?string,is_secret:bool,is_set:bool} */
    public function masked(string $key): array
    {
        $row = $this->row($key);
        return $row === false ? ['value' => null, 'is_secret' => false, 'is_set' => false] : self::maskRow($row);
    }

    /**
     * Save one value. $secret: true = encrypt, false = plain, null = keep the current flag (new keys default to plain).
     * A secret cannot be turned back into a plain setting. $group defaults to the part of the key before the first dot.
     */
    public function set(string $key, string $value, ?bool $secret = null, ?string $group = null, ?int $updatedBy = null): void
    {
        if (!preg_match('/^[a-z][a-z0-9_.]{0,119}$/D', $key)) {
            throw new \InvalidArgumentException('Setting key must be lowercase letters, digits, "_" or ".", starting with a letter (max 120 characters).');
        }
        $existing = $this->row($key);
        if ($existing !== false && (int) $existing['is_secret'] === 1 && $secret === false) {
            throw new \InvalidArgumentException("Setting \"$key\" is a secret and cannot be changed to a plain setting.");
        }
        $isSecret = $secret ?? ($existing !== false ? (int) $existing['is_secret'] === 1 : false);
        $groupName = $group ?? ($existing !== false ? $existing['group_name'] : (strstr($key, '.', true) ?: 'general'));

        if ($isSecret && $value !== '') {
            Logger::addSecret($value);
            $stored = $this->crypto->encrypt($value, $key);
        } else {
            $stored = $value;
        }
        $now = gmdate('Y-m-d H:i:s');

        if ($existing === false) {
            try {
                $this->pdo->prepare('INSERT INTO settings (setting_key, setting_value, is_secret, group_name, updated_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$key, $stored, (int) $isSecret, $groupName, $updatedBy, $now, $now]);
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $existing = true; // another request created it first: update instead
            }
        }
        if ($existing !== false) {
            $this->pdo->prepare('UPDATE settings SET setting_value=?, is_secret=?, group_name=?, updated_by=?, updated_at=? WHERE setting_key=?')
                ->execute([$stored, (int) $isSecret, $groupName, $updatedBy, $now, $key]);
        }
        unset($this->cache[$key]);
    }

    /**
     * Save several values in one transaction.
     * @param array<string,string> $values key => value
     * @param string[] $secretKeys keys in $values that are secrets
     */
    public function setMany(array $values, ?string $group = null, array $secretKeys = [], ?int $updatedBy = null): void
    {
        Db::transaction($this->pdo, function () use ($values, $group, $secretKeys, $updatedBy): void {
            foreach ($values as $key => $value) {
                $this->set((string) $key, (string) $value, in_array($key, $secretKeys, true) ? true : null, $group, $updatedBy);
            }
        });
    }

    /** @return array|false */
    private function row(string $key): array|false
    {
        if (!array_key_exists($key, $this->cache)) {
            $st = $this->pdo->prepare('SELECT setting_key, setting_value, is_secret, group_name FROM settings WHERE setting_key = ?');
            $st->execute([$key]);
            $this->cache[$key] = $st->fetch() ?: false;
        }
        return $this->cache[$key];
    }

    /** @return array[] */
    private function groupRows(string $group): array
    {
        $st = $this->pdo->prepare('SELECT setting_key, setting_value, is_secret, group_name FROM settings WHERE group_name = ? ORDER BY setting_key');
        $st->execute([$group]);
        $rows = $st->fetchAll();
        foreach ($rows as $row) {
            $this->cache[$row['setting_key']] = $row;
        }
        return $rows;
    }

    private function plain(array $row): string
    {
        $v = (string) $row['setting_value'];
        if ((int) $row['is_secret'] === 1 && $v !== '') {
            $plain = $this->crypto->decrypt($v, $row['setting_key']);
            Logger::addSecret($plain);
            return $plain;
        }
        return $v;
    }

    private static function maskRow(array $row): array
    {
        $secret = (int) $row['is_secret'] === 1;
        $value = (string) $row['setting_value'];
        return ['value' => $secret ? null : $value, 'is_secret' => $secret, 'is_set' => $value !== ''];
    }
}

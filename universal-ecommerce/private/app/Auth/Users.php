<?php
declare(strict_types=1);

namespace App\Auth;

/** Admin user storage and the rules around it. Prepared statements only. */
final class Users
{
    public const ROLES = ['owner', 'staff'];

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function validEmail(string $email): bool
    {
        return $email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function findByEmail(string $email): ?array
    {
        $st = Bridge::db()->prepare('SELECT * FROM admin_users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function findById(int $id): ?array
    {
        $st = Bridge::db()->prepare('SELECT * FROM admin_users WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function ownerExists(): bool
    {
        return (int) Bridge::db()->query("SELECT COUNT(*) FROM admin_users WHERE role = 'owner'")->fetchColumn() > 0;
    }

    /** Safe shape for API responses. Never includes the hash. */
    public static function view(array $u): array
    {
        return [
            'id' => (int) $u['id'],
            'name' => (string) $u['name'],
            'email' => (string) $u['email'],
            'role' => (string) $u['role'],
            'is_active' => (bool) $u['is_active'],
            'must_change_password' => (bool) $u['must_change_password'],
            'last_login_at' => self::iso($u['last_login_at'] ?? null),
            'created_at' => self::iso($u['created_at'] ?? null),
        ];
    }

    private static function iso(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        return $d === false ? null : $d->format('Y-m-d\TH:i:s\Z');
    }

    public static function insert(string $name, string $email, string $password, string $role, bool $mustChange): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $st = Bridge::db()->prepare(
            'INSERT INTO admin_users (name, email, password_hash, role, is_active, must_change_password, session_version, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, ?, 0, ?, ?)'
        );
        $st->execute([$name, $email, Passwords::hash($password), $role, $mustChange ? 1 : 0, $now, $now]);
        return (int) Bridge::db()->lastInsertId();
    }

    /** Installer only. One atomic statement, so two parallel requests cannot create two first owners. */
    public static function createFirstOwner(string $name, string $email, string $password): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $st = Bridge::db()->prepare(
            "INSERT INTO admin_users (name, email, password_hash, role, is_active, must_change_password, session_version, created_at, updated_at)
             SELECT ?, ?, ?, 'owner', 1, 0, 0, ?, ? FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM admin_users WHERE role = 'owner')"
        );
        $st->execute([$name, $email, Passwords::hash($password), $now, $now]);
        return $st->rowCount() === 1;
    }

    public static function isDuplicateKey(\PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? 0) === 1062;
    }

    /** Set a new password. $mustChange true for temporary passwords. Ends all other sessions of that user. */
    public static function setPassword(int $id, string $password, bool $mustChange): int
    {
        $db = Bridge::db();
        $db->prepare(
            'UPDATE admin_users SET password_hash = ?, must_change_password = ?, session_version = session_version + 1, updated_at = ? WHERE id = ?'
        )->execute([Passwords::hash($password), $mustChange ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
        $st = $db->prepare('SELECT session_version FROM admin_users WHERE id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    public static function markLogin(int $id, string $rehashedPassword = ''): void
    {
        $now = gmdate('Y-m-d H:i:s');
        if ($rehashedPassword !== '') {
            Bridge::db()->prepare('UPDATE admin_users SET last_login_at = ?, password_hash = ?, updated_at = ? WHERE id = ?')
                ->execute([$now, Passwords::hash($rehashedPassword), $now, $id]);
            return;
        }
        Bridge::db()->prepare('UPDATE admin_users SET last_login_at = ?, updated_at = ? WHERE id = ?')->execute([$now, $now, $id]);
    }

    /** Allowed sort keys for the admin list and the column each one means. */
    public const SORTS = [
        'name' => 'name',
        'email' => 'email',
        'last_login' => 'last_login_at',
        'created' => 'created_at',
    ];

    /**
     * One page of admin users. $q searches name and email as plain text (wildcards are taken literally).
     * $sort is a key of SORTS (the caller validates it); $dir is 'asc' or 'desc'. Ties always break on id so paging is stable.
     * Never-signed-in accounts (last_login_at NULL) sort as oldest.
     */
    public static function page(int $page, int $perPage, string $q = '', string $sort = 'created', string $dir = 'asc'): array
    {
        $db = Bridge::db();
        $col = self::SORTS[$sort] ?? 'created_at';
        $way = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
        $where = '';
        $args = [];
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($q, 0, 100)) . '%';
            $where = " WHERE (name LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!')";
            $args = [$like, $like];
        }
        $st = $db->prepare('SELECT COUNT(*) FROM admin_users' . $where);
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $st = $db->prepare('SELECT * FROM admin_users' . $where . " ORDER BY $col $way, id $way LIMIT ? OFFSET ?");
        $i = 1;
        foreach ($args as $a) {
            $st->bindValue($i++, $a);
        }
        $st->bindValue($i++, $perPage, \PDO::PARAM_INT);
        $st->bindValue($i, ($page - 1) * $perPage, \PDO::PARAM_INT);
        $st->execute();
        return [array_map([self::class, 'view'], $st->fetchAll(\PDO::FETCH_ASSOC)), $total];
    }

    /**
     * Apply name / role / is_active changes. Returns [updatedRow, errorCode|null].
     * errorCode: 'last_owner' | 'self_deactivate' | 'not_found'. Runs in a transaction and locks the active owners.
     * @return array{0:?array,1:?string}
     */
    public static function update(int $id, int $actingId, array $changes): array
    {
        $db = Bridge::db();
        $db->beginTransaction();
        try {
            $owners = $db->query("SELECT id FROM admin_users WHERE role = 'owner' AND is_active = 1 FOR UPDATE")->fetchAll(\PDO::FETCH_COLUMN);
            $st = $db->prepare('SELECT * FROM admin_users WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $target = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$target) {
                $db->rollBack();
                return [null, 'not_found'];
            }
            $newRole = $changes['role'] ?? $target['role'];
            $newActive = array_key_exists('is_active', $changes) ? ($changes['is_active'] ? 1 : 0) : (int) $target['is_active'];

            if ($id === $actingId && $newActive === 0 && (int) $target['is_active'] === 1) {
                $db->rollBack();
                return [null, 'self_deactivate'];
            }
            $isActiveOwner = $target['role'] === 'owner' && (int) $target['is_active'] === 1;
            $staysActiveOwner = $newRole === 'owner' && $newActive === 1;
            if ($isActiveOwner && !$staysActiveOwner && count($owners) <= 1) {
                $db->rollBack();
                return [null, 'last_owner'];
            }
            $db->prepare('UPDATE admin_users SET name = ?, role = ?, is_active = ?, updated_at = ? WHERE id = ?')
                ->execute([$changes['name'] ?? $target['name'], $newRole, $newActive, gmdate('Y-m-d H:i:s'), $id]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return [self::findById($id), null];
    }
}

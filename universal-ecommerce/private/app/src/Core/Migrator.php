<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Applies numbered .sql files from private/migrations/ in name order, once each.
 * Each file runs inside a transaction. MySQL cannot roll back CREATE/ALTER TABLE, so
 * write migrations with IF NOT EXISTS where possible and keep one table change per file.
 *
 * File name format: NNNN_short_name.sql (NNNN = 4 digits, the task's number range).
 * Statements are split at a ";" that ends a line. Do not put ";" at the end of a line inside a string.
 */
final class Migrator
{
    private const TABLE_SQL = 'CREATE TABLE IF NOT EXISTS schema_migrations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        migration VARCHAR(190) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_schema_migrations_migration (migration)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function __construct(private PDO $pdo, private string $dir)
    {
    }

    /** @return string[] file names (not paths) in order */
    public function files(): array
    {
        $files = [];
        foreach (glob(rtrim($this->dir, '/\\') . '/*.sql') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $name)) {
                throw new MigrationException("Migration file name \"$name\" is not valid. Use NNNN_short_name.sql with lowercase letters, digits and underscores.");
            }
            $files[] = $name;
        }
        sort($files, SORT_STRING);
        $seen = [];
        foreach ($files as $name) {
            $num = substr($name, 0, 4);
            if (isset($seen[$num])) {
                throw new MigrationException("Two migration files share the number $num ({$seen[$num]} and $name). Each number must be used once.");
            }
            $seen[$num] = $name;
        }
        return $files;
    }

    /** @return string[] */
    public function applied(): array
    {
        $this->ensureTable();
        return $this->pdo->query('SELECT migration FROM schema_migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return string[] */
    public function pending(): array
    {
        return array_values(array_diff($this->files(), $this->applied()));
    }

    /** Number (e.g. "0101") of the newest applied migration, or null when none. */
    public function latestNumber(): ?string
    {
        $applied = $this->applied();
        return $applied ? substr((string) end($applied), 0, 4) : null;
    }

    /** @return string[] names applied in this run (empty when nothing was pending) */
    public function run(): array
    {
        $locked = $this->lock();
        try {
            $done = [];
            foreach ($this->pending() as $name) {
                $this->apply($name);
                $done[] = $name;
            }
            return $done;
        } finally {
            if ($locked) {
                $this->pdo->query("SELECT RELEASE_LOCK('shop_migrations')");
            }
        }
    }

    private function apply(string $name): void
    {
        $sql = (string) file_get_contents(rtrim($this->dir, '/\\') . '/' . $name);
        $statements = self::split($sql);
        $current = 0;
        try {
            $this->pdo->beginTransaction();
            foreach ($statements as $i => $statement) {
                $current = $i + 1;
                $this->pdo->exec($statement);
            }
            $ins = $this->pdo->prepare('INSERT INTO schema_migrations (migration) VALUES (?)');
            $ins->execute([$name]);
            // MySQL ends the transaction by itself after CREATE/ALTER TABLE, so only commit if still open.
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new MigrationException(
                "Migration $name failed at statement $current: " . $e->getMessage()
                . ' Fix the problem and run the migrations again. Earlier files are already applied. Table changes in this file may be partly applied; check the database before retrying.',
                0,
                $e
            );
        }
    }

    /** @return string[] */
    public static function split(string $sql): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', $sql) as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $lines[] = $line;
        }
        $parts = preg_split('/;[ \t]*(?:\n|$)/', implode("\n", $lines));
        return array_values(array_filter(array_map('trim', $parts), static fn($s) => $s !== ''));
    }

    private function ensureTable(): void
    {
        try {
            $this->pdo->query('SELECT 1 FROM schema_migrations LIMIT 1');
        } catch (\PDOException) {
            $this->pdo->exec(self::TABLE_SQL);
        }
    }

    /** Stop two runs (for example two browser tabs) from migrating at the same time. MySQL only. */
    private function lock(): bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return false;
        }
        if ((int) $this->pdo->query("SELECT GET_LOCK('shop_migrations', 15)")->fetchColumn() !== 1) {
            throw new MigrationException('Another migration run is in progress. Wait a minute and try again.');
        }
        return true;
    }
}

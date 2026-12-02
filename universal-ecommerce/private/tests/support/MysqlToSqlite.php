<?php
declare(strict_types=1);

/**
 * Test helper: runs the project's real MySQL migration files on SQLite, so the tests need no database server.
 * It only understands the plain style the conventions ask for (CREATE TABLE IF NOT EXISTS, one table per file,
 * KEY / UNIQUE KEY / CONSTRAINT lines, ENUM, ENGINE suffix). It does NOT prove the SQL is valid MySQL:
 * run the real migrations on MySQL or MariaDB for that (see HANDOVER-05.md).
 */
final class MysqlToSqlite
{
    /** @return string[] SQLite statements */
    public static function convert(string $sql): array
    {
        $out = [];
        foreach (\App\Core\Migrator::split($sql) as $stmt) {
            // Task 06: data steps pass through unchanged (they use portable SQL on purpose).
            if (preg_match('/^(INSERT|UPDATE|DELETE)\b/i', $stmt)) {
                $out[] = $stmt;
                continue;
            }
            // Task 13: a plain CREATE INDEX file (MySQL has no IF NOT EXISTS for it; SQLite does, so applying twice is harmless in tests).
            if (preg_match('/^CREATE INDEX (\w+) ON (\w+) \(([^)]+)\)$/i', trim($stmt), $ix)) {
                $out[] = "CREATE INDEX IF NOT EXISTS {$ix[1]} ON {$ix[2]} ({$ix[3]})";
                continue;
            }
            // SQLite cannot add a foreign key to an existing table, so that one statement is skipped here.
            // The foreign key (and its ON DELETE SET NULL) is therefore NOT covered by the SQLite tests; see HANDOVER-06.md.
            if (preg_match('/^ALTER TABLE \w+ ADD CONSTRAINT \w+ FOREIGN KEY/i', $stmt)) {
                continue;
            }
            // Task F2: plain ALTER TABLE ... ADD COLUMN ... (one or more, in one statement). SQLite adds one at a time.
            if (preg_match('/^ALTER TABLE\s+(\w+)\s+(.*)\z/is', trim($stmt), $al) && stripos($al[2], 'ADD COLUMN') !== false) {
                foreach (preg_split('/,\s*(?=ADD COLUMN\b)/i', trim($al[2])) as $clause) {
                    if (!preg_match('/^ADD COLUMN\s+(\w+)\s+(.+)$/is', trim($clause), $col)) {
                        throw new RuntimeException('Unsupported ALTER for the test translator: ' . substr($clause, 0, 60));
                    }
                    $out[] = "ALTER TABLE {$al[1]} ADD COLUMN {$col[1]} {$col[2]}";
                }
                continue;
            }
            if (!preg_match('/^CREATE TABLE (?:IF NOT EXISTS\s+)?(\w+)\s*\((.*)\)\s*ENGINE=/s', $stmt, $m)) {
                throw new RuntimeException('Unsupported statement for the test translator: ' . substr($stmt, 0, 60));
            }
            [$table, $body] = [$m[1], $m[2]];
            $cols = [];
            $indexes = [];
            foreach (preg_split('/,\s*\n/', trim($body)) as $line) {
                $line = trim($line);
                if (preg_match('/^PRIMARY KEY/i', $line)) {
                    continue;
                }
                if (preg_match('/^UNIQUE KEY\s+(\w+)\s*\(([^)]+)\)/i', $line, $k)) {
                    $cols[] = "UNIQUE ({$k[2]})";
                } elseif (preg_match('/^KEY\s+(\w+)\s*\(([^)]+)\)/i', $line, $k)) {
                    $indexes[] = "CREATE INDEX IF NOT EXISTS {$k[1]} ON $table ({$k[2]})";
                } elseif (preg_match('/^CONSTRAINT/i', $line)) {
                    $cols[] = $line;
                } elseif (stripos($line, 'AUTO_INCREMENT') !== false) {
                    $name = strtok($line, ' ');
                    $cols[] = "$name INTEGER PRIMARY KEY AUTOINCREMENT";
                } else {
                    $line = preg_replace('/ENUM\([^)]*\)/i', 'TEXT', $line);
                    $cols[] = $line;
                }
            }
            $out[] = "CREATE TABLE IF NOT EXISTS $table (" . implode(', ', $cols) . ')';
            array_push($out, ...$indexes);
        }
        return $out;
    }

    /** Applies the given migration files (full paths) in order. */
    public static function apply(PDO $pdo, array $files): void
    {
        foreach ($files as $f) {
            foreach (self::convert((string) file_get_contents($f)) as $sql) {
                // SQLite has no ADD COLUMN IF NOT EXISTS, and the tests apply a migrated set twice on purpose.
                if (preg_match('/^ALTER TABLE (\w+) ADD COLUMN (\w+)/i', $sql, $m)) {
                    $have = array_column($pdo->query("PRAGMA table_info({$m[1]})")->fetchAll(), 'name');
                    if (in_array($m[2], $have, true)) {
                        continue;
                    }
                }
                $pdo->exec($sql);
            }
        }
    }

    /** @return string[] column names of the CREATE TABLE in a MySQL file (used to prove the SQLite copy has the same columns) */
    public static function columnsOf(string $sql): array
    {
        $sql = preg_replace("/^--.*$/m", "", $sql);
        preg_match('/\((.*)\)\s*ENGINE=/s', $sql, $m);
        $cols = [];
        foreach (preg_split('/,\s*\n/', trim($m[1])) as $line) {
            $line = trim($line);
            if (preg_match('/^(PRIMARY|UNIQUE|KEY|CONSTRAINT)/i', $line)) {
                continue;
            }
            $cols[] = strtok($line, ' ');
        }
        return $cols;
    }
}

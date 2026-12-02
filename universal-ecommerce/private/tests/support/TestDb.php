<?php
declare(strict_types=1);

/**
 * Test helper: builds a SQLite database from the REAL migration files by translating their MySQL syntax.
 * This proves the logic and that the files translate and apply twice; it does NOT prove MySQL/MariaDB accepts them.
 * Real MySQL: run  php private/bin/migrate.php  and then  TEST_DB_NAME=... php private/tests/catalog_test.php
 */
final class TestDb
{
    /** Translate one MySQL migration file into portable statements. */
    public static function translate(string $sql): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', $sql) as $l) {
            if (!str_starts_with(ltrim($l), '--')) {
                $lines[] = $l;
            }
        }
        $sql = trim(implode("\n", $lines));
        // Task F2: plain ALTER TABLE ... ADD COLUMN ... . SQLite adds one column at a time.
        if (preg_match('/^ALTER TABLE\s+(\w+)\s+(.*)\z/is', $sql, $m) && stripos($m[2], 'ADD COLUMN') !== false) {
            $out = '';
            foreach (preg_split('/,\s*(?=ADD COLUMN\b)/i', trim($m[2])) as $clause) {
                if (!preg_match('/^ADD COLUMN\s+(\w+)\s+(.+)$/is', trim($clause), $c)) {
                    throw new RuntimeException('Cannot translate: ' . substr($clause, 0, 60));
                }
                $type = trim(str_ireplace(' UNSIGNED', '', $c[2]));
                $out .= "ALTER TABLE {$m[1]} ADD COLUMN {$c[1]} {$type};\n";
            }
            return $out;
        }
        if (!preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?(\w+)\s*\((.*)\)\s*ENGINE=[^;]*;?\s*$/s', $sql, $m)) {
            throw new RuntimeException('Cannot translate: ' . substr($sql, 0, 60));
        }
        [$table, $body] = [$m[1], $m[2]];
        $defs = [];
        $after = [];
        foreach (preg_split('/\n/', $body) as $line) {
            $line = trim(rtrim(trim($line), ','));
            if ($line === '') {
                continue;
            }
            if (preg_match('/^PRIMARY KEY \(/i', $line)) {
                continue;
            }
            if (preg_match('/^UNIQUE KEY (\w+) \((.+)\)$/i', $line, $k)) {
                $after[] = "CREATE UNIQUE INDEX IF NOT EXISTS {$k[1]} ON $table ({$k[2]})";
                continue;
            }
            if (preg_match('/^KEY (\w+) \((.+)\)$/i', $line, $k)) {
                $after[] = "CREATE INDEX IF NOT EXISTS {$k[1]} ON $table ({$k[2]})";
                continue;
            }
            if (preg_match('/^CONSTRAINT \w+ (FOREIGN KEY .*)$/i', $line, $k)) {
                $defs[] = $k[1];
                continue;
            }
            $line = preg_replace('/^(\w+) BIGINT UNSIGNED NOT NULL AUTO_INCREMENT$/i', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $line);
            $line = preg_replace('/ENUM\([^)]*\)/i', 'TEXT', $line);
            $line = str_ireplace([' ON UPDATE CURRENT_TIMESTAMP', ' UNSIGNED', 'MEDIUMTEXT'], ['', '', 'TEXT'], $line);
            $defs[] = $line;
        }
        $out = "CREATE TABLE IF NOT EXISTS $table (\n  " . implode(",\n  ", $defs) . "\n);\n";
        foreach ($after as $a) {
            $out .= $a . ";\n";
        }
        return $out;
    }

    /** Translate every file of $srcDir into a new temp folder and return its path. */
    public static function translatedDir(string $srcDir): string
    {
        $dir = sys_get_temp_dir() . '/shop-mig-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (glob($srcDir . '/*.sql') as $f) {
            $sql = (string) file_get_contents($f);
            // This translator only understands single CREATE TABLE files. Data-copy and ALTER migrations from later
            // tasks (for example task 06's backfill and foreign key) are covered by those tasks' own tests, and by the
            // real MySQL/MariaDB run.
            $createsTable = preg_match('/^(?:\s|--[^\n]*\n)*CREATE TABLE/i', $sql) === 1;
            $addsColumns = stripos($sql, 'ALTER TABLE') !== false && stripos($sql, 'ADD COLUMN') !== false;
            if (!$createsTable && !$addsColumns) {
                continue;
            }
            file_put_contents($dir . '/' . basename($f), self::translate($sql));
        }
        return $dir;
    }

    public static function open(string $file): PDO
    {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 8000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        return $pdo;
    }
}

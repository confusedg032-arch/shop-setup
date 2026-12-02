<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/** PDO connection and a transaction helper. Nothing more (no ORM). */
final class Db
{
    /** @param array{host:string,port:string|int,name:string,user:string,password:string} $c */
    public static function connect(array $c, int $timeoutSeconds = 5): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int) $c['port'], $c['name']);
        return new PDO($dsn, $c['user'], $c['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => $timeoutSeconds,
            // Always talk UTC to MySQL. Times are shown in Asia/Dhaka only when displayed.
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'",
        ]);
    }

    /** Run $fn inside a transaction. Commits on success, rolls back and rethrows on error. Nested calls join the outer one. */
    public static function transaction(PDO $pdo, callable $fn): mixed
    {
        if ($pdo->inTransaction()) {
            return $fn($pdo);
        }
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

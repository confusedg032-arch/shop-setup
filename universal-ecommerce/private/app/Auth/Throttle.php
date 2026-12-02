<?php
declare(strict_types=1);

namespace App\Auth;

/** Failed-login counting and lockout. Lock = N failures inside 15 minutes, lasting 15 minutes from the last one. */
final class Throttle
{
    public const EMAIL_MAX = 5;
    public const IP_MAX = 20;
    public const WINDOW = 900;

    /**
     * Pure rule, unit tested. $failTimesDesc: unix times of failures, newest first.
     * Returns seconds still locked, or 0.
     */
    public static function lockRemaining(array $failTimesDesc, int $max, int $now): int
    {
        if (count($failTimesDesc) < $max) {
            return 0;
        }
        $newest = $failTimesDesc[0];
        $nth = $failTimesDesc[$max - 1];
        if ($newest - $nth > self::WINDOW) {
            return 0;
        }
        return max(0, $newest + self::WINDOW - $now);
    }

    /** Seconds until logins are allowed again for this email or IP (0 = not locked). */
    public static function lockedFor(string $email, string $ip): int
    {
        $now = time();
        $db = Bridge::db();

        // Compare ids, not created_at: a failure written in the same second as the last success
        // would otherwise look older and be ignored.
        $st = $db->prepare(
            "SELECT created_at FROM login_attempts
             WHERE email = ? AND success = 0
               AND id > COALESCE((SELECT MAX(s.id) FROM login_attempts s WHERE s.email = ? AND s.success = 1), 0)
             ORDER BY id DESC LIMIT " . self::EMAIL_MAX
        );
        $st->execute([$email, $email]);
        $byEmail = self::lockRemaining(self::toTimes($st->fetchAll(\PDO::FETCH_COLUMN)), self::EMAIL_MAX, $now);

        $st = $db->prepare(
            'SELECT created_at FROM login_attempts WHERE ip_address = ? AND success = 0
             ORDER BY created_at DESC, id DESC LIMIT ' . self::IP_MAX
        );
        $st->execute([$ip]);
        $byIp = self::lockRemaining(self::toTimes($st->fetchAll(\PDO::FETCH_COLUMN)), self::IP_MAX, $now);

        return max($byEmail, $byIp);
    }

    public static function record(string $email, string $ip, bool $success): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $db = Bridge::db();
        $db->prepare('INSERT INTO login_attempts (email, ip_address, success, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$email, $ip, $success ? 1 : 0, $now, $now]);
        // shortcut: old rows are pruned on 1 in 50 writes instead of by a cron job, move to a cron if the table grows large.
        if (random_int(1, 50) === 1) {
            $db->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        }
    }

    public static function message(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));
        return 'Too many failed sign-in attempts. Try again in ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.';
    }

    public static function lockedResponse(int $seconds): never
    {
        Http::fail(429, 'login_locked', self::message($seconds), null, ['Retry-After: ' . $seconds]);
    }

    private static function toTimes(array $rows): array
    {
        $utc = new \DateTimeZone('UTC');
        $out = [];
        foreach ($rows as $s) {
            $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $s, $utc);
            if ($d !== false) {
                $out[] = $d->getTimestamp();
            }
        }
        return $out;
    }
}

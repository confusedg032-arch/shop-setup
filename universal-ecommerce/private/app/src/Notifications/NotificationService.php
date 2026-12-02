<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Core\Logger;
use PDO;

/**
 * The engine. The outbox row is written FIRST; sending comes after and can fail without touching the order.
 *
 * Row life: pending -> sent
 *                   -> failed (this try failed) -> tried again at next_attempt_at -> ... -> sent
 *                   -> failed with attempts = MAX_ATTEMPTS (or an error that retrying cannot fix): given up, order status "failed"
 *           skipped = the channel was switched off or not set up when the alert was raised
 * Attempts: the first try plus 5 retries, waiting 1, 5, 15, 60 and 240 minutes (MAX_ATTEMPTS = 6).
 * Two requests never send the same row: a row is claimed (locked_until) with one UPDATE before it is sent.
 */
final class NotificationService
{
    public const MAX_ATTEMPTS = 6;
    public const BACKOFF_MINUTES = [1, 5, 15, 60, 240];
    private const CLAIM_SECONDS = 90;

    /** @var array<string,Channel> */
    private array $channels = [];
    private \Closure $now;

    /**
     * @param Channel[] $channels
     * @param (\Closure():int)|null $now clock (unix seconds), for tests
     * @param array<string,array{label:string,members:string[]}> $groups a route name that stands for several channels (task 09: "whatsapp" =
     *        one channel per owner number). Each member gets its own outbox row, so one failing number never repeats a message to the others.
     */
    public function __construct(private PDO $pdo, array $channels, private MessageBuilder $builder, private \Closure $routes, ?\Closure $now = null, private array $groups = [])
    {
        foreach ($channels as $c) {
            $this->channels[$c->name()] = $c;
        }
        $this->now = $now ?? static fn(): int => time();
    }

    public function channel(string $name): ?Channel
    {
        return $this->channels[$name] ?? null;
    }

    /** @return Channel[] */
    public function channels(): array
    {
        return $this->channels;
    }

    /** The channels behind a group route name such as "whatsapp" (empty when the name is not a group). @return Channel[] */
    public function group(string $name): array
    {
        $out = [];
        foreach ($this->groups[$name]['members'] ?? [] as $m) {
            if (isset($this->channels[$m])) {
                $out[] = $this->channels[$m];
            }
        }
        return $out;
    }

    public function groupLabel(string $name): string
    {
        return (string) ($this->groups[$name]['label'] ?? $name);
    }

    /**
     * Replaces a group name by the channels that have something in them. A group with no filled slot keeps its first member,
     * so the outbox shows one "not set up" row instead of silence.
     * @param string[] $names @return string[]
     */
    private function expand(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $members = $this->groups[$name]['members'] ?? null;
            if ($members === null) {
                $out[$name] = $name;
                continue;
            }
            $used = [];
            foreach ($members as $m) {
                $c = $this->channels[$m] ?? null;
                if ($c !== null && (!($c instanceof Slot) || $c->occupied())) {
                    $used[] = $m;
                }
            }
            foreach ($used ?: array_slice($members, 0, 1) as $m) {
                $out[$m] = $m;
            }
        }
        return array_values($out);
    }

    // ---- raising an alert -------------------------------------------------------------------------------------

    /**
     * Writes one outbox row for each channel the routing setting names for this event. Returns the ids that are ready to send.
     * Calling it again for the same event and order does nothing (unique key). Never throws.
     * @return int[]
     */
    public function raise(string $event, int $orderId): array
    {
        $ids = [];
        try {
            if (!Events::known($event)) {
                return [];
            }
            $names = $this->expand(($this->routes)()[$event] ?? []);
            $built = null;
            foreach ($names as $name) {
                $ch = $this->channels[$name] ?? null;
                if ($ch === null) {
                    continue;
                }
                $built ??= $this->builder->build($event, $orderId);
                if ($built === null) {
                    break;
                }
                $ready = $ch->isReady();
                $id = $this->insert($event, $orderId, $name, $built['subject'], $built['text'], $ready ? 'pending' : 'skipped',
                    $ready ? null : $ch->label() . ' is switched off or not set up, so no message was sent.');
                if ($id !== null && $ready) {
                    $ids[] = $id;
                }
            }
            $this->refreshOrder($orderId);
        } catch (\Throwable $e) {
            Logger::error('Could not write notification outbox', ['event' => $event, 'order_id' => $orderId, 'error' => get_class($e)]);
        }
        return $ids;
    }

    private function insert(string $event, int $orderId, string $channel, string $subject, string $text, string $status, ?string $error): ?int
    {
        $t = $this->stamp();
        try {
            $st = $this->pdo->prepare('INSERT INTO notification_outbox (event, order_id, channel, subject, message, status, attempts, last_error, next_attempt_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)');
            $st->execute([$event, $orderId, $channel, mb_substr($subject, 0, 200), $text, $status, $error, $status === 'pending' ? $t : null, $t, $t]);
            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return null; // the same alert was raised twice: already in the outbox, nothing to do
            }
            throw $e;
        }
    }

    // ---- sending ----------------------------------------------------------------------------------------------

    /** Sends every row that is due. Returns how many were attempted. Uses a file lock so two requests do not run at once. */
    public function runDue(int $limit = 20): int
    {
        $lock = $this->takeLock();
        if ($lock === false) {
            return 0;
        }
        try {
            $n = 0;
            $now = $this->stamp();
            $st = $this->pdo->prepare("SELECT id FROM notification_outbox WHERE status IN ('pending','failed') AND attempts < ? AND (next_attempt_at IS NULL OR next_attempt_at <= ?) AND (locked_until IS NULL OR locked_until < ?) ORDER BY id LIMIT " . max(1, $limit));
            $st->execute([self::MAX_ATTEMPTS, $now, $now]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if ($this->deliver((int) $id) !== null) {
                    $n++;
                }
            }
            return $n;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Claim one row and try to send it. Returns 'sent', 'failed', 'skipped', or null when somebody else has it or it is not due.
     */
    public function deliver(int $id): ?string
    {
        $now = $this->stamp();
        $claim = $this->pdo->prepare("UPDATE notification_outbox SET locked_until = ?, updated_at = ? WHERE id = ? AND status IN ('pending','failed') AND attempts < ? AND (locked_until IS NULL OR locked_until < ?) AND (next_attempt_at IS NULL OR next_attempt_at <= ?)");
        $claim->execute([$this->stamp(self::CLAIM_SECONDS), $now, $id, self::MAX_ATTEMPTS, $now, $now]);
        if ($claim->rowCount() !== 1) {
            return null;
        }
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        $ch = $this->channels[$row['channel']] ?? null;
        if ($ch === null || !$ch->isReady()) {
            $label = $ch ? $ch->label() : (string) $row['channel'];
            $this->finish($id, 'skipped', (int) $row['attempts'], $label . ' is switched off or not set up, so no message was sent.', null);
            $this->refreshOrder((int) $row['order_id']);
            return 'skipped';
        }

        try {
            $res = $ch->send(new Message((string) $row['subject'], (string) $row['message'], (string) $row['event'], (int) ($row['order_id'] ?? 0)));
        } catch (\Throwable $e) {
            Logger::error('Notification channel crashed', ['channel' => $row['channel'], 'error' => get_class($e)]);
            $res = SendResult::fail('The ' . $ch->label() . ' channel failed unexpectedly. We will try again.', true);
        }

        $attempts = (int) $row['attempts'] + 1;
        if ($res->ok) {
            $this->finish($id, 'sent', $attempts, null, null);
            $out = 'sent';
        } else {
            $error = Redactor::clean($res->error, $ch->secrets(), 240);
            $giveUp = !$res->retryable || $attempts >= self::MAX_ATTEMPTS;
            $next = null;
            if (!$giveUp) {
                $wait = max(self::BACKOFF_MINUTES[$attempts - 1] * 60, $res->retryAfter);
                $next = $this->stamp($wait);
            }
            // a failure that retrying cannot fix uses up all attempts at once
            $this->finish($id, 'failed', $giveUp ? max($attempts, self::MAX_ATTEMPTS) : $attempts, $error, $next);
            Logger::warning('Notification failed', ['channel' => $row['channel'], 'order_id' => $row['order_id'], 'attempt' => $attempts, 'error' => $error]);
            $out = 'failed';
        }
        $this->refreshOrder((int) $row['order_id']);
        return $out;
    }

    /**
     * "Retry notification" for one order: failed rows of channels that are ready get fresh attempts and are sent now.
     * @return array<int,array{channel:string,status:string,error:?string}>
     */
    public function retryOrder(int $orderId): array
    {
        $now = $this->stamp();
        $st = $this->pdo->prepare("SELECT id, channel FROM notification_outbox WHERE order_id = ? AND status = 'failed'");
        $st->execute([$orderId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ch = $this->channels[$r['channel']] ?? null;
            if ($ch === null || !$ch->isReady()) {
                $out[] = ['channel' => (string) $r['channel'], 'status' => 'failed', 'error' => ($ch ? $ch->label() : (string) $r['channel']) . ' is switched off or not set up.'];
                continue;
            }
            $this->pdo->prepare("UPDATE notification_outbox SET status = 'pending', attempts = 0, next_attempt_at = ?, locked_until = NULL, updated_at = ? WHERE id = ? AND status = 'failed'")->execute([$now, $now, (int) $r['id']]);
            $res = $this->deliver((int) $r['id']);
            $row = $this->row((int) $r['id']);
            $out[] = ['channel' => (string) $r['channel'], 'status' => $res ?? (string) ($row['status'] ?? 'failed'), 'error' => $row['last_error'] ?? null];
        }
        $this->refreshOrder($orderId);
        return $out;
    }

    // ---- the order's own notification status ---------------------------------------------------------------

    /** orders.notification_status: not_needed (nothing configured), pending (working), sent, failed (a channel gave up). */
    public function refreshOrder(int $orderId): void
    {
        $st = $this->pdo->prepare('SELECT channel, status, attempts, last_error FROM notification_outbox WHERE order_id = ? ORDER BY id');
        $st->execute([$orderId]);
        $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn(array $r): bool => $r['status'] !== 'skipped'));
        $status = 'not_needed';
        $error = null;
        if ($rows) {
            $gaveUp = array_values(array_filter($rows, static fn(array $r): bool => $r['status'] === 'failed' && (int) $r['attempts'] >= self::MAX_ATTEMPTS));
            $working = array_values(array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['pending', 'failed'], true) && (int) $r['attempts'] < self::MAX_ATTEMPTS));
            if ($gaveUp) {
                $status = 'failed';
                $error = $this->label((string) $gaveUp[0]['channel']) . ': ' . (string) $gaveUp[0]['last_error'];
            } elseif ($working) {
                $status = 'pending';
                foreach ($working as $w) {
                    if ($w['last_error']) {
                        $error = $this->label((string) $w['channel']) . ': ' . (string) $w['last_error'];
                        break;
                    }
                }
            } else {
                $status = 'sent';
            }
        }
        $u = $this->pdo->prepare('UPDATE orders SET notification_status = ?, notification_error = ? WHERE id = ?');
        $u->execute([$status, $error === null ? null : mb_substr($error, 0, 250), $orderId]);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function label(string $channel): string
    {
        return isset($this->channels[$channel]) ? $this->channels[$channel]->label() : $channel;
    }

    private function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM notification_outbox WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private function finish(int $id, string $status, int $attempts, ?string $error, ?string $next): void
    {
        $now = $this->stamp();
        $st = $this->pdo->prepare('UPDATE notification_outbox SET status = ?, attempts = ?, last_error = ?, next_attempt_at = ?, locked_until = NULL, sent_at = ?, updated_at = ? WHERE id = ?');
        $st->execute([$status, $attempts, $error, $next, $status === 'sent' ? $now : null, $now, $id]);
    }

    private function stamp(int $plusSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', ($this->now)() + $plusSeconds);
    }

    /** @return resource|false|null a held lock, false when another run has it, null-safe when no lock file is possible (then we just run) */
    private function takeLock()
    {
        $dir = defined('PRIVATE_PATH') ? PRIVATE_PATH . '/storage' : sys_get_temp_dir();
        $f = @fopen($dir . '/notify.lock', 'c');
        if ($f === false) {
            return null;
        }
        if (!flock($f, LOCK_EX | LOCK_NB)) {
            fclose($f);
            return false;
        }
        return $f;
    }
}

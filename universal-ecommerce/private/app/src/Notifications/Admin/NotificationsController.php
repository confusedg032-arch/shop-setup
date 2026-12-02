<?php
declare(strict_types=1);

namespace App\Notifications\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Core\App;
use App\Notifications\Events;
use App\Notifications\Message;
use App\Notifications\Redactor;
use App\Notifications\Runner;
use App\Notifications\Slot;
use PDO;

final class NotificationsController
{
    private const TEST_LIMIT = 5; // per admin per minute

    /**
     * POST /admin/notifications/test/{channel}: one fixed test message. Only for a channel that is switched on and set up.
     * "whatsapp" sends to every owner number that is ready and answers for each number.
     */
    public static function test(array $params, array $auth): void
    {
        $svc = Runner::service();
        $name = (string) ($params['channel'] ?? '');
        $targets = $svc->group($name);
        $label = $targets ? $svc->groupLabel($name) : '';
        if (!$targets) {
            $ch = $svc->channel($name);
            if ($ch === null) {
                Http::fail(404, 'not_found', 'That channel does not exist.');
            }
            $targets = [$ch];
            $label = $ch->label();
        }
        $targets = array_values(array_filter($targets, static fn($c): bool => !($c instanceof Slot) || $c->occupied()));
        $ready = array_values(array_filter($targets, static fn($c): bool => $c->isReady()));
        if (!$ready) {
            Http::fail(422, 'channel_not_ready', $label . ' is switched off or not fully set up. Switch it on, fill in every field, save, then test again.');
        }
        $pdo = App::db();
        $uid = (int) $auth['user']['id'];
        $st = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE action = ? AND user_id = ? AND created_at >= ?");
        $st->execute([Audit::NOTIFICATION_TEST, $uid, gmdate('Y-m-d H:i:s', time() - 60)]);
        if ((int) $st->fetchColumn() >= self::TEST_LIMIT) {
            Http::fail(429, 'rate_limited', 'Too many test messages. Wait a minute and try again.');
        }
        Audit::log(Audit::NOTIFICATION_TEST, $uid, $name);

        $results = [];
        foreach ($ready as $ch) {
            try {
                $res = $ch->send(new Message('Test message', "Test message\nIf you can read this, " . $label . " alerts from your shop are working."));
                $results[] = ['label' => $ch->label(), 'sent' => $res->ok, 'message' => $res->ok ? '' : Redactor::clean($res->error, $ch->secrets(), 240)];
            } catch (\Throwable $e) {
                $results[] = ['label' => $ch->label(), 'sent' => false, 'message' => 'The test failed unexpectedly. Check the settings and try again.'];
            }
        }
        $okCount = count(array_filter($results, static fn(array $r): bool => $r['sent']));
        if (count($results) === 1) {
            Http::ok(['sent' => $results[0]['sent'], 'message' => $results[0]['sent'] ? 'The test message was sent. Check ' . $label . '.' : $results[0]['message'], 'results' => $results]);
        }
        $msg = $okCount === count($results) ? 'The test message was sent to all ' . $okCount . ' numbers. Check ' . $label . '.' : 'Sent to ' . $okCount . ' of ' . count($results) . ' numbers.';
        foreach ($results as $r) {
            if (!$r['sent']) {
                $msg .= ' ' . $r['label'] . ': ' . $r['message'];
            }
        }
        $skipped = count($targets) - count($ready);
        Http::ok(['sent' => $okCount === count($results), 'message' => $msg . ($skipped > 0 ? ' ' . $skipped . ' number(s) were not tested because the channel is not ready for them.' : ''), 'results' => $results]);
    }

    /** GET /admin/notifications/outbox?status=&channel=&page=&per_page= */
    public static function outbox(array $params, array $auth): void
    {
        [$page, $per] = Http::paging();
        $where = [];
        $args = [];
        $status = (string) ($_GET['status'] ?? '');
        if (in_array($status, ['pending', 'sent', 'failed', 'skipped'], true)) {
            $where[] = 'o.status = ?';
            $args[] = $status;
        }
        $channel = (string) ($_GET['channel'] ?? '');
        if ($channel !== '' && preg_match('/^[a-z]{2,20}$/D', $channel)) {
            $where[] = 'o.channel = ?';
            $args[] = $channel;
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $pdo = App::db();
        $c = $pdo->prepare("SELECT COUNT(*) FROM notification_outbox o $w");
        $c->execute($args);
        $total = (int) $c->fetchColumn();
        $st = $pdo->prepare("SELECT o.id, o.event, o.order_id, ord.order_number, o.channel, o.subject, o.status, o.attempts, o.last_error, o.next_attempt_at, o.created_at, o.sent_at FROM notification_outbox o LEFT JOIN orders ord ON ord.id = o.order_id $w ORDER BY o.id DESC LIMIT " . (int) $per . ' OFFSET ' . (int) (($page - 1) * $per));
        $st->execute($args);
        $svc = Runner::service();
        $labelOf = static fn(string $c): string => $svc->channel($c)?->label() ?? $c;
        $iso = static fn(?string $t): ?string => ($t === null || $t === '' || ($u = strtotime($t . ' UTC')) === false) ? null : gmdate('Y-m-d\TH:i:s\Z', $u);
        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'event' => (string) $r['event'],
            'event_label' => Events::LABELS[$r['event']] ?? (string) $r['event'],
            'order_id' => $r['order_id'] === null ? null : (int) $r['order_id'],
            'order_number' => $r['order_number'] === null ? null : (int) $r['order_number'],
            'channel' => (string) $r['channel'],
            'channel_label' => $labelOf((string) $r['channel']),
            'subject' => (string) $r['subject'],
            'status' => (string) $r['status'],
            'attempts' => (int) $r['attempts'],
            'last_error' => $r['last_error'] === null ? null : Redactor::clean((string) $r['last_error']),
            'next_attempt_at' => $iso($r['next_attempt_at']),
            'created_at' => $iso($r['created_at']),
            'sent_at' => $iso($r['sent_at']),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        Http::ok(['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $per))]]);
    }

    /** POST /admin/orders/{id}/notifications/retry */
    public static function retryOrder(array $params, array $auth): void
    {
        $id = (int) ($params['id'] ?? 0);
        $pdo = App::db();
        $st = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE id = ?');
        $st->execute([$id]);
        if ((int) $st->fetchColumn() === 0) {
            Http::fail(404, 'not_found', 'That order does not exist.');
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM notification_outbox WHERE order_id = ? AND status = 'failed'");
        $st->execute([$id]);
        if ((int) $st->fetchColumn() === 0) {
            Http::fail(422, 'nothing_to_retry', 'No failed notification for this order.');
        }
        Audit::log(Audit::NOTIFICATION_RETRY, (int) $auth['user']['id'], 'order ' . $id);
        $results = Runner::service()->retryOrder($id);
        $st = $pdo->prepare('SELECT notification_status, notification_error FROM orders WHERE id = ?');
        $st->execute([$id]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        Http::ok(['results' => $results, 'notification_status' => (string) $o['notification_status'], 'notification_error' => $o['notification_error']]);
    }
}

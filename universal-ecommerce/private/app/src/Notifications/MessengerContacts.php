<?php
declare(strict_types=1);

namespace App\Notifications;

use PDO;

/** The people who recently messaged the Page: only their page-scoped ID, a display name if Meta gave one, and when. Newest 20 only. */
final class MessengerContacts
{
    public const KEEP = 20;

    public function __construct(private PDO $pdo)
    {
    }

    public function exists(string $psid): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM messenger_contacts WHERE psid = ?');
        $st->execute([$psid]);
        return (int) $st->fetchColumn() > 0;
    }

    /** One row per person: a second message from the same person updates the row. */
    public function record(string $psid, ?string $name, int $unixTime): void
    {
        $t = gmdate('Y-m-d H:i:s', $unixTime);
        $now = gmdate('Y-m-d H:i:s');
        $name = $name === null ? null : mb_substr(trim($name), 0, 120);
        $up = $this->pdo->prepare('UPDATE messenger_contacts SET last_message_at = CASE WHEN last_message_at < ? THEN ? ELSE last_message_at END, message_count = message_count + 1, display_name = COALESCE(?, display_name), updated_at = ? WHERE psid = ?');
        $up->execute([$t, $t, $name === '' ? null : $name, $now, $psid]);
        if ($up->rowCount() === 0 && !$this->exists($psid)) {
            try {
                $this->pdo->prepare('INSERT INTO messenger_contacts (psid, display_name, last_message_at, message_count, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)')
                    ->execute([$psid, $name === '' ? null : $name, $t, $now, $now]);
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') { // two messages from a new person arriving together: the other request won, fine
                    throw $e;
                }
            }
        }
        $this->prune();
    }

    private function prune(): void
    {
        $st = $this->pdo->query('SELECT id FROM messenger_contacts ORDER BY last_message_at DESC, id DESC');
        $ids = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
        foreach (array_slice($ids, self::KEEP) as $id) {
            $this->pdo->prepare('DELETE FROM messenger_contacts WHERE id = ?')->execute([(int) $id]);
        }
    }

    /** @return array<int,array{psid:string,display_name:?string,last_message_at:string,message_count:int}> newest first */
    public function recent(): array
    {
        $st = $this->pdo->query('SELECT psid, display_name, last_message_at, message_count FROM messenger_contacts ORDER BY last_message_at DESC, id DESC LIMIT ' . self::KEEP);
        return array_map(static fn(array $r): array => [
            'psid' => (string) $r['psid'],
            'display_name' => $r['display_name'] === null ? null : (string) $r['display_name'],
            'last_message_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($r['last_message_at'] . ' UTC')),
            'message_count' => (int) $r['message_count'],
        ], $st ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    }
}

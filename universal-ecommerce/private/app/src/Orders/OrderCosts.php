<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\App;
use App\Http\ApiException;
use PDO;

/**
 * Extra costs of a whole order (foundation F5): packaging, or anything else the shop spends on this order
 * besides the goods. Profit reports add these up; the order total the customer paid never changes.
 */
final class OrderCosts
{
    public const KINDS = ['packaging', 'other'];

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /** @return array[] the order's costs, oldest first */
    public function rows(int $orderId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM order_costs WHERE order_id = ? ORDER BY id');
        $st->execute([$orderId]);
        return array_map([$this, 'view'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The total in cents, for the profit report. */
    public function total(int $orderId): int
    {
        $st = $this->pdo->prepare('SELECT amount FROM order_costs WHERE order_id = ?');
        $st->execute([$orderId]);
        $cents = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $amount) {
            $cents += (int) Money::cents($amount);
        }
        return $cents;
    }

    /** Adds one cost. Throws a 422 with field errors when the input is not usable. */
    public function add(int $orderId, array $in, ?int $adminId = null): array
    {
        $errors = [];
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE id = ?');
        $st->execute([$orderId]);
        if ((int) $st->fetchColumn() < 1) {
            throw new ApiException(404, 'not_found', 'That order does not exist.');
        }
        $kind = $in['kind'] ?? 'other';
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            $errors['kind'] = 'Choose packaging or other.';
        }
        $amount = Money::cents($in['amount'] ?? null);
        if ($amount === null || $amount < 0) {
            $errors['amount'] = 'Enter an amount like 50 or 50.00 (zero or more).';
        }
        $label = isset($in['label']) && is_string($in['label']) ? trim($in['label']) : null;
        if ($label !== null && mb_strlen($label) > 100) {
            $errors['label'] = 'The name can be up to 100 characters.';
        }
        $note = isset($in['note']) && is_string($in['note']) ? trim($in['note']) : null;
        if ($note !== null && mb_strlen($note) > 500) {
            $errors['note'] = 'The note can be up to 500 characters.';
        }
        if ($errors) {
            throw new ApiException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO order_costs (order_id, kind, label, amount, note, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $kind, $label === '' ? null : $label, Money::dec($amount), $note === '' ? null : $note, $adminId, $now, $now]);

        return $this->view(['id' => (int) $this->pdo->lastInsertId(), 'order_id' => $orderId, 'kind' => $kind, 'label' => $label === '' ? null : $label,
            'amount' => Money::dec($amount), 'note' => $note === '' ? null : $note, 'created_by' => $adminId, 'created_at' => $now]);
    }

    /** Removes one cost of this order. False when it does not belong to the order. */
    public function remove(int $orderId, int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM order_costs WHERE id = ? AND order_id = ?');
        $st->execute([$id, $orderId]);
        return $st->rowCount() > 0;
    }

    private function view(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'label' => $r['label'],
            'amount' => Money::dec((int) Money::cents($r['amount'])),
            'note' => $r['note'],
            'created_by' => $r['created_by'] === null ? null : (int) $r['created_by'],
            'created_at' => $r['created_at'],
        ];
    }
}

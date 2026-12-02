<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\Db;
use PDO;

/** Everything an admin can do to an existing order. No delete: orders are only cancelled. */
final class OrderActions
{
    private OrderRepository $repo;

    public function __construct(private PDO $pdo, private StockPort $stock)
    {
        $this->repo = new OrderRepository($pdo);
    }

    public static function default(): self
    {
        $pdo = \App\Core\App::db();
        return new self($pdo, new DbStock($pdo));
    }

    public function repo(): OrderRepository
    {
        return $this->repo;
    }

    /**
     * Move an order to the next status.
     * $confirmPaid: for cash on delivery orders marked delivered, the admin confirms the cash was collected.
     * @return array the full order view
     */
    public function changeStatus(int $id, string $to, ?string $note, bool $confirmPaid, ?int $adminId): array
    {
        $o = $this->repo->row($id) ?? throw new OrderException(404, 'not_found', 'Order not found.');
        $from = (string) $o['order_status'];
        $note = self::cleanNote($note, 500, 'note');

        if (!in_array($to, StatusFlow::ALL, true)) {
            throw new OrderException(422, 'validation_failed', 'Choose a valid status.', ['status' => 'Unknown status.']);
        }
        if (!StatusFlow::canMove($from, $to)) {
            throw new OrderException(409, 'invalid_transition', StatusFlow::isFinal($from)
                ? "This order is already $from and cannot change."
                : "An order that is $from cannot move to $to.");
        }
        if (StatusFlow::needsNote($from, $to) && $note === null) {
            throw new OrderException(422, 'validation_failed', 'Please write why this shipped order is being cancelled.', ['note' => 'A note is required to cancel a shipped order.']);
        }

        Db::transaction($this->pdo, function () use ($id, $o, $from, $to, $note, $confirmPaid, $adminId): void {
            // The status in the WHERE makes this a compare-and-swap: of two people clicking at once, only one row changes.
            $st = $this->pdo->prepare('UPDATE orders SET order_status = ?, updated_at = ? WHERE id = ? AND order_status = ?');
            $st->execute([$to, gmdate('Y-m-d H:i:s'), $id, $from]);
            if ($st->rowCount() !== 1) {
                throw new OrderException(409, 'status_conflict', 'Someone else just changed this order. Reload and check its status.');
            }
            $this->repo->addEvent($id, 'status', $from, $to, $note, $adminId);

            if ($to === 'cancelled') {
                $returned = 0;
                foreach ($this->stock->heldForOrder($id) as $h) {
                    $this->stock->release($h['product_id'], $h['variant_id'], $h['qty'], 'cancel', $id, 'Order #' . $o['order_number'] . ' cancelled', $adminId);
                    $returned += $h['qty'];
                }
                if ($returned > 0) {
                    $this->repo->addEvent($id, 'stock', null, (string) $returned, 'Stock returned: ' . $returned . ' item' . ($returned === 1 ? '' : 's'), $adminId);
                }
            }
            if ($to === 'delivered' && $confirmPaid && $o['payment_method'] === 'cod' && $o['payment_status'] !== 'paid') {
                $pay = $this->pdo->prepare("UPDATE orders SET payment_status = 'paid', updated_at = ? WHERE id = ? AND payment_status <> 'paid'");
                $pay->execute([gmdate('Y-m-d H:i:s'), $id]);
                if ($pay->rowCount() === 1) {
                    $this->repo->addEvent($id, 'payment', (string) $o['payment_status'], 'paid', 'Cash collected on delivery', $adminId);
                }
            }
        });

        $view = (array) $this->repo->view($id);
        Hooks::dispatch('status_changed', $view, $from, $to);
        return $view;
    }

    /** Manual payment change. A note is always required. Gateway-confirmed payments are locked. */
    public function updatePayment(int $id, string $status, ?string $reference, ?string $note, ?int $adminId): array
    {
        $o = $this->repo->row($id) ?? throw new OrderException(404, 'not_found', 'Order not found.');
        if (OrderRepository::paymentLocked($o)) {
            throw new OrderException(409, 'payment_locked', 'This payment was confirmed by the payment gateway and cannot be edited.');
        }
        $fields = [];
        if (!in_array($status, ['paid', 'pending_verification', 'failed', 'unpaid'], true)) {
            $fields['payment_status'] = 'Choose paid, pending verification, failed or unpaid.';
        }
        $note = self::cleanNote($note, 500, 'note');
        if ($note === null) {
            $fields['note'] = 'Write a short note saying why you are changing the payment.';
        }
        $reference = $reference === null ? null : trim($reference);
        if ($reference !== null && $reference !== '' && !preg_match('/^[A-Za-z0-9\-_.]{3,100}$/D', $reference)) {
            $fields['reference'] = 'Use letters, digits, dashes or dots (3 to 100 characters).';
        }
        if ($fields) {
            throw new OrderException(422, 'validation_failed', 'Please fix the highlighted fields.', $fields);
        }
        $newRef = ($reference === null || $reference === '') ? $o['payment_reference'] : $reference;
        $from = (string) $o['payment_status'];
        if ($from === $status && (string) $newRef === (string) $o['payment_reference']) {
            // Also keeps MySQL honest: an UPDATE that changes no value reports 0 rows, which would look like a conflict.
            throw new OrderException(422, 'validation_failed', 'The payment already has this status. Change the status or the reference, or add an internal note instead.', ['payment_status' => 'Already ' . $status . '.']);
        }
        Db::transaction($this->pdo, function () use ($id, $status, $newRef, $from, $note, $adminId): void {
            $st = $this->pdo->prepare('UPDATE orders SET payment_status = ?, payment_reference = ?, updated_at = ? WHERE id = ? AND payment_status = ?');
            $st->execute([$status, $newRef, gmdate('Y-m-d H:i:s'), $id, $from]);
            if ($st->rowCount() !== 1) {
                throw new OrderException(409, 'status_conflict', 'Someone else just changed this payment. Reload and check.');
            }
            $this->repo->addEvent($id, 'payment', $from, $status, $note, $adminId);
        });
        return (array) $this->repo->view($id);
    }

    /** Sets the standing internal note and records it on the timeline. An empty note clears it. */
    public function setNote(int $id, ?string $note, ?int $adminId): array
    {
        $o = $this->repo->row($id) ?? throw new OrderException(404, 'not_found', 'Order not found.');
        $note = self::cleanNote($note, 2000, 'note');
        Db::transaction($this->pdo, function () use ($id, $note, $adminId): void {
            $this->pdo->prepare('UPDATE orders SET admin_note = ?, updated_at = ? WHERE id = ?')->execute([$note, gmdate('Y-m-d H:i:s'), $id]);
            $this->repo->addEvent($id, 'note', null, null, $note ?? '(note cleared)', $adminId);
        });
        return (array) $this->repo->view($id);
    }

    /** Edit customer and address text before the parcel ships. Money, items and status cannot be touched here. */
    public function editDetails(int $id, array $in, ?int $adminId): array
    {
        $o = $this->repo->row($id) ?? throw new OrderException(404, 'not_found', 'Order not found.');
        if (!StatusFlow::canEditDetails((string) $o['order_status'])) {
            throw new OrderException(409, 'not_editable', 'These details cannot be changed after the order has shipped or been closed.');
        }
        $limits = ['customer_name' => 150, 'phone' => 20, 'email' => 190, 'address_line' => 500, 'area' => 100, 'district' => 100, 'customer_note' => 1000];
        $new = [];
        $fields = [];
        foreach ($limits as $k => $max) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = is_string($in[$k]) ? trim($in[$k]) : '';
            if ($k === 'phone') {
                $n = Phone::normalize($v);
                $n === null ? $fields[$k] = 'Enter a Bangladesh mobile number like 01712345678.' : $new[$k] = $n;
            } elseif ($k === 'email') {
                ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) ? $fields[$k] = 'Enter a valid email address or leave it empty.' : $new[$k] = $v === '' ? null : $v;
            } elseif ($k === 'customer_note') {
                mb_strlen($v) > $max ? $fields[$k] = 'Too long.' : $new[$k] = $v === '' ? null : $v;
            } elseif ($v === '' || mb_strlen($v) > $max) {
                $fields[$k] = 'Required, up to ' . $max . ' characters.';
            } else {
                $new[$k] = $v;
            }
        }
        if ($fields) {
            throw new OrderException(422, 'validation_failed', 'Please fix the highlighted fields.', $fields);
        }
        $changes = [];
        foreach ($new as $k => $v) {
            if ((string) $o[$k] !== (string) $v) {
                $changes[$k] = $v;
            }
        }
        if (!$changes) {
            return (array) $this->repo->view($id);
        }
        Db::transaction($this->pdo, function () use ($id, $o, $changes, $adminId): void {
            $set = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($changes)));
            $st = $this->pdo->prepare("UPDATE orders SET $set, updated_at = ? WHERE id = ? AND order_status IN ('new', 'confirmed', 'packed')");
            $st->execute([...array_values($changes), gmdate('Y-m-d H:i:s'), $id]);
            if ($st->rowCount() !== 1) {
                throw new OrderException(409, 'not_editable', 'These details cannot be changed after the order has shipped or been closed.');
            }
            $lines = [];
            foreach ($changes as $k => $v) {
                $lines[] = $k . ': ' . mb_substr((string) $o[$k], 0, 80) . ' -> ' . mb_substr((string) $v, 0, 80);
            }
            $this->repo->addEvent($id, 'edit', implode(', ', array_keys($changes)), null, implode('; ', $lines), $adminId);
        });
        return (array) $this->repo->view($id);
    }

    private static function cleanNote(?string $note, int $max, string $field): ?string
    {
        $note = $note === null ? null : trim($note);
        if ($note === null || $note === '') {
            return null;
        }
        if (mb_strlen($note) > $max) {
            throw new OrderException(422, 'validation_failed', 'The note is too long.', [$field => "Up to $max characters."]);
        }
        return $note;
    }
}

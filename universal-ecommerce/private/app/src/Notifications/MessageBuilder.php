<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Orders\Money;
use PDO;

/**
 * Builds the alert text for one order. One builder for every channel: plain text, short lines, scannable on a phone.
 * Reads the order straight from the database, so it does not depend on what a hook passed in.
 */
final class MessageBuilder
{
    public const METHODS = ['cod' => 'Cash on delivery', 'bkash' => 'bKash', 'nagad' => 'Nagad'];
    public const PAY_STATUS = ['unpaid' => 'not paid yet', 'pending_verification' => 'waiting to be checked', 'paid' => 'paid', 'failed' => 'failed', 'refunded' => 'refunded'];

    public function __construct(private PDO $pdo, private string $shopName, private string $timeZone, private string $appUrl)
    {
    }

    /** @return array{subject:string,text:string}|null null when the order does not exist */
    public function build(string $event, int $orderId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $st->execute([$orderId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT product_name, variant_label, quantity, line_total FROM order_items WHERE order_id = ? ORDER BY id');
        $st->execute([$orderId]);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);

        $no = (string) ($o['order_number'] ?? $o['id']);
        $title = match ($event) {
            Events::PAYMENT_NEEDS_VERIFICATION => "Payment needs checking: order #$no",
            Events::ORDER_CANCELLED => "Order cancelled: #$no",
            default => "New order #$no",
        };
        $total = self::bdt((string) $o['total']);

        $head = [$title, 'Time: ' . $this->when((string) $o['created_at']), 'Customer: ' . $this->one((string) $o['customer_name'], 100), 'Phone: ' . $o['phone'],
            'Address: ' . $this->one((string) $o['address_line'], 300) . ', ' . $this->one((string) $o['area'], 60) . ', ' . $this->one((string) $o['district'], 60)];

        $itemLines = [];
        foreach ($items as $it) {
            $label = trim((string) ($it['variant_label'] ?? ''));
            $itemLines[] = '- ' . (int) $it['quantity'] . ' x ' . $this->one((string) $it['product_name'], 100) . ($label !== '' ? ' (' . $this->one($label, 80) . ')' : '') . ' = ' . self::bdt((string) $it['line_total']);
        }

        $tail = ['Subtotal: ' . self::bdt((string) $o['subtotal'])];
        if ((int) Money::cents((string) $o['discount_total']) > 0) {
            $tail[] = 'Discount' . (!empty($o['coupon_code']) ? ' (' . $this->one((string) $o['coupon_code']) . ')' : '') . ': -' . self::bdt((string) $o['discount_total']);
        }
        $tail[] = 'Delivery: ' . self::bdt((string) $o['delivery_charge']);
        $tail[] = 'TOTAL: ' . $total;
        $method = self::METHODS[$o['payment_method']] ?? (string) $o['payment_method'];
        $tail[] = 'Payment: ' . $method . ', ' . (self::PAY_STATUS[$o['payment_status']] ?? (string) $o['payment_status']);
        if (!empty($o['payment_reference'])) {
            $tail[] = 'Transaction ID: ' . $this->one((string) $o['payment_reference']);
        }
        if (!empty($o['payment_sender'])) {
            $tail[] = 'Sender number: ' . $this->one((string) $o['payment_sender']);
        }
        if (!empty($o['customer_note'])) {
            $tail[] = 'Note: ' . $this->one((string) $o['customer_note'], 300);
        }
        $tail[] = 'Open: ' . rtrim($this->appUrl, '/') . '/admin/orders/' . $orderId;

        // Keep the whole text safe for Telegram (the strictest channel): drop items from the end if it would be too long.
        $lines = array_merge($head, ['Items:'], $itemLines, $tail);
        $max = TelegramChannel::CUT_AT - 100;
        $dropped = 0;
        while (mb_strlen(implode("\n", $lines)) > $max && $itemLines) {
            array_pop($itemLines);
            $dropped++;
            $lines = array_merge($head, ['Items:'], $itemLines, ['… and ' . $dropped . ' more item(s), see the order'], $tail);
        }

        return ['subject' => $this->shopName . ' – ' . $title . ' (' . $total . ')', 'text' => implode("\n", $lines)];
    }

    /** "BDT 1,250.00" */
    public static function bdt(string $amount): string
    {
        $c = Money::cents($amount);
        return 'BDT ' . number_format(($c ?? 0) / 100, 2, '.', ',');
    }

    private function when(string $utc): string
    {
        try {
            $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
            return $d->setTimezone(new \DateTimeZone($this->timeZone))->format('j M Y, H:i');
        } catch (\Throwable $e) {
            return $utc . ' UTC';
        }
    }

    /** Customer text on one line (line breaks would break the layout). It is escaped later, by each channel. */
    private function one(string $s, int $max = 200): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}

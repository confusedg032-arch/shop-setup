<?php
declare(strict_types=1);

namespace App\Notifications;

use PDO;

/**
 * The one fixed WhatsApp template and the values that fill it.
 * The owner creates this template in Meta (category Utility). The text is shown in the admin to copy and paste.
 *
 * Design against Meta's template rules (checked in Meta's reference and in several provider guides on 2026-11-19, see HANDOVER-09):
 *  - the body cannot start or end with a variable, and needs much more fixed text than variables (here 5 variables and about 140 fixed characters);
 *  - body up to 1024 characters; a template and its variable values cannot contain line breaks, tabs or more than four spaces in a row,
 *    so the body is one line and every value is cleaned to one line;
 *  - name: lower-case letters, digits and underscores only.
 */
final class WhatsAppTemplate
{
    public const DEFAULT_NAME = 'shop_order_alert';
    public const DEFAULT_LANGUAGE = 'en';
    public const CATEGORY = 'Utility';
    public const BODY = 'Shop alert from your online store: {{1}}. Customer: {{2}}, phone: {{3}}. Order total: {{4}}. Payment: {{5}}. Open your shop admin to see the items and the delivery address.';

    /** What each variable holds, in order, with the sample value Meta asks for when the template is submitted. */
    public const VARIABLES = [
        ['n' => 1, 'label' => 'The alert', 'example' => 'New order #1001'],
        ['n' => 2, 'label' => 'Customer name', 'example' => 'Rahim Uddin'],
        ['n' => 3, 'label' => 'Customer phone', 'example' => '01712345678'],
        ['n' => 4, 'label' => 'Order total', 'example' => 'BDT 1,260.00'],
        ['n' => 5, 'label' => 'Payment', 'example' => 'bKash, waiting to be checked'],
    ];

    private const MAX = [1 => 80, 2 => 60, 3 => 30, 4 => 30, 5 => 80];

    /** For the admin screen. */
    public static function describe(): array
    {
        return ['name' => self::DEFAULT_NAME, 'language' => self::DEFAULT_LANGUAGE, 'category' => self::CATEGORY, 'body' => self::BODY, 'variables' => self::VARIABLES];
    }

    /**
     * The five values for one message. A real alert is read from the order; a test message gets clearly marked sample values.
     * @return string[] exactly five non-empty single-line strings
     */
    public static function values(PDO $pdo, Message $m): array
    {
        if ($m->orderId > 0 && Events::known($m->event)) {
            $st = $pdo->prepare('SELECT id, order_number, customer_name, phone, total, payment_method, payment_status FROM orders WHERE id = ?');
            $st->execute([$m->orderId]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if ($o) {
                $no = (string) ($o['order_number'] ?? $o['id']);
                $title = match ($m->event) {
                    Events::PAYMENT_NEEDS_VERIFICATION => "Payment needs checking, order #$no",
                    Events::ORDER_CANCELLED => "Order cancelled, #$no",
                    default => "New order #$no",
                };
                $pay = (MessageBuilder::METHODS[$o['payment_method']] ?? (string) $o['payment_method']) . ', ' . (MessageBuilder::PAY_STATUS[$o['payment_status']] ?? (string) $o['payment_status']);
                return self::clean([$title, (string) $o['customer_name'], (string) $o['phone'], MessageBuilder::bdt((string) $o['total']), $pay]);
            }
        }
        return self::clean(['Test message', 'Test customer', 'no phone', 'BDT 0.00', 'this is only a test']);
    }

    /** One line, no tabs or runs of spaces, cut to a safe length, never empty (Meta refuses an empty value). @param string[] $v @return string[] */
    public static function clean(array $v): array
    {
        $out = [];
        foreach (array_values($v) as $i => $s) {
            $s = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $s));
            $max = self::MAX[$i + 1] ?? 60;
            if (mb_strlen($s) > $max) {
                $s = rtrim(mb_substr($s, 0, $max - 1)) . '…';
            }
            $out[] = $s === '' ? '-' : $s;
        }
        return $out;
    }
}

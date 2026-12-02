<?php
declare(strict_types=1);

namespace App\Orders;

use App\Core\Env;
use PDO;

/** Streams the filtered order list as CSV. Rows are read in small chunks, so memory stays flat. */
final class CsvExport
{
    public const ROW_LIMIT = 5000;
    public const CHUNK = 500;

    public const HEADER = ['Order number', 'Date', 'Customer', 'Phone', 'Email', 'Address', 'Area', 'District', 'Items',
        'Subtotal', 'Discount', 'Delivery', 'Total', 'Coupon', 'Payment method', 'Payment status', 'Order status', 'Customer note'];

    /** $rowLimit and $chunk are only changed by tests. */
    public function __construct(private PDO $pdo, private int $rowLimit = self::ROW_LIMIT, private int $chunk = self::CHUNK)
    {
    }

    /**
     * A cell that starts with = + - @ (or a tab or carriage return) would run as a formula in a spreadsheet.
     * A leading apostrophe makes it plain text.
     */
    public static function safeCell(mixed $v): string
    {
        $s = (string) ($v ?? '');
        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'" . $s : $s;
    }

    /** How many rows would be exported (after the row limit). */
    public function count(array $filters): int
    {
        [$where, $params] = OrderRepository::where($filters);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM orders' . $where);
        $st->execute($params);
        return min($this->rowLimit, (int) $st->fetchColumn());
    }

    public static function filename(): string
    {
        return 'orders-' . (new \DateTimeImmutable('now', new \DateTimeZone(Env::timezone())))->format('Ymd-His') . '.csv';
    }

    /** @param callable(string):void $write receives raw CSV text (UTF-8 with a BOM first, so Excel reads Bangla names) */
    public function stream(array $filters, callable $write): int
    {
        [$where, $params] = OrderRepository::where($filters);
        $write("\xEF\xBB\xBF" . self::line(self::HEADER, false));
        $tz = new \DateTimeZone(Env::timezone());
        $sent = 0;
        $lastId = null;
        while ($sent < $this->rowLimit) {
            $limit = min($this->chunk, $this->rowLimit - $sent);
            $sql = 'SELECT * FROM orders' . $where . ($lastId === null ? '' : ($where === '' ? ' WHERE' : ' AND') . ' id < ' . (int) $lastId)
                . ' ORDER BY id DESC LIMIT ' . $limit;
            $st = $this->pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();
            if (!$rows) {
                break;
            }
            $summaries = $this->itemSummaries(array_map(static fn($r) => (int) $r['id'], $rows));
            foreach ($rows as $o) {
                $when = (new \DateTimeImmutable((string) $o['created_at'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H:i');
                $write(self::line([
                    $o['order_number'], $when, $o['customer_name'], $o['phone'], $o['email'],
                    $o['address_line'], $o['area'], $o['district'], $summaries[(int) $o['id']] ?? '',
                    Money::dec((int) Money::cents($o['subtotal'])), Money::dec((int) Money::cents($o['discount_total'])),
                    Money::dec((int) Money::cents($o['delivery_charge'])), Money::dec((int) Money::cents($o['total'])),
                    $o['coupon_code'], $o['payment_method'], $o['payment_status'], $o['order_status'], $o['customer_note'],
                ]));
                $lastId = (int) $o['id'];
                $sent++;
            }
            if (count($rows) < $limit) {
                break;
            }
        }
        return $sent;
    }

    /** @param int[] $ids @return array<int,string> */
    private function itemSummaries(array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->pdo->prepare("SELECT order_id, product_name, variant_label, quantity FROM order_items WHERE order_id IN ($in) ORDER BY id");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['order_id']][] = (int) $r['quantity'] . ' x ' . $r['product_name'] . ($r['variant_label'] ? ' (' . $r['variant_label'] . ')' : '');
        }
        return array_map(static fn(array $l): string => implode('; ', $l), $out);
    }

    private static function line(array $cells, bool $safe = true): string
    {
        $out = [];
        foreach ($cells as $c) {
            $s = $safe ? self::safeCell($c) : (string) $c;
            $out[] = '"' . str_replace('"', '""', $s) . '"';
        }
        return implode(',', $out) . "\r\n";
    }
}

<?php
declare(strict_types=1);

namespace App\Coupons;

use App\Customers\SearchText;
use App\Http\ApiException;
use App\Orders\Money;
use PDO;

/**
 * Admin side of coupons: list, read, create, update, activate/deactivate, delete, redemptions.
 * Times: stored in UTC; the API sends ISO UTC ("2026-12-01T18:00:00Z"). Input may be ISO with an offset or Z, or a plain
 * "2026-12-01 18:00" / "2026-12-01T18:00", which is read as Asia/Dhaka time (that is what the admin form shows).
 */
final class Coupons
{
    public const STATUSES = ['active', 'scheduled', 'expired', 'inactive'];
    private const MAX_MONEY = 9999999999;

    public function __construct(private PDO $pdo)
    {
    }

    // ---- reading ---------------------------------------------------------------------------------------------

    /** @return array{items:array,pagination:array} */
    public function list(array $f, int $page, int $perPage): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $where = ['1=1'];
        $args = [];
        $errors = [];
        $q = isset($f['search']) && is_string($f['search']) ? trim($f['search']) : '';
        if ($q !== '') {
            $where[] = "c.code LIKE ? ESCAPE '!'";
            $args[] = SearchText::contains($q);
        }
        if (isset($f['status']) && $f['status'] !== '') {
            $expired = 'c.ends_at IS NOT NULL AND c.ends_at < ?';
            $future = 'c.starts_at IS NOT NULL AND c.starts_at > ?';
            switch ($f['status']) {
                case 'inactive':
                    $where[] = 'c.is_active = 0';
                    break;
                case 'expired':
                    $where[] = "c.is_active = 1 AND ($expired)";
                    $args[] = $now;
                    break;
                case 'scheduled':
                    $where[] = "c.is_active = 1 AND ($future) AND NOT ($expired)";
                    array_push($args, $now, $now);
                    break;
                case 'active':
                    $where[] = "c.is_active = 1 AND NOT ($future) AND NOT ($expired)";
                    array_push($args, $now, $now);
                    break;
                default:
                    $errors['status'] = 'Status must be active, scheduled, expired or inactive.';
            }
        }
        if ($errors) {
            throw new ApiException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
        }
        $w = implode(' AND ', $where);
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM coupons c WHERE $w");
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $st = $this->pdo->prepare("SELECT c.* FROM coupons c WHERE $w ORDER BY c.id DESC LIMIT $perPage OFFSET $offset");
        $st->execute($args);
        $items = array_map(fn(array $r): array => $this->view($r, $now), $st->fetchAll(PDO::FETCH_ASSOC));
        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $perPage))]];
    }

    /** One coupon with usage numbers; null when missing. */
    public function get(int $id): ?array
    {
        $r = $this->row($id);
        if ($r === null) {
            return null;
        }
        $v = $this->view($r, gmdate('Y-m-d H:i:s'));
        $st = $this->pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN released_at IS NULL THEN discount_amount ELSE 0 END), 0) AS given FROM coupon_redemptions WHERE coupon_id = ?');
        $st->execute([$id]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        $v['redemptions_count'] = (int) $u['n'];
        $v['discount_given_total'] = Money::dec((int) Money::cents($u['given']));
        return $v;
    }

    /** @return array{items:array,pagination:array}|null null when the coupon does not exist */
    public function redemptions(int $id, int $page, int $perPage): ?array
    {
        if ($this->row($id) === null) {
            return null;
        }
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $n = $this->pdo->prepare('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?');
        $n->execute([$id]);
        $total = (int) $n->fetchColumn();
        $st = $this->pdo->prepare(
            "SELECT r.*, o.order_number FROM coupon_redemptions r LEFT JOIN orders o ON o.id = r.order_id
             WHERE r.coupon_id = ? ORDER BY r.id DESC LIMIT $perPage OFFSET $offset"
        );
        $st->execute([$id]);
        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'order_id' => (int) $r['order_id'],
            'order_number' => $r['order_number'] === null ? null : (int) $r['order_number'],
            'customer_phone' => (string) $r['customer_phone'],
            'discount_amount' => Money::dec((int) Money::cents($r['discount_amount'])),
            'created_at' => self::iso($r['created_at']),
            'released' => $r['released_at'] !== null,
            'released_at' => self::iso($r['released_at']),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $perPage))]];
    }

    // ---- writing ---------------------------------------------------------------------------------------------

    public function create(array $in): array
    {
        $errors = [];
        $d = $this->validate($in, null, $errors);
        if ($errors) {
            throw self::invalid($errors);
        }
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare(
                'INSERT INTO coupons (code, discount_type, discount_value, min_subtotal, max_discount, usage_limit, per_customer_limit, used_count, starts_at, ends_at, is_active, description, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
            )->execute([$d['code'], $d['type'], Money::dec($d['value_c']), self::dec($d['min_c']), self::dec($d['max_c']), $d['usage_limit'], $d['per_customer_limit'],
                $d['starts_at'], $d['ends_at'], $d['is_active'] ? 1 : 0, $d['description'], $now, $now]);
        } catch (\PDOException $e) {
            if (self::isDuplicate($e)) {
                throw self::invalid(['code' => 'This code already exists.']);
            }
            throw $e;
        }
        return $this->get((int) $this->pdo->lastInsertId()) ?? [];
    }

    /** Partial update. The code cannot change once it has been redeemed. */
    public function update(int $id, array $in): array
    {
        $cur = $this->row($id) ?? throw new ApiException(404, 'not_found', 'That coupon does not exist.');
        $errors = [];
        $d = $this->validate($in, $cur, $errors);
        if (!$in) {
            $errors['code'] = 'Send at least one field to change.';
        }
        if (isset($d['code']) && $d['code'] !== $cur['code'] && $this->redemptionCount($id) > 0) {
            $errors['code'] = 'This code has been used on orders, so it cannot be changed. Create a new code instead.';
        }
        if ($errors) {
            throw self::invalid($errors);
        }
        $map = ['code' => 'code', 'type' => 'discount_type', 'usage_limit' => 'usage_limit', 'per_customer_limit' => 'per_customer_limit', 'starts_at' => 'starts_at', 'ends_at' => 'ends_at', 'description' => 'description'];
        $cols = [];
        $vals = [];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $d)) {
                $cols[] = "$col = ?";
                $vals[] = $d[$k];
            }
        }
        foreach (['value_c' => 'discount_value', 'min_c' => 'min_subtotal', 'max_c' => 'max_discount'] as $k => $col) {
            if (array_key_exists($k, $d)) {
                $cols[] = "$col = ?";
                $vals[] = self::dec($d[$k]);
            }
        }
        if (array_key_exists('is_active', $d)) {
            $cols[] = 'is_active = ?';
            $vals[] = $d['is_active'] ? 1 : 0;
        }
        $cols[] = 'updated_at = ?';
        $vals[] = gmdate('Y-m-d H:i:s');
        $vals[] = $id;
        try {
            $this->pdo->prepare('UPDATE coupons SET ' . implode(', ', $cols) . ' WHERE id = ?')->execute($vals);
        } catch (\PDOException $e) {
            if (self::isDuplicate($e)) {
                throw self::invalid(['code' => 'This code already exists.']);
            }
            throw $e;
        }
        return $this->get($id) ?? [];
    }

    public function setActive(int $id, bool $active): array
    {
        $this->row($id) ?? throw new ApiException(404, 'not_found', 'That coupon does not exist.');
        $this->pdo->prepare('UPDATE coupons SET is_active = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
        return $this->get($id) ?? [];
    }

    /** Refused when the code was ever redeemed (even if released). Returns the deleted code. */
    public function delete(int $id): string
    {
        $cur = $this->row($id) ?? throw new ApiException(404, 'not_found', 'That coupon does not exist.');
        $n = $this->redemptionCount($id);
        if ($n > 0) {
            throw new ApiException(409, 'coupon_used', "This code has been used on $n order" . ($n === 1 ? '' : 's') . ' and cannot be deleted. Deactivate it instead.');
        }
        $this->pdo->prepare('DELETE FROM coupons WHERE id = ?')->execute([$id]);
        return (string) $cur['code'];
    }

    // ---- internals -------------------------------------------------------------------------------------------

    private function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM coupons WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function redemptionCount(int $id): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?');
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    /** Fields present in $in are checked. On create ($cur null) the defaults fill the gaps. */
    private function validate(array $in, ?array $cur, array &$e): array
    {
        $new = $cur === null;
        $has = static fn(string $k): bool => $new || array_key_exists($k, $in);
        $d = [];

        if ($has('code')) {
            $raw = $in['code'] ?? null;
            $c = is_string($raw) ? CouponRules::normalizeCode($raw) : null;
            if ($c === null) {
                $e['code'] = 'Use 3 to 30 letters, digits, hyphens or underscores (no spaces).';
            } else {
                $d['code'] = $c;
            }
        }
        $type = $in['type'] ?? ($cur['discount_type'] ?? null);
        if ($has('type')) {
            if (!in_array($type, ['percent', 'fixed'], true)) {
                $e['type'] = 'Choose percent or fixed.';
            } else {
                $d['type'] = $type;
            }
        }
        $typeOk = in_array($type, ['percent', 'fixed'], true) ? $type : null;
        if ($has('value')) {
            $v = self::money($in['value'] ?? null);
            if ($v === null || $v <= 0) {
                $e['value'] = 'Enter a number above 0 (up to two decimals).';
            } elseif ($typeOk === 'percent' && ($v < 100 || $v > 10000)) {
                $e['value'] = 'A percent discount must be from 1 to 100.';
            } else {
                $d['value_c'] = $v;
            }
        } elseif ($cur !== null && array_key_exists('type', $d) && $d['type'] === 'percent') {
            $v = (int) Money::cents($cur['discount_value']);
            if ($v < 100 || $v > 10000) {
                $e['value'] = 'A percent discount must be from 1 to 100. Change the value too.';
            }
        }
        if ($has('min_subtotal')) {
            $d['min_c'] = $this->optionalMoney($in, 'min_subtotal', $e, 'Minimum subtotal', true);
        }
        if ($has('max_discount')) {
            $m = $this->optionalMoney($in, 'max_discount', $e, 'Maximum discount', false);
            if ($m !== null && $typeOk === 'fixed') {
                $e['max_discount'] = 'A maximum discount only applies to percent codes.';
            } else {
                $d['max_c'] = $m;
            }
        } elseif ($typeOk === 'fixed' && $cur !== null && $cur['max_discount'] !== null && array_key_exists('type', $d)) {
            $d['max_c'] = null; // switching to fixed drops the percent-only cap
        }
        foreach (['usage_limit' => 'Total limit', 'per_customer_limit' => 'Per-customer limit'] as $k => $label) {
            if ($has($k)) {
                $raw = $in[$k] ?? null;
                if ($raw === null || $raw === '') {
                    $d[$k] = null;
                } elseif ((is_int($raw) || (is_string($raw) && preg_match('/^\d{1,9}$/D', trim($raw)))) && (int) $raw >= 1 && (int) $raw <= 1000000) {
                    $d[$k] = (int) $raw;
                } else {
                    $e[$k] = "$label must be a whole number of 1 or more, or empty for no limit.";
                }
            }
        }
        if ($cur !== null && isset($d['usage_limit']) && $d['usage_limit'] < (int) $cur['used_count']) {
            $e['usage_limit'] = 'The limit cannot be lower than the ' . (int) $cur['used_count'] . ' uses so far.';
        }
        foreach (['starts_at', 'ends_at'] as $k) {
            if ($has($k)) {
                $raw = $in[$k] ?? null;
                if ($raw === null || $raw === '') {
                    $d[$k] = null;
                } else {
                    $t = is_string($raw) ? self::parseTime($raw) : null;
                    if ($t === null) {
                        $e[$k] = 'Enter a date and time like 2026-12-01 18:00.';
                    } else {
                        $d[$k] = $t;
                    }
                }
            }
        }
        $s = array_key_exists('starts_at', $d) ? $d['starts_at'] : ($cur['starts_at'] ?? null);
        $en = array_key_exists('ends_at', $d) ? $d['ends_at'] : ($cur['ends_at'] ?? null);
        if ($s !== null && $en !== null && $en <= $s && !isset($e['starts_at']) && !isset($e['ends_at'])) {
            $e['ends_at'] = 'The end must be after the start.';
        }
        if ($has('is_active')) {
            if (array_key_exists('is_active', $in) && !is_bool($in['is_active'])) {
                $e['is_active'] = 'Send true or false.';
            } else {
                $d['is_active'] = $in['is_active'] ?? true;
            }
        }
        if ($has('description')) {
            $t = $in['description'] ?? '';
            if (!is_string($t) || mb_strlen(trim($t)) > 255) {
                $e['description'] = 'The note must be text of up to 255 characters.';
            } else {
                $d['description'] = trim($t);
            }
        }
        return $d;
    }

    private function optionalMoney(array $in, string $k, array &$e, string $label, bool $allowZero): ?int
    {
        $raw = $in[$k] ?? null;
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        $v = self::money($raw);
        if ($v === null || ($v <= 0 && !$allowZero)) {
            $e[$k] = "$label must be " . ($allowZero ? 'an amount of 0 or more' : 'an amount above 0') . ' (up to two decimals), or empty.';
            return null;
        }
        return $v;
    }

    private static function money(mixed $v): ?int
    {
        if (is_int($v) || is_float($v)) {
            $v = is_float($v) ? rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') : (string) $v;
        }
        if (!is_string($v) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', trim($v))) {
            return null;
        }
        $c = Money::cents(trim($v));
        return $c !== null && $c <= self::MAX_MONEY ? $c : null;
    }

    private static function dec(?int $c): ?string
    {
        return $c === null ? null : Money::dec($c);
    }

    /** ISO with offset/Z is exact; a plain "date time" is Dhaka time. Returns UTC "Y-m-d H:i:s". */
    public static function parseTime(string $s): ?string
    {
        $s = trim($s);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?)?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $s)) {
            return null;
        }
        try {
            $hasZone = (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $s);
            $dt = new \DateTimeImmutable($s, new \DateTimeZone($hasZone ? 'UTC' : \App\Core\Env::timezone()));
            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function view(array $r, string $nowUtc): array
    {
        $type = (string) $r['discount_type'];
        $used = (int) $r['used_count'];
        $limit = $r['usage_limit'] === null ? null : (int) $r['usage_limit'];
        return [
            'id' => (int) $r['id'],
            'code' => (string) $r['code'],
            'type' => $type,
            'value' => Money::dec((int) Money::cents($r['discount_value'])),
            'min_subtotal' => $r['min_subtotal'] === null ? null : Money::dec((int) Money::cents($r['min_subtotal'])),
            'max_discount' => $r['max_discount'] === null ? null : Money::dec((int) Money::cents($r['max_discount'])),
            'usage_limit' => $limit,
            'per_customer_limit' => $r['per_customer_limit'] === null ? null : (int) $r['per_customer_limit'],
            'used_count' => $used,
            'starts_at' => self::iso($r['starts_at']),
            'ends_at' => self::iso($r['ends_at']),
            'is_active' => (bool) $r['is_active'],
            'description' => (string) $r['description'],
            'status' => self::status($r, $nowUtc),
            'created_at' => self::iso($r['created_at']),
        ];
    }

    public static function status(array $r, string $nowUtc): string
    {
        if ((int) $r['is_active'] !== 1) {
            return 'inactive';
        }
        if ($r['ends_at'] !== null && (string) $r['ends_at'] < $nowUtc) {
            return 'expired';
        }
        if ($r['starts_at'] !== null && (string) $r['starts_at'] > $nowUtc) {
            return 'scheduled';
        }
        return 'active';
    }

    private static function invalid(array $errors): ApiException
    {
        return new ApiException(422, 'validation_failed', 'Please fix the highlighted fields.', $errors);
    }

    private static function isDuplicate(\PDOException $e): bool
    {
        return (string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate');
    }

    private static function iso(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        return $d ? $d->format('Y-m-d\TH:i:s\Z') : null;
    }
}

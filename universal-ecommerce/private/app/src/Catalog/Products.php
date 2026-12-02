<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use App\Core\Db;
use App\Http\ApiException;
use PDO;

/** Products for the admin: create, edit, soft delete, list, one full record. Variants live in Variants, photos in ProductImages. */
final class Products
{
    public const STATUSES = ['draft', 'published', 'archived'];
    public const SORTS = [
        'newest' => 'p.id DESC',
        'oldest' => 'p.id ASC',
        'name' => 'p.name ASC, p.id ASC',
        'price_asc' => 'listed_price ASC, p.id ASC',
        'price_desc' => 'listed_price DESC, p.id ASC',
        'stock_asc' => 'stock_total ASC, p.id ASC',
        'updated' => 'p.updated_at DESC, p.id DESC',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    // ---- reading ------------------------------------------------------------------------------------------

    /**
     * @param array{search?:string,category_id?:int,status?:string,stock?:string,sort?:string} $f
     * @return array{items:array,pagination:array}
     */
    public function list(array $f, int $page, int $perPage): array
    {
        $where = ['p.deleted_at IS NULL'];
        $args = [];
        $errors = [];
        $search = isset($f['search']) && is_string($f['search']) ? trim($f['search']) : '';
        if ($search !== '') {
            $like = Like::contains($search);
            $where[] = "(p.name LIKE ? ESCAPE '!' OR p.sku LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM product_variants sv WHERE sv.product_id = p.id AND sv.sku LIKE ? ESCAPE '!'))";
            array_push($args, $like, $like, $like);
        }
        if (!empty($f['category_id'])) {
            $ids = (new Categories($this->pdo))->withDescendants((int) $f['category_id']);
            $where[] = 'p.category_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        if (isset($f['status']) && $f['status'] !== '') {
            if (!in_array($f['status'], self::STATUSES, true)) {
                $errors['status'] = 'Status must be draft, published or archived.';
            } else {
                $where[] = 'p.status = ?';
                $args[] = $f['status'];
            }
        }
        $total = Pricing::sqlStockTotal('p');
        if (isset($f['stock']) && $f['stock'] !== '') {
            $where[] = match ($f['stock']) {
                'out' => "(p.track_stock = 1 AND $total <= 0)",
                'low' => "(p.track_stock = 1 AND $total > 0 AND $total <= p.low_stock_threshold)",
                'in' => "(p.track_stock = 0 OR $total > p.low_stock_threshold)",
                default => (function () use (&$errors): string {
                    $errors['stock'] = 'Stock filter must be in, low or out.';
                    return '1=1';
                })(),
            };
        }
        $sort = $f['sort'] ?? 'newest';
        if (!is_string($sort) || !isset(self::SORTS[$sort])) {
            $errors['sort'] = 'Unknown sort. Use one of: ' . implode(', ', array_keys(self::SORTS)) . '.';
            $sort = 'newest';
        }
        V::failIf($errors);

        $w = implode(' AND ', $where);
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM products p WHERE $w");
        $st->execute($args);
        $count = (int) $st->fetchColumn();

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $listed = Pricing::sqlListedPrice('p');
        $sql = "SELECT p.*, c.name AS category_name,
                  (SELECT i.path_thumb FROM product_images i WHERE i.product_id = p.id ORDER BY i.is_primary DESC, i.sort_order, i.id LIMIT 1) AS thumb,
                  $total AS stock_total,
                  (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id AND v.is_active = 1) AS variant_count,
                  $listed AS listed_price
                FROM products p LEFT JOIN categories c ON c.id = p.category_id
                WHERE $w ORDER BY " . self::SORTS[$sort] . " LIMIT $perPage OFFSET $offset";
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[] = $this->listView($r);
        }
        return ['items' => $items, 'pagination' => self::pagination($page, $perPage, $count)];
    }

    /** One product with options, variants and images; null when missing or soft-deleted. */
    public function get(int $id): ?array
    {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        $out = $this->baseView($row);
        $out['category'] = null;
        if ($row['category_id'] !== null) {
            $st = $this->pdo->prepare('SELECT id, name, slug FROM categories WHERE id = ?');
            $st->execute([(int) $row['category_id']]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            $out['category'] = $c ? ['id' => (int) $c['id'], 'name' => $c['name'], 'slug' => $c['slug']] : null;
        }
        $out['options'] = $this->optionsOf($id);
        $out['variants'] = $this->variantsOf($id, $out['options']);
        $out['images'] = ProductImages::listFor($this->pdo, $id);
        $total = 0;
        if ($out['has_variants']) {
            foreach ($out['variants'] as $v) {
                if ($v['is_active']) {
                    $total += $v['stock_quantity'];
                }
            }
        } else {
            $total = (int) $row['stock_quantity'];
        }
        $out['stock_total'] = $total;
        $out['stock_state'] = StockState::of((bool) $row['track_stock'], $total, (int) $row['low_stock_threshold']);
        return $out;
    }

    /** Low or empty stock: simple products, and each active variant of products with variants. */
    public function lowStock(int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $base = "SELECT p.id AS product_id, NULL AS variant_id, p.name AS name, p.stock_quantity AS stock, p.low_stock_threshold AS threshold
                 FROM products p WHERE p.deleted_at IS NULL AND p.status <> 'archived' AND p.track_stock = 1 AND p.has_variants = 0 AND p.stock_quantity <= p.low_stock_threshold
                 UNION ALL
                 SELECT p.id, v.id, p.name, v.stock_quantity, p.low_stock_threshold
                 FROM products p JOIN product_variants v ON v.product_id = p.id
                 WHERE p.deleted_at IS NULL AND p.status <> 'archived' AND p.track_stock = 1 AND p.has_variants = 1 AND v.is_active = 1 AND v.stock_quantity <= p.low_stock_threshold";
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM ($base) u")->fetchColumn();
        $rows = $this->pdo->query("SELECT * FROM ($base) u ORDER BY stock ASC, name ASC, product_id ASC, variant_id ASC LIMIT $perPage OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        $labels = $this->variantLabels(array_values(array_filter(array_map(static fn($r) => $r['variant_id'] !== null ? (int) $r['variant_id'] : null, $rows))));
        $items = [];
        foreach ($rows as $r) {
            $vid = $r['variant_id'] === null ? null : (int) $r['variant_id'];
            $stock = (int) $r['stock'];
            $items[] = [
                'product_id' => (int) $r['product_id'],
                'variant_id' => $vid,
                'name' => (string) $r['name'],
                'variant_label' => $vid === null ? null : ($labels[$vid] ?? null),
                'stock_quantity' => $stock,
                'low_stock_threshold' => (int) $r['threshold'],
                'stock_state' => StockState::of(true, $stock, (int) $r['threshold']),
            ];
        }
        return ['items' => $items, 'pagination' => self::pagination($page, $perPage, $count)];
    }

    // ---- writing ------------------------------------------------------------------------------------------

    public function create(array $in, ?int $adminId = null): array
    {
        $errors = [];
        $d = $this->validate($in, null, $errors);
        $stock = V::int($in, 'stock_quantity', $errors, 0, 1000000, 'Stock', 0) ?? 0;
        V::failIf($errors);
        $this->checkSkuFree($d['sku'] ?? null, null, $errors);
        V::failIf($errors);

        $now = gmdate('Y-m-d H:i:s');
        $slugIn = $d['slug'] ?? null;
        for ($try = 0; $try < 3; $try++) {
            try {
                $id = Db::transaction($this->pdo, function () use ($d, $stock, $slugIn, $now, $adminId): int {
                    $slug = $slugIn ?? Slug::make($d['name']);
                    $needId = $slug === '';
                    $slug = $needId ? 'product-' . bin2hex(random_bytes(4)) : Slug::unique($this->pdo, 'products', $slug);
                    $this->pdo->prepare(
                        'INSERT INTO products (name, slug, sku, short_description, description, category_id, price, sale_price, cost_price, status, is_featured,
                           track_stock, stock_quantity, low_stock_threshold, allow_backorder, has_variants, seo_title, seo_description, sort_order, deleted_at, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NULL, ?, ?)'
                    )->execute([
                        $d['name'], $slug, $d['sku'] ?? null, $d['short_description'] ?? null, $d['description'] ?? null, $d['category_id'] ?? null,
                        Money::toDb($d['price_c']), Money::toDb($d['sale_c'] ?? null), Money::toDb($d['cost_c'] ?? null), $d['status'], $d['is_featured'] ? 1 : 0,
                        $d['track_stock'] ? 1 : 0, $stock, $d['low_stock_threshold'], $d['allow_backorder'] ? 1 : 0,
                        $d['seo_title'] ?? null, $d['seo_description'] ?? null, $d['sort_order'], $now, $now,
                    ]);
                    $id = (int) $this->pdo->lastInsertId();
                    if ($needId) {
                        $final = Slug::unique($this->pdo, 'products', 'product-' . $id, $id);
                        $this->pdo->prepare('UPDATE products SET slug = ? WHERE id = ?')->execute([$final, $id]);
                    }
                    if ($stock > 0 && $d['track_stock']) {
                        (new Stock($this->pdo))->movement($id, null, $stock, 'manual', null, 'Starting stock', $adminId);
                    }
                    return $id;
                });
                return $this->get($id) ?? [];
            } catch (\PDOException $e) {
                if (!V::isDuplicateKey($e)) {
                    throw $e;
                }
                if ($slugIn !== null) {
                    V::fail(['slug' => 'Another product already uses this slug.']);
                }
                if (($d['sku'] ?? null) !== null) {
                    V::fail(['sku' => 'Another product already uses this SKU.']);
                }
            }
        }
        throw new ApiException(409, 'conflict', 'Could not save the product. Try again.');
    }

    /** Partial update (only the keys sent change). Stock is NOT changed here: use Stock::adjust(). */
    public function update(int $id, array $in): array
    {
        $cur = $this->row($id) ?? V::notFound('product');
        $errors = [];
        if (array_key_exists('stock_quantity', $in)) {
            $errors['stock_quantity'] = 'Change stock with "Adjust stock" so it is recorded.';
        }
        $d = $this->validate($in, $cur, $errors);
        V::failIf($errors);
        if (!$d) {
            V::fail(['name' => 'Send at least one field to change.']);
        }
        if (array_key_exists('sku', $d) && ($d['sku'] ?? null) !== $cur['sku']) {
            $this->checkSkuFree($d['sku'], $id, $errors);
        }
        if (isset($d['slug']) && $d['slug'] !== $cur['slug']) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE slug = ? AND id <> ?');
            $st->execute([$d['slug'], $id]);
            if ((int) $st->fetchColumn() > 0) {
                $errors['slug'] = 'Another product already uses this slug.';
            }
        }
        if (($d['status'] ?? null) === 'published' && (int) $cur['has_variants'] === 1 && $cur['status'] !== 'published') {
            $this->requireActiveVariant($id, $errors);
        }
        V::failIf($errors);

        $cols = [];
        $vals = [];
        $map = ['name', 'slug', 'sku', 'short_description', 'description', 'category_id', 'status', 'seo_title', 'seo_description', 'sort_order', 'low_stock_threshold'];
        foreach ($map as $k) {
            if (array_key_exists($k, $d)) {
                $cols[] = "$k = ?";
                $vals[] = $d[$k];
            }
        }
        foreach (['is_featured', 'track_stock', 'allow_backorder'] as $k) {
            if (array_key_exists($k, $d)) {
                $cols[] = "$k = ?";
                $vals[] = $d[$k] ? 1 : 0;
            }
        }
        if (array_key_exists('price_c', $d)) {
            $cols[] = 'price = ?';
            $vals[] = Money::toDb($d['price_c']);
        }
        if (array_key_exists('sale_c', $d)) {
            $cols[] = 'sale_price = ?';
            $vals[] = Money::toDb($d['sale_c']);
        }
        if (array_key_exists('cost_c', $d)) {
            $cols[] = 'cost_price = ?';
            $vals[] = Money::toDb($d['cost_c']);
        }
        $cols[] = 'updated_at = ?';
        $vals[] = gmdate('Y-m-d H:i:s');
        $vals[] = $id;
        try {
            $this->pdo->prepare('UPDATE products SET ' . implode(', ', $cols) . ' WHERE id = ? AND deleted_at IS NULL')->execute($vals);
        } catch (\PDOException $e) {
            if (V::isDuplicateKey($e)) {
                V::fail(['slug' => 'Another product already uses this slug or SKU.']);
            }
            throw $e;
        }
        return $this->get($id) ?? [];
    }

    public function setStatus(int $id, mixed $status): array
    {
        $cur = $this->row($id) ?? V::notFound('product');
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            V::fail(['status' => 'Status must be draft, published or archived.']);
        }
        if ($status === 'published' && (int) $cur['has_variants'] === 1) {
            $errors = [];
            $this->requireActiveVariant($id, $errors);
            V::failIf($errors);
        }
        $this->pdo->prepare('UPDATE products SET status = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL')
            ->execute([$status, gmdate('Y-m-d H:i:s'), $id]);
        return $this->get($id) ?? [];
    }

    /** Soft delete. The row, its variants and photos stay, so old orders and history keep working. Returns the name. */
    public function softDelete(int $id): string
    {
        $cur = $this->row($id) ?? V::notFound('product');
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE products SET deleted_at = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL')->execute([$now, $now, $id]);
        return (string) $cur['name'];
    }

    // ---- shared with Variants / ProductImages --------------------------------------------------------------

    /** Raw row of a product that is not soft-deleted. */
    public function row(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM products WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** True when $sku is used by another product or by any variant (except the ones named). */
    public function skuTaken(string $sku, ?int $exceptProductId, ?array $exceptVariantIds = null): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE sku = ?' . ($exceptProductId !== null ? ' AND id <> ?' : ''));
        $st->execute($exceptProductId !== null ? [$sku, $exceptProductId] : [$sku]);
        if ((int) $st->fetchColumn() > 0) {
            return true;
        }
        $skip = $exceptVariantIds ? ' AND id NOT IN (' . implode(',', array_map('intval', $exceptVariantIds)) . ')' : '';
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE sku = ?' . $skip);
        $st->execute([$sku]);
        return (int) $st->fetchColumn() > 0;
    }

    public static function pagination(int $page, int $perPage, int $total): array
    {
        return ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $perPage))];
    }

    // ---- internals ----------------------------------------------------------------------------------------

    private function requireActiveVariant(int $id, array &$errors): void
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE product_id = ? AND is_active = 1');
        $st->execute([$id]);
        if ((int) $st->fetchColumn() < 1) {
            $errors['status'] = 'Add at least one active variant before publishing.';
        }
    }

    private function checkSkuFree(?string $sku, ?int $exceptProductId, array &$errors): void
    {
        if ($sku !== null && $this->skuTaken($sku, $exceptProductId)) {
            $errors['sku'] = 'This SKU is already used by another product or variant.';
        }
    }

    /**
     * Validates the fields present in $in. For create ($cur = null) the defaults fill the gaps.
     * For update only the keys sent are returned; price rules use the sent values merged over $cur.
     */
    private function validate(array $in, ?array $cur, array &$errors): array
    {
        $isNew = $cur === null;
        $d = [];
        $has = static fn(string $k): bool => $isNew || array_key_exists($k, $in);

        if ($has('name')) {
            $d['name'] = V::text($in, 'name', 200, true, $errors, 'Name');
        }
        if ($has('slug') && array_key_exists('slug', $in) && $in['slug'] !== null && $in['slug'] !== '') {
            $s = is_string($in['slug']) ? strtolower(trim($in['slug'])) : '';
            if (!Slug::isValid($s)) {
                $errors['slug'] = 'Use lower-case English letters, digits and single hyphens only (for example "blue-shirt").';
            } else {
                $d['slug'] = $s;
            }
        } elseif (!$isNew && array_key_exists('slug', $in)) {
            $errors['slug'] = 'Slug is required.';
        }
        if ($has('sku')) {
            $sku = V::text($in, 'sku', 64, false, $errors, 'SKU');
            if ($sku !== null && !isset($errors['sku']) && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/D', $sku)) {
                $errors['sku'] = 'SKU may use letters, digits, spaces and . _ - / only.';
            }
            $d['sku'] = $sku;
        }
        if ($has('short_description')) {
            $d['short_description'] = V::text($in, 'short_description', 500, false, $errors, 'Short description');
        }
        if ($has('description')) {
            $d['description'] = V::text($in, 'description', 10000, false, $errors, 'Description');
        }
        if ($has('seo_title')) {
            $d['seo_title'] = V::text($in, 'seo_title', 200, false, $errors, 'Search engine title');
        }
        if ($has('seo_description')) {
            $d['seo_description'] = V::text($in, 'seo_description', 320, false, $errors, 'Search engine description');
        }
        if ($has('category_id')) {
            $c = $in['category_id'] ?? null;
            if ($c === null || $c === '' || $c === 0) {
                $d['category_id'] = null;
            } else {
                $c = is_string($c) && ctype_digit($c) ? (int) $c : $c;
                $st = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE id = ?');
                if (is_int($c)) {
                    $st->execute([$c]);
                }
                if (!is_int($c) || (int) $st->fetchColumn() < 1) {
                    $errors['category_id'] = 'Choose a category from the list.';
                } else {
                    $d['category_id'] = $c;
                }
            }
        }
        if ($has('price')) {
            $p = V::money($in, 'price', $errors, 'Price', false);
            if ($isNew && $p === null && !isset($errors['price'])) {
                $errors['price'] = 'Price is required (use 0 for free).';
            }
            if ($p !== null) {
                $d['price_c'] = $p;
            }
        }
        if ($has('sale_price')) {
            $d['sale_c'] = V::money($in, 'sale_price', $errors, 'Sale price', true);
        }
        if ($has('cost_price')) {
            $d['cost_c'] = V::money($in, 'cost_price', $errors, 'Cost price', true);
        }
        // Sale price must be lower than the price (use sent values over stored ones).
        $priceC = $d['price_c'] ?? ($cur ? Money::fromDb($cur['price']) : null);
        $saleC = array_key_exists('sale_c', $d) ? $d['sale_c'] : ($cur ? Money::fromDb($cur['sale_price']) : null);
        if ($saleC !== null && $priceC !== null && $saleC >= $priceC && !isset($errors['sale_price']) && !isset($errors['price'])) {
            $errors['sale_price'] = 'Sale price must be lower than the price.';
        }
        if ($has('status')) {
            $s = $in['status'] ?? 'draft';
            if (!is_string($s) || !in_array($s, self::STATUSES, true)) {
                $errors['status'] = 'Status must be draft, published or archived.';
            } else {
                $d['status'] = $s;
            }
        }
        foreach (['is_featured' => false, 'track_stock' => true, 'allow_backorder' => false] as $k => $def) {
            if ($has($k)) {
                $d[$k] = V::bool($in, $k, $errors, $def);
            }
        }
        if ($has('low_stock_threshold')) {
            $d['low_stock_threshold'] = V::int($in, 'low_stock_threshold', $errors, 0, 100000, 'Low-stock threshold', 5);
        }
        if ($has('sort_order')) {
            $d['sort_order'] = V::int($in, 'sort_order', $errors, -100000, 100000, 'Sort order', 0);
        }
        return $d;
    }

    private function baseView(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'slug' => (string) $r['slug'],
            'sku' => $r['sku'],
            'short_description' => $r['short_description'],
            'description' => $r['description'],
            'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
            'price' => Money::format(Money::fromDb($r['price'])),
            'sale_price' => Money::format(Money::fromDb($r['sale_price'])),
            'cost_price' => Money::format(Money::fromDb($r['cost_price'] ?? null)),
            'status' => (string) $r['status'],
            'is_featured' => (bool) $r['is_featured'],
            'track_stock' => (bool) $r['track_stock'],
            'stock_quantity' => (int) $r['stock_quantity'],
            'low_stock_threshold' => (int) $r['low_stock_threshold'],
            'allow_backorder' => (bool) $r['allow_backorder'],
            'has_variants' => (bool) $r['has_variants'],
            'seo_title' => $r['seo_title'],
            'seo_description' => $r['seo_description'],
            'sort_order' => (int) $r['sort_order'],
            'created_at' => self::iso($r['created_at'] ?? null),
            'updated_at' => self::iso($r['updated_at'] ?? null),
        ];
    }

    private function listView(array $r): array
    {
        $v = $this->baseView($r);
        $total = (int) $r['stock_total'];
        $v['category_name'] = $r['category_name'];
        $v['thumbnail_url'] = $r['thumb'] ? '/uploads/' . $r['thumb'] : null;
        $v['variant_count'] = (int) $r['variant_count'];
        $v['stock_total'] = $total;
        $v['stock_state'] = StockState::of((bool) $r['track_stock'], $total, (int) $r['low_stock_threshold']);
        $v['listed_price'] = Money::format(Money::fromDb($r['listed_price']));
        unset($v['description']);
        return $v;
    }

    private function optionsOf(int $productId): array
    {
        $st = $this->pdo->prepare('SELECT id, name, sort_order FROM product_options WHERE product_id = ? ORDER BY sort_order, id');
        $st->execute([$productId]);
        $opts = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $opts[(int) $o['id']] = ['id' => (int) $o['id'], 'name' => $o['name'], 'sort_order' => (int) $o['sort_order'], 'values' => []];
        }
        if ($opts) {
            $sv = $this->pdo->query('SELECT id, option_id, value, sort_order FROM product_option_values WHERE option_id IN (' . implode(',', array_keys($opts)) . ') ORDER BY sort_order, id');
            foreach ($sv->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $opts[(int) $v['option_id']]['values'][] = ['id' => (int) $v['id'], 'value' => $v['value'], 'sort_order' => (int) $v['sort_order']];
            }
        }
        return array_values($opts);
    }

    private function variantsOf(int $productId, array $options): array
    {
        $valueText = [];
        $valueOption = [];
        foreach ($options as $o) {
            foreach ($o['values'] as $v) {
                $valueText[$v['id']] = $v['value'];
                $valueOption[$v['id']] = $o['id'];
            }
        }
        $st = $this->pdo->prepare('SELECT * FROM product_variants WHERE product_id = ? ORDER BY sort_order, id');
        $st->execute([$productId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $links = [];
        if ($rows) {
            $ids = implode(',', array_map(static fn($r) => (int) $r['id'], $rows));
            foreach ($this->pdo->query("SELECT variant_id, option_value_id FROM variant_option_values WHERE variant_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $links[(int) $l['variant_id']][] = (int) $l['option_value_id'];
            }
        }
        $optOrder = array_flip(array_map(static fn($o) => $o['id'], $options));
        $out = [];
        foreach ($rows as $r) {
            $vids = $links[(int) $r['id']] ?? [];
            usort($vids, static fn($a, $b) => ($optOrder[$valueOption[$a] ?? 0] ?? 99) <=> ($optOrder[$valueOption[$b] ?? 0] ?? 99));
            $texts = array_map(static fn($i) => $valueText[$i] ?? '', $vids);
            $out[] = [
                'id' => (int) $r['id'],
                'sku' => $r['sku'],
                'price' => Money::format(Money::fromDb($r['price'])),
                'sale_price' => Money::format(Money::fromDb($r['sale_price'])),
                'cost_price' => Money::format(Money::fromDb($r['cost_price'] ?? null)),
                'stock_quantity' => (int) $r['stock_quantity'],
                'image_id' => $r['image_id'] === null ? null : (int) $r['image_id'],
                'is_active' => (bool) $r['is_active'],
                'sort_order' => (int) $r['sort_order'],
                'option_value_ids' => $vids,
                'values' => $texts,
                'label' => implode(' / ', $texts),
            ];
        }
        return $out;
    }

    /** @param int[] $variantIds @return array<int,string> variant id => "M / Red" */
    private function variantLabels(array $variantIds): array
    {
        if (!$variantIds) {
            return [];
        }
        $ids = implode(',', array_map('intval', $variantIds));
        $rows = $this->pdo->query(
            "SELECT l.variant_id, v.value FROM variant_option_values l
             JOIN product_option_values v ON v.id = l.option_value_id JOIN product_options o ON o.id = v.option_id
             WHERE l.variant_id IN ($ids) ORDER BY l.variant_id, o.sort_order, o.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['variant_id']][] = $r['value'];
        }
        return array_map(static fn($a) => implode(' / ', $a), $out);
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

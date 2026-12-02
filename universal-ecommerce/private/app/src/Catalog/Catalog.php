<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use PDO;

/**
 * Read-only catalog for the storefront tasks. No HTTP, no writes.
 * Only products with status "published" that are not soft-deleted ever come out. Variants shown are the active ones.
 * Prices always come from Pricing (sale price or price, variant override first).
 *
 *   $c = Catalog::make();
 *   $c->listProducts(['category_slug' => 'shirts', 'q' => 'blue', 'sort' => 'price_asc', 'page' => 1, 'per_page' => 24]);
 *   $c->findBySlug('blue-shirt');  $c->categoryTree();  $c->featured(8);  $c->related($productId, 4);
 */
final class Catalog
{
    public const SORTS = [
        'newest' => 'p.id DESC',
        'oldest' => 'p.id ASC',
        'name' => 'p.name ASC, p.id ASC',
        'price_asc' => 'listed_price ASC, p.id ASC',
        'price_desc' => 'listed_price DESC, p.id ASC',
        'featured' => 'p.is_featured DESC, p.sort_order ASC, p.id DESC',
    ];
    private const LIVE = "p.status = 'published' AND p.deleted_at IS NULL";

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /**
     * @param array{category_id?:int,category_slug?:string,q?:string,sort?:string,page?:int,per_page?:int,
     *   in_stock?:bool,price_min?:int|string,price_max?:int|string,on_sale?:bool} $o
     *   price_min/price_max are whole taka on the effective listed price (sale price and the lowest
     *   active variant override considered, through Pricing::sqlListedPrice). A bad value is ignored.
     * @return array{items:array,pagination:array}
     */
    public function listProducts(array $o = []): array
    {
        $where = [self::LIVE];
        $args = [];
        $listed = Pricing::sqlListedPrice('p');
        $categoryId = null;
        if (!empty($o['category_slug']) && is_string($o['category_slug'])) {
            $categoryId = $this->visibleCategoryId('slug', $o['category_slug']);
        } elseif (!empty($o['category_id'])) {
            $categoryId = $this->visibleCategoryId('id', (int) $o['category_id']);
        }
        $wantsCategory = !empty($o['category_slug']) || !empty($o['category_id']);
        if ($wantsCategory) {
            if ($categoryId === null) {
                return ['items' => [], 'pagination' => Products::pagination(1, max(1, (int) ($o['per_page'] ?? 24)), 0)];
            }
            $ids = (new Categories($this->pdo))->withDescendants($categoryId);
            $where[] = 'p.category_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        $q = isset($o['q']) && is_string($o['q']) ? trim($o['q']) : '';
        if ($q !== '') {
            $where[] = "(p.name LIKE ? ESCAPE '!' OR p.short_description LIKE ? ESCAPE '!')";
            $like = Like::contains($q);
            array_push($args, $like, $like);
        }
        // In stock: what a customer can buy now, variants and backorder considered.
        if (($o['in_stock'] ?? false) === true) {
            $where[] = '(p.track_stock = 0 OR p.allow_backorder = 1 OR ' . Pricing::sqlStockTotal('p') . ' > 0)';
        }
        // On sale: a sale price below the usual price, on the product or on any active variant.
        if (($o['on_sale'] ?? false) === true) {
            $where[] = "((p.sale_price IS NOT NULL AND p.sale_price > 0 AND p.sale_price < p.price) OR EXISTS (SELECT 1 FROM product_variants sv WHERE sv.product_id = p.id AND sv.is_active = 1 AND sv.sale_price IS NOT NULL AND sv.sale_price > 0 AND sv.sale_price < sv.price)) ";
        }
        $min = self::moneyTaka($o['price_min'] ?? null);
        $max = self::moneyTaka($o['price_max'] ?? null);
        if ($min !== null && $max !== null && $min > $max) {
            [$min, $max] = [$max, $min];
        }
        // CAST keeps the comparison numeric on SQLite as well as MySQL: a bound value arrives as text
        // there, and SQLite sorts every number below every string.
        if ($min !== null) {
            $where[] = $listed . ' >= CAST(? AS DECIMAL(12,2))';
            $args[] = $min;
        }
        if ($max !== null) {
            $where[] = $listed . ' <= CAST(? AS DECIMAL(12,2))';
            $args[] = $max;
        }
        $sort = isset($o['sort']) && is_string($o['sort']) && isset(self::SORTS[$o['sort']]) ? $o['sort'] : 'newest';
        $page = max(1, (int) ($o['page'] ?? 1));
        $per = max(1, min(100, (int) ($o['per_page'] ?? 24)));
        $w = implode(' AND ', $where);

        $st = $this->pdo->prepare("SELECT COUNT(*) FROM products p WHERE $w");
        $st->execute($args);
        $total = (int) $st->fetchColumn();

        $offset = ($page - 1) * $per;
        $st = $this->pdo->prepare("SELECT p.*, $listed AS listed_price FROM products p WHERE $w ORDER BY " . self::SORTS[$sort] . " LIMIT $per OFFSET $offset");
        $st->execute($args);
        return ['items' => $this->cards($st->fetchAll(PDO::FETCH_ASSOC)), 'pagination' => Products::pagination($page, $per, $total)];
    }

    /** One product with options, active variants, photos, effective prices and stock state. Null when it is not public. */
    public function findBySlug(string $slug): ?array
    {
        $st = $this->pdo->prepare('SELECT p.* FROM products p WHERE ' . self::LIVE . ' AND p.slug = ?');
        $st->execute([$slug]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        return $p ? $this->detail($p) : null;
    }

    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT p.* FROM products p WHERE ' . self::LIVE . ' AND p.id = ?');
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        return $p ? $this->detail($p) : null;
    }

    /** Visible categories with their visible sub-categories and the number of public products in each. */
    public function categoryTree(): array
    {
        $rows = $this->pdo->query(
            "SELECT c.id, c.name, c.slug, c.parent_id, c.description, c.image_path,
                    (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND " . self::LIVE . ") AS product_count
             FROM categories c WHERE c.is_visible = 1 ORDER BY c.sort_order, c.name, c.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $kids = [];
        $tops = [];
        foreach ($rows as $r) {
            $v = [
                'id' => (int) $r['id'], 'name' => $r['name'], 'slug' => $r['slug'], 'description' => $r['description'],
                'image_url' => $r['image_path'] ? '/uploads/' . $r['image_path'] : null, 'product_count' => (int) $r['product_count'],
            ];
            if ($r['parent_id'] === null) {
                $tops[(int) $r['id']] = $v + ['children' => []];
            } else {
                $kids[(int) $r['parent_id']][] = $v;
            }
        }
        foreach ($tops as $id => &$t) {
            $t['children'] = $kids[$id] ?? [];
            $t['product_total'] = $t['product_count'] + array_sum(array_column($t['children'], 'product_count'));
        }
        return array_values($tops);
    }

    public function featured(int $limit = 8): array
    {
        $limit = max(1, min(48, $limit));
        $listed = Pricing::sqlListedPrice('p');
        $rows = $this->pdo->query("SELECT p.*, $listed AS listed_price FROM products p WHERE " . self::LIVE . " AND p.is_featured = 1 ORDER BY p.sort_order ASC, p.id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        return $this->cards($rows);
    }

    /** Other public products in the same category (nothing when the product has no category). */
    public function related(int $productId, int $limit = 4): array
    {
        $limit = max(1, min(24, $limit));
        $st = $this->pdo->prepare('SELECT category_id FROM products WHERE id = ?');
        $st->execute([$productId]);
        $cat = $st->fetchColumn();
        if ($cat === false || $cat === null) {
            return [];
        }
        $listed = Pricing::sqlListedPrice('p');
        $st = $this->pdo->prepare("SELECT p.*, $listed AS listed_price FROM products p WHERE " . self::LIVE . " AND p.category_id = ? AND p.id <> ? ORDER BY p.is_featured DESC, p.id DESC LIMIT $limit");
        $st->execute([(int) $cat, $productId]);
        return $this->cards($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Whole taka from a filter value: a non-negative integer or a decimal string, else null (ignored). */
    private static function moneyTaka(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', trim($value))) {
            return null;
        }
        $cents = Money::cents(trim($value));
        return $cents === null || $cents < 0 ? null : (int) floor($cents / 100);
    }

    // ---- internals ----------------------------------------------------------------------------------------

    private function visibleCategoryId(string $by, string|int $value): ?int
    {
        $col = $by === 'slug' ? 'slug' : 'id';
        $st = $this->pdo->prepare("SELECT id, parent_id, is_visible FROM categories WHERE $col = ?");
        $st->execute([$value]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c || (int) $c['is_visible'] !== 1) {
            return null;
        }
        if ($c['parent_id'] !== null) {
            $sp = $this->pdo->prepare('SELECT is_visible FROM categories WHERE id = ?');
            $sp->execute([(int) $c['parent_id']]);
            if ((int) $sp->fetchColumn() !== 1) {
                return null;
            }
        }
        return (int) $c['id'];
    }

    /** @param array[] $rows product rows @return array[] */
    private function cards(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $ids = implode(',', array_map(static fn($r) => (int) $r['id'], $rows));
        $variants = [];
        foreach ($this->pdo->query("SELECT * FROM product_variants WHERE is_active = 1 AND product_id IN ($ids) ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $variants[(int) $v['product_id']][] = $v;
        }
        $thumbs = [];
        $imgs = $this->pdo->query("SELECT product_id, path_medium, path_thumb, alt_text FROM product_images WHERE product_id IN ($ids) ORDER BY is_primary DESC, sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($imgs as $i) {
            $thumbs[(int) $i['product_id']] ??= $i;
        }
        $out = [];
        foreach ($rows as $r) {
            $pid = (int) $r['id'];
            $vs = $variants[$pid] ?? [];
            $hasV = (int) $r['has_variants'] === 1;
            $track = (bool) $r['track_stock'];
            $backorder = (bool) $r['allow_backorder'];
            if ($hasV) {
                $best = null;
                $total = 0;
                $buyable = false;
                foreach ($vs as $v) {
                    $res = Pricing::resolve($r, $v);
                    if ($best === null || Money::parse($res['price']) < Money::parse($best['price'])) {
                        $best = $res;
                    }
                    $total += (int) $v['stock_quantity'];
                    $buyable = $buyable || StockState::purchasable($track, (int) $v['stock_quantity'], $backorder);
                }
                $price = $best ?? Pricing::resolve($r);
            } else {
                $price = Pricing::resolve($r);
                $total = (int) $r['stock_quantity'];
                $buyable = StockState::purchasable($track, $total, $backorder);
            }
            $img = $thumbs[$pid] ?? null;
            $out[] = [
                'id' => $pid,
                'name' => $r['name'],
                'slug' => $r['slug'],
                'short_description' => $r['short_description'],
                'category_id' => $r['category_id'] === null ? null : (int) $r['category_id'],
                'is_featured' => (bool) $r['is_featured'],
                'has_variants' => $hasV,
                'price' => $price['price'],
                'regular_price' => $price['regular_price'],
                'sale_price' => $price['sale_price'],
                'on_sale' => $price['on_sale'],
                'price_is_from' => $hasV && count($vs) > 1,
                'stock_state' => StockState::of($track, $total, (int) $r['low_stock_threshold']),
                'in_stock' => $buyable,
                'image' => $img ? ['medium' => '/uploads/' . $img['path_medium'], 'thumb' => '/uploads/' . $img['path_thumb'], 'alt' => $img['alt_text']] : null,
            ];
        }
        return $out;
    }

    private function detail(array $p): array
    {
        $pid = (int) $p['id'];
        $card = $this->cards([$p])[0];
        $detail = $card + [
            'description' => $p['description'],
            'sku' => $p['sku'],
            'seo_title' => $p['seo_title'],
            'seo_description' => $p['seo_description'],
            'allow_backorder' => (bool) $p['allow_backorder'],
            'category' => null,
            'options' => [],
            'variants' => [],
            'images' => ProductImages::listFor($this->pdo, $pid),
        ];
        if ($p['category_id'] !== null) {
            $st = $this->pdo->prepare('SELECT id, name, slug FROM categories WHERE id = ?');
            $st->execute([(int) $p['category_id']]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            $detail['category'] = $c ? ['id' => (int) $c['id'], 'name' => $c['name'], 'slug' => $c['slug']] : null;
        }
        if ((int) $p['has_variants'] === 1) {
            $st = $this->pdo->prepare('SELECT id, name FROM product_options WHERE product_id = ? ORDER BY sort_order, id');
            $st->execute([$pid]);
            $opts = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $opts[(int) $o['id']] = ['id' => (int) $o['id'], 'name' => $o['name'], 'values' => []];
            }
            $valueText = [];
            $valueOpt = [];
            if ($opts) {
                $sv = $this->pdo->query('SELECT id, option_id, value FROM product_option_values WHERE option_id IN (' . implode(',', array_keys($opts)) . ') ORDER BY sort_order, id');
                foreach ($sv->fetchAll(PDO::FETCH_ASSOC) as $v) {
                    $opts[(int) $v['option_id']]['values'][] = ['id' => (int) $v['id'], 'value' => $v['value']];
                    $valueText[(int) $v['id']] = $v['value'];
                    $valueOpt[(int) $v['id']] = (int) $v['option_id'];
                }
            }
            $optPos = array_flip(array_keys($opts));
            $st = $this->pdo->prepare('SELECT * FROM product_variants WHERE product_id = ? AND is_active = 1 ORDER BY sort_order, id');
            $st->execute([$pid]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $links = [];
            if ($rows) {
                $vids = implode(',', array_map(static fn($r) => (int) $r['id'], $rows));
                foreach ($this->pdo->query("SELECT variant_id, option_value_id FROM variant_option_values WHERE variant_id IN ($vids)")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                    $links[(int) $l['variant_id']][] = (int) $l['option_value_id'];
                }
            }
            $track = (bool) $p['track_stock'];
            $backorder = (bool) $p['allow_backorder'];
            foreach ($rows as $v) {
                $vv = $links[(int) $v['id']] ?? [];
                usort($vv, static fn($a, $b) => ($optPos[$valueOpt[$a] ?? 0] ?? 99) <=> ($optPos[$valueOpt[$b] ?? 0] ?? 99));
                $texts = array_map(static fn($i) => $valueText[$i] ?? '', $vv);
                $qty = (int) $v['stock_quantity'];
                $price = Pricing::resolve($p, $v);
                $detail['variants'][] = [
                    'id' => (int) $v['id'], 'sku' => $v['sku'], 'label' => implode(' / ', $texts), 'values' => $texts, 'option_value_ids' => $vv,
                    'image_id' => $v['image_id'] === null ? null : (int) $v['image_id'],
                ] + $price + [
                    'stock_state' => StockState::of($track, $qty, (int) $p['low_stock_threshold']),
                    'in_stock' => StockState::purchasable($track, $qty, $backorder),
                    'stock_quantity' => $track ? max(0, $qty) : null,
                ];
            }
            $detail['options'] = array_values($opts);
        } else {
            $total = (int) $p['stock_quantity'];
            $detail['stock_quantity'] = (bool) $p['track_stock'] ? max(0, $total) : null;
        }
        return $detail;
    }
}

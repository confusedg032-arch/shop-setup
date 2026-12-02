<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use App\Core\Db;
use App\Http\ApiException;
use PDO;

/** Categories: at most two levels (a category and its sub-categories). */
final class Categories
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /** Whole tree for the admin: parents with children, each with its own (not deleted) product count. */
    public function tree(): array
    {
        $rows = $this->pdo->query(
            'SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.deleted_at IS NULL) AS product_count
             FROM categories c ORDER BY c.sort_order, c.name, c.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $byParent = [];
        foreach ($rows as $r) {
            $byParent[(int) ($r['parent_id'] ?? 0)][] = $this->view($r);
        }
        $out = [];
        foreach ($byParent[0] ?? [] as $top) {
            $top['children'] = $byParent[$top['id']] ?? [];
            $out[] = $top;
        }
        return $out;
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->view($r) : null;
    }

    public function create(array $in): array
    {
        $errors = [];
        $name = V::text($in, 'name', 120, true, $errors, 'Name');
        $desc = V::text($in, 'description', 2000, false, $errors, 'Description');
        $visible = V::bool($in, 'is_visible', $errors, true);
        $parent = $this->checkParent($in, null, $errors);
        $slugIn = $this->slugInput($in, $errors);
        V::failIf($errors);

        $now = gmdate('Y-m-d H:i:s');
        for ($try = 0; $try < 3; $try++) {
            try {
                return Db::transaction($this->pdo, function () use ($name, $desc, $visible, $parent, $slugIn, $now): array {
                    $slug = $slugIn ?? Slug::make((string) $name);
                    $needId = ($slug === '');
                    $slug = $slug === '' ? 'category-' . bin2hex(random_bytes(4)) : $slug;
                    $slug = Slug::unique($this->pdo, 'categories', $slug);
                    $sort = (int) $this->pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM categories')->fetchColumn();
                    $this->pdo->prepare(
                        'INSERT INTO categories (name, slug, parent_id, description, image_path, sort_order, is_visible, created_at, updated_at)
                         VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?)'
                    )->execute([$name, $slug, $parent, $desc, $sort, $visible ? 1 : 0, $now, $now]);
                    $id = (int) $this->pdo->lastInsertId();
                    if ($needId) {
                        $final = Slug::unique($this->pdo, 'categories', 'category-' . $id, $id);
                        $this->pdo->prepare('UPDATE categories SET slug = ? WHERE id = ?')->execute([$final, $id]);
                    }
                    return $this->find($id) ?? [];
                });
            } catch (\PDOException $e) {
                if (!V::isDuplicateKey($e)) {
                    throw $e;
                }
                if ($slugIn !== null) {
                    V::fail(['slug' => 'Another category already uses this slug.']);
                }
            }
        }
        throw new ApiException(409, 'conflict', 'Could not save the category. Try again.');
    }

    public function update(int $id, array $in): array
    {
        $cur = $this->find($id) ?? V::notFound('category');
        $errors = [];
        $set = [];
        if (array_key_exists('name', $in)) {
            $set['name'] = V::text($in, 'name', 120, true, $errors, 'Name');
        }
        if (array_key_exists('description', $in)) {
            $set['description'] = V::text($in, 'description', 2000, false, $errors, 'Description');
        }
        if (array_key_exists('is_visible', $in)) {
            $set['is_visible'] = V::bool($in, 'is_visible', $errors, true) ? 1 : 0;
        }
        if (array_key_exists('parent_id', $in)) {
            $set['parent_id'] = $this->checkParent($in, $id, $errors);
        }
        if (array_key_exists('slug', $in)) {
            $s = $this->slugInput($in, $errors);
            if ($s === null && !isset($errors['slug'])) {
                $errors['slug'] = 'Slug is required.';
            }
            $set['slug'] = $s;
        }
        if (!$set && !$errors) {
            $errors['name'] = 'Send at least one field to change.';
        }
        V::failIf($errors);
        if (isset($set['slug']) && $set['slug'] !== $cur['slug']) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE slug = ? AND id <> ?');
            $st->execute([$set['slug'], $id]);
            if ((int) $st->fetchColumn() > 0) {
                V::fail(['slug' => 'Another category already uses this slug.']);
            }
        }
        $set['updated_at'] = gmdate('Y-m-d H:i:s');
        $cols = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($set)));
        try {
            $this->pdo->prepare("UPDATE categories SET $cols WHERE id = ?")->execute([...array_values($set), $id]);
        } catch (\PDOException $e) {
            if (V::isDuplicateKey($e)) {
                V::fail(['slug' => 'Another category already uses this slug.']);
            }
            throw $e;
        }
        return $this->find($id) ?? [];
    }

    /** Refuses when the category has products (even drafts) or sub-categories. Returns the removed row. */
    public function delete(int $id): array
    {
        $cur = $this->find($id) ?? V::notFound('category');
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE parent_id = ?');
        $st->execute([$id]);
        $kids = (int) $st->fetchColumn();
        if ($kids > 0) {
            throw new ApiException(409, 'category_has_children', "This category has $kids sub-categor" . ($kids === 1 ? 'y' : 'ies') . '. Move or delete them first.');
        }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        $n = (int) $st->fetchColumn();
        if ($n > 0) {
            throw new ApiException(409, 'category_has_products', "This category still has $n product" . ($n === 1 ? '' : 's') . '. Move or delete them first.');
        }
        $this->pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
        return $cur;
    }

    /** Sets the order of ALL children of $parentId (null = top level). $ids must list exactly those categories. */
    public function reorder(?int $parentId, array $ids): void
    {
        $clean = [];
        foreach ($ids as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                V::fail(['ids' => 'Send a list of category ids.']);
            }
            $clean[] = (int) $v;
        }
        if ($parentId === null) {
            $st = $this->pdo->query('SELECT id FROM categories WHERE parent_id IS NULL');
        } else {
            $st = $this->pdo->prepare('SELECT id FROM categories WHERE parent_id = ?');
            $st->execute([$parentId]);
        }
        $have = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $a = $have;
        $b = $clean;
        sort($a);
        sort($b);
        if ($a !== $b || count(array_unique($clean)) !== count($clean)) {
            V::fail(['ids' => 'The list must contain every category at this level, once each. Reload and try again.']);
        }
        Db::transaction($this->pdo, function () use ($clean): void {
            $up = $this->pdo->prepare('UPDATE categories SET sort_order = ?, updated_at = ? WHERE id = ?');
            $now = gmdate('Y-m-d H:i:s');
            foreach ($clean as $i => $id) {
                $up->execute([($i + 1) * 10, $now, $id]);
            }
        });
    }

    /** The category and its sub-category ids (used for "products in this category"). */
    public function withDescendants(int $id): array
    {
        $st = $this->pdo->prepare('SELECT id FROM categories WHERE parent_id = ?');
        $st->execute([$id]);
        return array_merge([$id], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }

    // ---- internals ----------------------------------------------------------------------------------------

    private function checkParent(array $in, ?int $selfId, array &$errors): ?int
    {
        $p = $in['parent_id'] ?? null;
        if ($p === null || $p === '' || $p === 0) {
            return null;
        }
        if (is_string($p) && ctype_digit($p)) {
            $p = (int) $p;
        }
        if (!is_int($p) || $p < 1) {
            $errors['parent_id'] = 'Choose a valid parent category.';
            return null;
        }
        if ($selfId !== null && $p === $selfId) {
            $errors['parent_id'] = 'A category cannot be its own parent.';
            return null;
        }
        $st = $this->pdo->prepare('SELECT parent_id FROM categories WHERE id = ?');
        $st->execute([$p]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $errors['parent_id'] = 'That parent category does not exist.';
            return null;
        }
        if ($row['parent_id'] !== null) {
            $errors['parent_id'] = 'Categories can only be two levels deep. Choose a top-level category as the parent.';
            return null;
        }
        if ($selfId !== null) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE parent_id = ?');
            $st->execute([$selfId]);
            if ((int) $st->fetchColumn() > 0) {
                $errors['parent_id'] = 'This category has sub-categories, so it cannot be placed under another one.';
                return null;
            }
        }
        return $p;
    }

    private function slugInput(array $in, array &$errors): ?string
    {
        if (!array_key_exists('slug', $in) || $in['slug'] === null || $in['slug'] === '') {
            return null;
        }
        $s = is_string($in['slug']) ? strtolower(trim($in['slug'])) : '';
        if (!Slug::isValid($s)) {
            $errors['slug'] = 'Use lower-case English letters, digits and single hyphens only (for example "summer-shirts").';
            return null;
        }
        return $s;
    }

    private function view(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'slug' => (string) $r['slug'],
            'parent_id' => $r['parent_id'] === null ? null : (int) $r['parent_id'],
            'description' => $r['description'],
            'image_url' => $r['image_path'] ? '/uploads/' . $r['image_path'] : null,
            'sort_order' => (int) $r['sort_order'],
            'is_visible' => (bool) $r['is_visible'],
            'product_count' => isset($r['product_count']) ? (int) $r['product_count'] : null,
        ];
    }
}

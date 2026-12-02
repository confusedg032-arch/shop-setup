<?php
declare(strict_types=1);

namespace App\Appearance;

use App\Core\App;
use App\Core\Db;
use PDO;

/** Menu items in the database: save a whole location, read it back as a tree. Validation lives in MenuValidator. */
final class Menus
{
    /** @var callable|null fn(string $slug): bool. Pages do not exist yet (a later task); until it is set every page target is "unresolved". */
    private static $pageExists = null;

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    public static function setPageResolver(?callable $fn): void
    {
        self::$pageExists = $fn;
    }

    /**
     * Replace one location in a single transaction (all or nothing). $clean comes from MenuValidator::check.
     * shortcut: item ids change on every save (delete and insert); nothing else refers to them. Upgrade if something ever needs a stable menu item id.
     */
    public function save(string $location, array $clean): void
    {
        Db::transaction($this->pdo, function () use ($location, $clean): void {
            $this->pdo->prepare('DELETE FROM menu_items WHERE location = ?')->execute([$location]);
            $ins = $this->pdo->prepare('INSERT INTO menu_items (location, label, type, target, parent_id, sort_order, is_visible, open_new_tab, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $now = gmdate('Y-m-d H:i:s');
            foreach (array_values($clean) as $i => $it) {
                $ins->execute([$location, $it['label'], $it['type'], $it['target'], null, $i, (int) $it['visible'], (int) $it['new_tab'], $now, $now]);
                $parent = (int) $this->pdo->lastInsertId();
                foreach (array_values($it['children'] ?? []) as $j => $ch) {
                    $ins->execute([$location, $ch['label'], $ch['type'], $ch['target'], $parent, $j, (int) $ch['visible'], (int) $ch['new_tab'], $now, $now]);
                }
            }
        });
    }

    /**
     * One location as a tree. Each item: id, label, type, target, href (home and link only, else null), visible, new_tab, unresolved, children.
     * A category or page target that does not exist (yet) keeps its item but is flagged unresolved.
     */
    public function tree(string $location, bool $visibleOnly = true): array
    {
        $st = $this->pdo->prepare('SELECT id, label, type, target, parent_id, is_visible, open_new_tab FROM menu_items WHERE location = ? ORDER BY sort_order, id');
        $st->execute([$location]);
        $rows = $st->fetchAll();
        $categoryIds = [];
        foreach ($rows as $r) {
            if ($r['type'] === 'category') {
                $categoryIds[(int) $r['target']] = true;
            }
        }
        $existing = $this->existingCategories(array_keys($categoryIds));

        $byParent = [];
        foreach ($rows as $r) {
            $byParent[$r['parent_id'] === null ? 0 : (int) $r['parent_id']][] = $r;
        }
        $build = function (int $parent) use (&$build, $byParent, $existing, $visibleOnly): array {
            $out = [];
            foreach ($byParent[$parent] ?? [] as $r) {
                if ($visibleOnly && !(int) $r['is_visible']) {
                    continue; // a hidden item hides its sub-items too
                }
                $type = (string) $r['type'];
                $target = (string) $r['target'];
                $out[] = [
                    'id' => (int) $r['id'],
                    'label' => (string) $r['label'],
                    'type' => $type,
                    'target' => $target,
                    'href' => $type === 'home' ? '/' : ($type === 'link' ? $target : null),
                    'visible' => (bool) (int) $r['is_visible'],
                    'new_tab' => (bool) (int) $r['open_new_tab'],
                    'unresolved' => match ($type) {
                        'category' => !isset($existing[(int) $target]),
                        'page' => !(self::$pageExists !== null && (self::$pageExists)($target)),
                        default => false,
                    },
                    'children' => $parent === 0 ? $build((int) $r['id']) : [],
                ];
            }
            return $out;
        };
        return $build(0);
    }

    /** @param int[] $ids @return array<int,true> */
    private function existingCategories(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $this->pdo->prepare("SELECT id FROM categories WHERE id IN ($in)");
            $st->execute(array_values($ids));
            return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
        } catch (\PDOException $e) {
            return []; // no categories table (yet): every category target is unresolved
        }
    }

    /** Choices for the menu editor's target pickers: categories and published pages (task 14). */
    public function targets(): array
    {
        $cats = [];
        try {
            foreach ($this->pdo->query('SELECT id, name, parent_id FROM categories ORDER BY name')->fetchAll() as $r) {
                $cats[] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
            }
        } catch (\PDOException $e) {
            $cats = [];
        }
        $pages = [];
        try {
            foreach ($this->pdo->query("SELECT slug, title FROM pages WHERE status = 'published' AND deleted_at IS NULL ORDER BY title")->fetchAll() as $r) {
                $pages[] = ['slug' => (string) $r['slug'], 'title' => (string) $r['title']];
            }
        } catch (\PDOException $e) {
            $pages = []; // no pages table (yet)
        }
        return ['categories' => $cats, 'pages' => $pages];
    }
}

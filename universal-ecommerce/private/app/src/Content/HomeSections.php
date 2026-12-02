<?php
declare(strict_types=1);

namespace App\Content;

use App\Catalog\V;
use App\Core\App;
use App\Core\Db;
use App\Orders\OrderRepository;
use PDO;

/** Homepage sections: up to 12, each of one of six types, in an order the owner sets. Saves are all-or-nothing. */
final class HomeSections
{
    public function __construct(private PDO $pdo, private ContentImages $images)
    {
    }

    public static function make(): self
    {
        return new self(App::db(), ContentImages::make());
    }

    /** @return list<array> */
    public function list(): array
    {
        return array_map([$this, 'view'], $this->pdo->query('SELECT * FROM home_sections ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM home_sections WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->view($r) : null;
    }

    public function create(array $in): array
    {
        $type = $in['type'] ?? null;
        $errors = [];
        if (!is_string($type) || !isset(SectionSchema::TYPES[$type])) {
            V::fail(['type' => 'Choose one of the six section types.']);
        }
        $visible = V::bool($in, 'is_visible', $errors, false);
        [$cfg, $cfgErrors] = SectionSchema::check($type, $in['config'] ?? null, $this->categoryLookup(), $this->imageLookup());
        $errors += $cfgErrors;
        if (!$errors && $visible && ($blanks = SectionSchema::blanksIn($cfg))) {
            $errors['is_visible'] = self::blankMessage($blanks);
        }
        if (!$errors && (int) $this->pdo->query('SELECT COUNT(*) FROM home_sections')->fetchColumn() >= SectionSchema::MAX_SECTIONS) {
            $errors['type'] = 'The homepage can have up to ' . SectionSchema::MAX_SECTIONS . ' sections. Delete one first.';
        }
        V::failIf($errors);

        $now = gmdate('Y-m-d H:i:s');
        $order = (int) $this->pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM home_sections')->fetchColumn() + 1;
        $this->pdo->prepare('INSERT INTO home_sections (type, config, sort_order, is_visible, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$type, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $order, $visible ? 1 : 0, $now, $now]);
        return $this->find((int) $this->pdo->lastInsertId()) ?? [];
    }

    /** Send "config" (the whole settings object) and/or "is_visible". The type cannot change. */
    public function update(int $id, array $in): array
    {
        $cur = $this->find($id) ?? V::notFound('section');
        $errors = [];
        if (isset($in['type']) && $in['type'] !== $cur['type']) {
            $errors['type'] = 'The type of a section cannot be changed. Add a new section instead.';
        }
        $cfg = $cur['config'];
        if (array_key_exists('config', $in)) {
            [$cfg, $cfgErrors] = SectionSchema::check($cur['type'], $in['config'], $this->categoryLookup(), $this->imageLookup());
            $errors += $cfgErrors;
        }
        $visible = V::bool($in, 'is_visible', $errors, $cur['is_visible']);
        if (!$errors && $visible && !array_key_exists('config', $in)) {
            // switching a section on without editing it: it must be complete (the starter category grid, for example, is not)
            [, $cfgErrors] = SectionSchema::check($cur['type'], $cfg, $this->categoryLookup(), $this->imageLookup());
            $errors += $cfgErrors;
        }
        if (!$errors && $visible && ($blanks = SectionSchema::blanksIn($cfg))) {
            $errors['is_visible'] = self::blankMessage($blanks);
        }
        V::failIf($errors);

        $this->pdo->prepare('UPDATE home_sections SET config = ?, is_visible = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $visible ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
        return $this->find($id) ?? [];
    }

    public function delete(int $id): array
    {
        $cur = $this->find($id) ?? V::notFound('section');
        $this->pdo->prepare('DELETE FROM home_sections WHERE id = ?')->execute([$id]);
        return $cur;
    }

    /** $ids must list every section exactly once, in the new order. */
    public function reorder(mixed $ids): array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            V::fail(['ids' => 'Send the section ids as a list.']);
        }
        $clean = [];
        foreach ($ids as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                V::fail(['ids' => 'Send a list of section ids.']);
            }
            $clean[] = (int) $v;
        }
        $have = array_map('intval', $this->pdo->query('SELECT id FROM home_sections')->fetchAll(PDO::FETCH_COLUMN));
        sort($have);
        $given = $clean;
        sort($given);
        if ($given !== $have) {
            V::fail(['ids' => 'The list must contain every section exactly once. Reload the page and try again.']);
        }
        Db::transaction($this->pdo, function () use ($clean): void {
            $st = $this->pdo->prepare('UPDATE home_sections SET sort_order = ?, updated_at = ? WHERE id = ?');
            $now = gmdate('Y-m-d H:i:s');
            foreach ($clean as $i => $id) {
                $st->execute([$i + 1, $now, $id]);
            }
        });
        return $this->list();
    }

    /**
     * The starter homepage: a hero (with [NEED: ...] text), featured products and a category grid. All hidden. Only when there are no sections yet.
     * @return list<array>
     */
    public function seedStarter(): array
    {
        if ((int) $this->pdo->query('SELECT COUNT(*) FROM home_sections')->fetchColumn() > 0) {
            V::fail(['type' => 'The homepage already has sections. The starter sections can only be added to an empty homepage.']);
        }
        $now = gmdate('Y-m-d H:i:s');
        $rows = [
            ['hero', ['headline' => '[NEED: headline, up to 60 characters]', 'subtitle' => '[NEED: one sentence, up to 120 characters]', 'button_label' => '', 'button_link' => '', 'image_id' => null]],
            ['featured_products', ['title' => 'Featured products', 'source' => 'featured', 'category_id' => null, 'count' => 8]],
            ['category_grid', ['title' => '', 'category_ids' => []]],
        ];
        $ins = $this->pdo->prepare('INSERT INTO home_sections (type, config, sort_order, is_visible, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?)');
        Db::transaction($this->pdo, function () use ($rows, $ins, $now): void {
            foreach ($rows as $i => [$type, $cfg]) {
                $ins->execute([$type, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $i + 1, $now, $now]);
            }
        });
        return $this->list();
    }

    // ---- helpers -------------------------------------------------------------------------------------------------

    public function view(array $r): array
    {
        $cfg = json_decode((string) $r['config'], true);
        $cfg = is_array($cfg) ? $cfg : [];
        return [
            'id' => (int) $r['id'],
            'type' => (string) $r['type'],
            'type_label' => SectionSchema::TYPES[$r['type']]['label'] ?? (string) $r['type'],
            'config' => $cfg,
            'is_visible' => (int) $r['is_visible'] === 1,
            'sort_order' => (int) $r['sort_order'],
            'blanks' => SectionSchema::blanksIn($cfg),
            'updated_at' => OrderRepository::iso((string) $r['updated_at']),
        ];
    }

    private function categoryLookup(): callable
    {
        return function (array $ids): array {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if ($ids === []) {
                return [];
            }
            try {
                $st = $this->pdo->prepare('SELECT id FROM categories WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $st->execute($ids);
                return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
            } catch (\PDOException) {
                return [];
            }
        };
    }

    private function imageLookup(): callable
    {
        return fn(array $ids): array => $this->images->existing($ids);
    }

    private static function blankMessage(array $blanks): string
    {
        return 'Replace the [NEED: ...] text (' . count($blanks) . ' left) before showing this section on the homepage.';
    }
}

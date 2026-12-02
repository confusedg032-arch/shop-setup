<?php
declare(strict_types=1);

namespace App\Content;

use App\Catalog\ImageStore;
use App\Catalog\V;
use App\Core\App;
use App\Core\Logger;
use App\Http\ApiException;
use PDO;

/** Pictures for pages and homepage sections. Same pipeline as product photos (ImageStore), folder uploads/content/. */
final class ContentImages
{
    public function __construct(private PDO $pdo, private ImageStore $store)
    {
    }

    public static function make(): self
    {
        return new self(App::db(), ImageStore::make());
    }

    public static function view(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'urls' => ['large' => '/uploads/' . $r['path_large'], 'medium' => '/uploads/' . $r['path_medium'], 'thumb' => '/uploads/' . $r['path_thumb']],
            'width' => (int) $r['width'],
            'height' => (int) $r['height'],
            'alt_text' => (string) $r['alt_text'],
        ];
    }

    /** @return list<array> newest first */
    public function list(): array
    {
        return array_map([self::class, 'view'], $this->pdo->query('SELECT * FROM content_images ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM content_images WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param int[] $ids @return array<int,true> the ids that exist */
    public function existing(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $st = $this->pdo->prepare('SELECT id FROM content_images WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Lookup for Markup::render: id -> src/alt/size, or null. */
    public function resolver(): callable
    {
        $cache = [];
        return function (int $id) use (&$cache): ?array {
            if (!array_key_exists($id, $cache)) {
                $r = $this->find($id);
                if ($r === null) {
                    $cache[$id] = null;
                } else {
                    // the medium file is at most 800 px wide, never enlarged: give its real size
                    $w = max(1, min(800, (int) $r['width']));
                    $cache[$id] = ['src' => '/uploads/' . $r['path_medium'], 'alt' => (string) $r['alt_text'], 'width' => $w, 'height' => max(1, (int) round((int) $r['height'] * $w / max(1, (int) $r['width'])))];
                }
            }
            return $cache[$id];
        };
    }

    public function add(string $tmpPath, string $altText = ''): array
    {
        $alt = self::alt($altText);
        $saved = $this->store->store($tmpPath, 'content'); // checks the bytes, re-encodes, three sizes, random names
        try {
            $this->pdo->prepare('INSERT INTO content_images (path_large, path_medium, path_thumb, width, height, alt_text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$saved['path_large'], $saved['path_medium'], $saved['path_thumb'], $saved['width'], $saved['height'], $alt, gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            $this->store->delete([$saved['path_large'], $saved['path_medium'], $saved['path_thumb']]);
            throw $e;
        }
        return self::view($this->find((int) $this->pdo->lastInsertId()) ?? []);
    }

    public function setAlt(int $id, mixed $alt): array
    {
        $this->find($id) ?? V::notFound('picture');
        if (!is_string($alt)) {
            V::fail(['alt_text' => 'Write the picture description as text.']);
        }
        $this->pdo->prepare('UPDATE content_images SET alt_text = ? WHERE id = ?')->execute([self::alt($alt), $id]);
        return self::view($this->find($id) ?? []);
    }

    /** Refused with the reason while a page or a homepage section uses the picture. */
    public function delete(int $id): void
    {
        $img = $this->find($id) ?? V::notFound('picture');
        $uses = $this->usedBy($id);
        if ($uses) {
            throw new ApiException(409, 'image_in_use', 'This picture is used by ' . self::sentence($uses) . '. Remove it there first, then delete it.', ['used_by' => implode('; ', $uses)]);
        }
        $this->pdo->prepare('DELETE FROM content_images WHERE id = ?')->execute([$id]);
        $failed = $this->store->delete([$img['path_large'], $img['path_medium'], $img['path_thumb']]);
        if ($failed) {
            Logger::warning('Content picture files could not be deleted from disk', ['paths' => $failed]);
        }
    }

    /** @return list<string> plain descriptions of what uses the picture */
    public function usedBy(int $id): array
    {
        $uses = [];
        $st = $this->pdo->prepare('SELECT title, body FROM pages WHERE deleted_at IS NULL AND body LIKE ?');
        $st->execute(['%[image:' . $id . ']%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (in_array($id, Markup::imageIds((string) $p['body']), true)) {
                $uses[] = 'the page "' . mb_substr((string) $p['title'], 0, 60) . '"';
            }
        }
        foreach ($this->pdo->query('SELECT id, type, config FROM home_sections')->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $cfg = json_decode((string) $s['config'], true);
            if (is_array($cfg) && in_array($id, SectionSchema::imageIdsIn((string) $s['type'], $cfg), true)) {
                $uses[] = 'the homepage section "' . (SectionSchema::TYPES[$s['type']]['label'] ?? $s['type']) . '"';
            }
        }
        return $uses;
    }

    private static function sentence(array $uses): string
    {
        $shown = array_slice($uses, 0, 3);
        return implode(', ', $shown) . (count($uses) > 3 ? ' and ' . (count($uses) - 3) . ' more' : '');
    }

    private static function alt(string $t): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));
        if (preg_match('/[<>]/', $t) === 1) {
            V::fail(['alt_text' => 'Describe the picture in plain words (no < or > characters).']);
        }
        if (mb_strlen($t) > 255) {
            V::fail(['alt_text' => 'The description can be at most 255 characters.']);
        }
        return $t;
    }
}

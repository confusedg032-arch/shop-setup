<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use App\Core\Db;
use App\Core\Logger;
use App\Http\ApiException;
use PDO;

/** Photos of a product: upload (through ImageStore), delete, reorder, primary, alt text. At most 10 per product. */
final class ProductImages
{
    public const MAX_PER_PRODUCT = 10;

    public function __construct(private PDO $pdo, private ImageStore $store)
    {
    }

    public static function make(): self
    {
        return new self(App::db(), ImageStore::make());
    }

    /** @return array<int,array> */
    public static function listFor(PDO $pdo, int $productId): array
    {
        $st = $pdo->prepare('SELECT * FROM product_images WHERE product_id = ? ORDER BY sort_order, id');
        $st->execute([$productId]);
        return array_map([self::class, 'view'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function view(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'product_id' => (int) $r['product_id'],
            'urls' => [
                'large' => '/uploads/' . $r['path_large'],
                'medium' => '/uploads/' . $r['path_medium'],
                'thumb' => '/uploads/' . $r['path_thumb'],
            ],
            'width' => (int) $r['width'],
            'height' => (int) $r['height'],
            'alt_text' => (string) $r['alt_text'],
            'sort_order' => (int) $r['sort_order'],
            'is_primary' => (bool) $r['is_primary'],
        ];
    }

    /** Add one photo from an uploaded temp file. The first photo becomes the primary one. */
    public function add(int $productId, string $tmpPath, string $altText = ''): array
    {
        $this->requireProduct($productId);
        if ($this->count($productId) >= self::MAX_PER_PRODUCT) {
            throw new ApiException(422, 'validation_failed', 'A product can have up to ' . self::MAX_PER_PRODUCT . ' photos. Delete one first.', ['image' => 'Photo limit reached (' . self::MAX_PER_PRODUCT . ').']);
        }
        $alt = mb_substr(trim($altText), 0, 255);
        $saved = $this->store->store($tmpPath); // validates, re-encodes, writes three files
        try {
            $id = Db::transaction($this->pdo, function () use ($productId, $saved, $alt): int {
                if ($this->count($productId) >= self::MAX_PER_PRODUCT) {
                    throw new ApiException(422, 'validation_failed', 'A product can have up to ' . self::MAX_PER_PRODUCT . ' photos.', ['image' => 'Photo limit reached.']);
                }
                $st = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1, COUNT(*) FROM product_images WHERE product_id = ?');
                $st->execute([$productId]);
                [$next, $n] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
                $now = gmdate('Y-m-d H:i:s');
                $this->pdo->prepare(
                    'INSERT INTO product_images (product_id, path_large, path_medium, path_thumb, width, height, alt_text, sort_order, is_primary, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$productId, $saved['path_large'], $saved['path_medium'], $saved['path_thumb'], $saved['width'], $saved['height'], $alt, $next, $n === 0 ? 1 : 0, $now, $now]);
                return (int) $this->pdo->lastInsertId();
            });
        } catch (\Throwable $e) {
            $this->store->delete([$saved['path_large'], $saved['path_medium'], $saved['path_thumb']]); // do not leave orphan files
            throw $e;
        }
        return $this->find($productId, $id) ?? [];
    }

    /** Deletes the row and its three files. A new primary is chosen when the primary was deleted. */
    public function delete(int $productId, int $imageId): void
    {
        $this->requireProduct($productId);
        $img = $this->findRow($productId, $imageId) ?? V::notFound('photo');
        Db::transaction($this->pdo, function () use ($productId, $imageId, $img): void {
            // variants pointing at it must not keep a dead reference (the foreign key also does this on MySQL)
            $this->pdo->prepare('UPDATE product_variants SET image_id = NULL WHERE image_id = ?')->execute([$imageId]);
            $this->pdo->prepare('DELETE FROM product_images WHERE id = ? AND product_id = ?')->execute([$imageId, $productId]);
            if ((int) $img['is_primary'] === 1) {
                $st = $this->pdo->prepare('SELECT id FROM product_images WHERE product_id = ? ORDER BY sort_order, id LIMIT 1');
                $st->execute([$productId]);
                $first = $st->fetchColumn();
                if ($first !== false) {
                    $this->pdo->prepare('UPDATE product_images SET is_primary = 1 WHERE id = ?')->execute([(int) $first]);
                }
            }
        });
        $failed = $this->store->delete([$img['path_large'], $img['path_medium'], $img['path_thumb']]);
        if ($failed) {
            Logger::warning('Photo files could not be deleted from disk', ['paths' => $failed]);
        }
    }

    /** $ids must list every photo of the product exactly once. */
    public function reorder(int $productId, array $ids): array
    {
        $this->requireProduct($productId);
        $clean = [];
        foreach ($ids as $v) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
                V::fail(['ids' => 'Send a list of photo ids.']);
            }
            $clean[] = (int) $v;
        }
        $st = $this->pdo->prepare('SELECT id FROM product_images WHERE product_id = ?');
        $st->execute([$productId]);
        $have = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $a = $have;
        $b = $clean;
        sort($a);
        sort($b);
        if ($a !== $b || count(array_unique($clean)) !== count($clean)) {
            V::fail(['ids' => 'The list must contain every photo of this product, once each. Reload and try again.']);
        }
        Db::transaction($this->pdo, function () use ($clean): void {
            $up = $this->pdo->prepare('UPDATE product_images SET sort_order = ?, updated_at = ? WHERE id = ?');
            $now = gmdate('Y-m-d H:i:s');
            foreach ($clean as $i => $id) {
                $up->execute([$i + 1, $now, $id]);
            }
        });
        return self::listFor($this->pdo, $productId);
    }

    public function setPrimary(int $productId, int $imageId): array
    {
        $this->requireProduct($productId);
        $this->findRow($productId, $imageId) ?? V::notFound('photo');
        Db::transaction($this->pdo, function () use ($productId, $imageId): void {
            $this->pdo->prepare('UPDATE product_images SET is_primary = 0 WHERE product_id = ?')->execute([$productId]);
            $this->pdo->prepare('UPDATE product_images SET is_primary = 1, updated_at = ? WHERE id = ? AND product_id = ?')->execute([gmdate('Y-m-d H:i:s'), $imageId, $productId]);
        });
        return self::listFor($this->pdo, $productId);
    }

    public function setAlt(int $productId, int $imageId, mixed $alt): array
    {
        $this->requireProduct($productId);
        $this->findRow($productId, $imageId) ?? V::notFound('photo');
        if (!is_string($alt)) {
            V::fail(['alt_text' => 'Alt text must be text.']);
        }
        $alt = trim($alt);
        if (mb_strlen($alt) > 255) {
            V::fail(['alt_text' => 'Alt text must be at most 255 characters.']);
        }
        $this->pdo->prepare('UPDATE product_images SET alt_text = ?, updated_at = ? WHERE id = ? AND product_id = ?')->execute([$alt, gmdate('Y-m-d H:i:s'), $imageId, $productId]);
        return $this->find($productId, $imageId) ?? [];
    }

    public function find(int $productId, int $imageId): ?array
    {
        $r = $this->findRow($productId, $imageId);
        return $r ? self::view($r) : null;
    }

    private function findRow(int $productId, int $imageId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM product_images WHERE id = ? AND product_id = ?');
        $st->execute([$imageId, $productId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function count(int $productId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = ?');
        $st->execute([$productId]);
        return (int) $st->fetchColumn();
    }

    private function requireProduct(int $productId): void
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$productId]);
        if ((int) $st->fetchColumn() < 1) {
            V::notFound('product');
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Catalog;

use App\Core\App;
use App\Core\Db;
use PDO;

/**
 * Saves a product's options (Size, Colour ...) and its variants in one go.
 *
 * Input:
 *   options:  [ {id?, name, values: [ "S" | {id?, value}, ... ]}, ... ]      (at most 3 options)
 *   variants: [ {id?, values: ["S","Red"], sku?, price?, sale_price?, is_active?, image_id?,
 *                stock_quantity? (new variants only: starting stock),
 *                stock_change? (existing variants only: +/- whole number, recorded as a stock movement)}, ... ]
 * The server owns the list of combinations: it is every value of option 1 x option 2 x option 3 (at most 100).
 *  - A combination that already exists (same set of option values) keeps its variant, its id and its stock.
 *  - A new combination gets a new variant (data from `variants` when sent, else defaults).
 *  - A combination that no longer exists is removed; its stock is written off with a stock movement.
 *  - Renaming an option or a value keeps its id, so its variants and stock are kept.
 *  - No options at all = a simple product (own stock); stock of removed variants moves to the product.
 */
final class Variants
{
    public const MAX_OPTIONS = 3;
    public const MAX_VARIANTS = 100;
    public const MAX_VALUES = 50;

    public function __construct(private PDO $pdo)
    {
    }

    public static function make(): self
    {
        return new self(App::db());
    }

    /** @return array the full product (same as Products::get) */
    public function save(int $productId, array $in, ?int $adminId): array
    {
        $products = new Products($this->pdo);
        $product = $products->row($productId) ?? V::notFound('product');
        [$options, $rows] = $this->validate($productId, $product, $in);

        try {
            Db::transaction($this->pdo, function () use ($productId, $product, $options, $rows, $adminId): void {
                $this->apply($productId, $product, $options, $rows, $adminId);
            });
        } catch (\PDOException $e) {
            if (V::isDuplicateKey($e)) {
                V::fail(['variants' => 'Two variants cannot share a SKU. Check the SKU column.']);
            }
            throw $e;
        }
        return $products->get($productId) ?? [];
    }

    // ---- validation ---------------------------------------------------------------------------------------

    /**
     * @return array{0:array,1:array} cleaned options and cleaned variant rows (each row remembers its input index)
     */
    private function validate(int $productId, array $product, array $in): array
    {
        $errors = [];
        $optsIn = $in['options'] ?? [];
        $varsIn = $in['variants'] ?? [];
        if (!is_array($optsIn) || !array_is_list($optsIn)) {
            V::fail(['options' => 'Send options as a list.']);
        }
        if (!is_array($varsIn) || !array_is_list($varsIn)) {
            V::fail(['variants' => 'Send variants as a list.']);
        }
        if (count($optsIn) > self::MAX_OPTIONS) {
            V::fail(['options' => 'A product can have at most ' . self::MAX_OPTIONS . ' options (for example Size, Colour).']);
        }
        if (!$optsIn && $varsIn) {
            V::fail(['variants' => 'Add at least one option before adding variants.']);
        }

        // existing ids that belong to this product
        $st = $this->pdo->prepare('SELECT id FROM product_options WHERE product_id = ?');
        $st->execute([$productId]);
        $ownOptions = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $ownValues = [];
        if ($ownOptions) {
            $sv = $this->pdo->query('SELECT id, option_id FROM product_option_values WHERE option_id IN (' . implode(',', $ownOptions) . ')');
            foreach ($sv->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ownValues[(int) $r['id']] = (int) $r['option_id'];
            }
        }

        $ownByName = [];
        $ownValueText = []; // option id => [lower value => value id]
        if ($ownOptions) {
            foreach ($this->pdo->query('SELECT id, name FROM product_options WHERE id IN (' . implode(',', $ownOptions) . ')')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ownByName[mb_strtolower((string) $r['name'])] = (int) $r['id'];
            }
            foreach ($this->pdo->query('SELECT id, option_id, value FROM product_option_values WHERE option_id IN (' . implode(',', $ownOptions) . ')')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ownValueText[(int) $r['option_id']][mb_strtolower((string) $r['value'])] = (int) $r['id'];
            }
        }
        $claimedOptions = [];
        $claimedValues = [];
        $options = [];
        $seenNames = [];
        $combos = $optsIn ? 1 : 0;
        foreach ($optsIn as $i => $o) {
            $p = "options.$i";
            if (!is_array($o)) {
                $errors[$p . '.name'] = 'Each option needs a name and values.';
                continue;
            }
            $errors2 = [];
            $name = V::text($o, 'name', 50, true, $errors2, 'Option name');
            if (isset($errors2['name'])) {
                $errors[$p . '.name'] = $errors2['name'];
            }
            $oid = $this->idOrNull($o['id'] ?? null);
            if ($oid === null && $name !== null) {
                // a client that sends no ids still keeps its variants: match an existing option by name
                $key = mb_strtolower($name);
                if (isset($ownByName[$key]) && !isset($claimedOptions[$ownByName[$key]])) {
                    $oid = $ownByName[$key];
                }
            }
            if ($oid !== null) {
                $claimedOptions[$oid] = true;
            }
            if ($oid !== null && !in_array($oid, $ownOptions, true)) {
                $errors[$p . '.name'] = 'This option does not belong to the product. Reload and try again.';
            }
            if ($name !== null) {
                $k = mb_strtolower($name);
                if (isset($seenNames[$k])) {
                    $errors[$p . '.name'] = 'Option names must be different.';
                }
                $seenNames[$k] = true;
            }
            $valsIn = $o['values'] ?? null;
            if (!is_array($valsIn) || !array_is_list($valsIn) || count($valsIn) < 1) {
                $errors[$p . '.values'] = 'Add at least one value.';
                continue;
            }
            if (count($valsIn) > self::MAX_VALUES) {
                $errors[$p . '.values'] = 'At most ' . self::MAX_VALUES . ' values per option.';
                continue;
            }
            $vals = [];
            $seenVals = [];
            foreach ($valsIn as $j => $v) {
                $vid = null;
                $text = null;
                if (is_string($v)) {
                    $text = trim($v);
                } elseif (is_array($v) && isset($v['value']) && is_string($v['value'])) {
                    $text = trim($v['value']);
                    $vid = $this->idOrNull($v['id'] ?? null);
                }
                if ($text === null || $text === '' || mb_strlen($text) > 50 || preg_match('/[\x00-\x1F]/', $text)) {
                    $errors["$p.values.$j"] = 'Each value must be 1 to 50 characters.';
                    continue;
                }
                if ($vid === null && $oid !== null) {
                    $m = $ownValueText[$oid][mb_strtolower($text)] ?? null;
                    if ($m !== null && !isset($claimedValues[$m])) {
                        $vid = $m; // same text as an existing value: keep it (and its variants)
                    }
                }
                if ($vid !== null && (($ownValues[$vid] ?? null) !== $oid || $oid === null)) {
                    $errors["$p.values.$j"] = 'This value does not belong to the option. Reload and try again.';
                    continue;
                }
                $k = mb_strtolower($text);
                if (isset($seenVals[$k])) {
                    $errors["$p.values.$j"] = 'Values in one option must be different.';
                    continue;
                }
                $seenVals[$k] = true;
                if ($vid !== null) {
                    $claimedValues[$vid] = true;
                }
                $vals[] = ['id' => $vid, 'value' => $text];
            }
            $combos *= max(1, count($vals));
            $options[] = ['id' => $oid, 'name' => $name ?? '', 'values' => $vals];
        }
        V::failIf($errors);
        if ($combos > self::MAX_VARIANTS) {
            V::fail(['options' => "These options make $combos combinations. The limit is " . self::MAX_VARIANTS . '. Remove some values.']);
        }

        // variant rows
        $skuSeen = [];
        $rows = [];
        $matrixKeys = [];
        foreach ($this->matrix($options) as $combo) {
            $matrixKeys[implode("\x1F", array_map('mb_strtolower', $combo))] = true;
        }
        $baseRegular = Money::fromDb($product['price']) ?? 0;
        $existingVariantIds = [];
        $st = $this->pdo->prepare('SELECT id FROM product_variants WHERE product_id = ?');
        $st->execute([$productId]);
        $existingVariantIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $imageIds = [];
        $si = $this->pdo->prepare('SELECT id FROM product_images WHERE product_id = ?');
        $si->execute([$productId]);
        $imageIds = array_map('intval', $si->fetchAll(PDO::FETCH_COLUMN));
        $products = new Products($this->pdo);
        $usedCombos = [];
        foreach ($varsIn as $i => $r) {
            $p = "variants.$i";
            if (!is_array($r)) {
                $errors[$p . '.values'] = 'Each variant must be an object.';
                continue;
            }
            $vals = $r['values'] ?? null;
            if (!is_array($vals) || count($vals) !== count($options)) {
                $errors[$p . '.values'] = 'Give one value for each option.';
                continue;
            }
            $key = implode("\x1F", array_map(static fn($v) => mb_strtolower(is_string($v) ? trim($v) : "\x00"), $vals));
            if (!isset($matrixKeys[$key])) {
                $errors[$p . '.values'] = 'This combination is not made by the options above.';
                continue;
            }
            if (isset($usedCombos[$key])) {
                $errors[$p . '.values'] = 'This combination is listed twice.';
                continue;
            }
            $usedCombos[$key] = true;
            $e = [];
            $vid = $this->idOrNull($r['id'] ?? null);
            if ($vid !== null && !in_array($vid, $existingVariantIds, true)) {
                $errors[$p . '.id'] = 'This variant does not belong to the product. Reload and try again.';
            }
            $sku = V::text($r, 'sku', 64, false, $e, 'SKU');
            if ($sku !== null && !isset($e['sku']) && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/ ]*$/D', $sku)) {
                $e['sku'] = 'SKU may use letters, digits, spaces and . _ - / only.';
            }
            if ($sku !== null && !isset($e['sku'])) {
                $lk = mb_strtolower($sku);
                if (isset($skuSeen[$lk])) {
                    $e['sku'] = 'This SKU is used twice in the list.';
                }
                $skuSeen[$lk] = true;
            }
            $price = V::money($r, 'price', $e, 'Price', true);
            $sale = V::money($r, 'sale_price', $e, 'Sale price', true);
            $cost = V::money($r, 'cost_price', $e, 'Cost price', true);
            $regular = $price ?? $baseRegular;
            if ($sale !== null && !isset($e['sale_price']) && !isset($e['price']) && $sale >= $regular) {
                $e['sale_price'] = 'Sale price must be lower than the price.';
            }
            $active = V::bool($r, 'is_active', $e, true);
            $imageId = null;
            if (isset($r['image_id']) && $r['image_id'] !== null && $r['image_id'] !== '') {
                $imageId = $this->idOrNull($r['image_id']);
                if ($imageId === null || !in_array($imageId, $imageIds, true)) {
                    $e['image_id'] = 'Choose one of this product\'s photos.';
                }
            }
            $stockNew = V::int($r, 'stock_quantity', $e, 0, 1000000, 'Stock', 0);
            $stockChange = V::int($r, 'stock_change', $e, -1000000, 1000000, 'Stock change', 0);
            foreach ($e as $k => $msg) {
                $errors["$p.$k"] = $msg;
            }
            $rows[] = [
                'index' => $i, 'key' => $key, 'id' => $vid, 'sku' => $sku, 'price' => $price, 'sale' => $sale, 'cost' => $cost,
                'active' => $active, 'image_id' => $imageId, 'stock_new' => $stockNew ?? 0, 'stock_change' => $stockChange ?? 0,
            ];
        }
        V::failIf($errors);

        // SKUs must not clash with other products or other variants (variants of this product are replaced by this save)
        foreach ($rows as $r) {
            if ($r['sku'] !== null && $products->skuTaken($r['sku'], $productId, $existingVariantIds)) {
                $errors['variants.' . $r['index'] . '.sku'] = 'This SKU is already used by another product or variant.';
            }
        }
        V::failIf($errors);
        return [$options, $rows];
    }

    // ---- applying -----------------------------------------------------------------------------------------

    private function apply(int $productId, array $product, array $options, array $rows, ?int $adminId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stock = new Stock($this->pdo);
        $track = (int) $product['track_stock'] === 1;
        $wasVariants = (int) $product['has_variants'] === 1;

        // 1) options and values: update, insert, delete (links of removed values are removed first, by hand)
        $st = $this->pdo->prepare('SELECT id FROM product_options WHERE product_id = ?');
        $st->execute([$productId]);
        $oldOptionIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $keepOptionIds = array_values(array_filter(array_map(static fn($o) => $o['id'], $options)));
        $dropOptions = array_values(array_diff($oldOptionIds, $keepOptionIds));
        if ($dropOptions) {
            $this->removeValues('option_id IN (' . implode(',', $dropOptions) . ')');
            $this->pdo->exec('DELETE FROM product_options WHERE id IN (' . implode(',', $dropOptions) . ')');
        }
        $valueIdByKey = []; // "optionIndex\x1Flower value" => value id
        foreach ($options as $oi => $o) {
            if ($o['id'] === null) {
                $this->pdo->prepare('INSERT INTO product_options (product_id, name, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$productId, $o['name'], $oi + 1, $now, $now]);
                $optionId = (int) $this->pdo->lastInsertId();
            } else {
                $optionId = $o['id'];
                $this->pdo->prepare('UPDATE product_options SET name = ?, sort_order = ?, updated_at = ? WHERE id = ?')->execute([$o['name'], $oi + 1, $now, $optionId]);
            }
            $sv = $this->pdo->prepare('SELECT id FROM product_option_values WHERE option_id = ?');
            $sv->execute([$optionId]);
            $oldVals = array_map('intval', $sv->fetchAll(PDO::FETCH_COLUMN));
            $keepVals = array_values(array_filter(array_map(static fn($v) => $v['id'], $o['values'])));
            $dropVals = array_values(array_diff($oldVals, $keepVals));
            if ($dropVals) {
                $this->removeValues('option_value_id IN (' . implode(',', $dropVals) . ')', true);
                $this->pdo->exec('DELETE FROM product_option_values WHERE id IN (' . implode(',', $dropVals) . ')');
            }
            foreach ($o['values'] as $vi => $v) {
                if ($v['id'] === null) {
                    $this->pdo->prepare('INSERT INTO product_option_values (option_id, value, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$optionId, $v['value'], $vi + 1, $now, $now]);
                    $valueId = (int) $this->pdo->lastInsertId();
                } else {
                    $valueId = $v['id'];
                    $this->pdo->prepare('UPDATE product_option_values SET value = ?, sort_order = ?, updated_at = ? WHERE id = ?')->execute([$v['value'], $vi + 1, $now, $valueId]);
                }
                $valueIdByKey[$oi . "\x1F" . mb_strtolower($v['value'])] = $valueId;
            }
        }

        // 2) existing variants and the value sets they are still linked to
        $st = $this->pdo->prepare('SELECT * FROM product_variants WHERE product_id = ? ORDER BY id');
        $st->execute([$productId]);
        $variants = $st->fetchAll(PDO::FETCH_ASSOC);
        $links = [];
        if ($variants) {
            $ids = implode(',', array_map(static fn($r) => (int) $r['id'], $variants));
            foreach ($this->pdo->query("SELECT variant_id, option_value_id FROM variant_option_values WHERE variant_id IN ($ids)")->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $links[(int) $l['variant_id']][] = (int) $l['option_value_id'];
            }
        }
        $bySet = [];
        foreach ($variants as $v) {
            $set = $links[(int) $v['id']] ?? [];
            sort($set);
            $bySet[implode(',', $set)] = $v;
        }
        $rowByKey = [];
        foreach ($rows as $r) {
            $rowByKey[$r['key']] = $r;
        }

        // 3) walk the full matrix: keep, update or create
        $matched = [];
        $order = 0;
        $optCount = count($options);
        foreach ($this->matrix($options) as $combo) {
            $order++;
            $valueIds = [];
            foreach ($combo as $oi => $text) {
                $valueIds[] = $valueIdByKey[$oi . "\x1F" . mb_strtolower($text)];
            }
            $set = $valueIds;
            sort($set);
            $setKey = implode(',', $set);
            $row = $rowByKey[implode("\x1F", array_map('mb_strtolower', $combo))] ?? null;
            $existing = $optCount > 0 ? ($bySet[$setKey] ?? null) : null;
            if ($existing !== null) {
                $matched[(int) $existing['id']] = true;
                $vid = (int) $existing['id'];
                if ($row !== null) {
                    $this->pdo->prepare('UPDATE product_variants SET sku = ?, price = ?, sale_price = ?, cost_price = ?, image_id = ?, is_active = ?, sort_order = ?, updated_at = ? WHERE id = ?')
                        ->execute([$row['sku'], Money::toDb($row['price']), Money::toDb($row['sale']), Money::toDb($row['cost']), $row['image_id'], $row['active'] ? 1 : 0, $order, $now, $vid]);
                    if ($row['stock_change'] !== 0) {
                        $res = $stock->adjust($productId, $vid, (int) $row['stock_change'], 'correction', 'Edited in the variants table', $adminId);
                        if (!$res->ok) {
                            V::fail(['variants.' . $row['index'] . '.stock_change' => $res->message === 'Out of stock.' || str_starts_with($res->message, 'Not enough') ? 'Stock cannot go below zero.' : $res->message]);
                        }
                    }
                } else {
                    $this->pdo->prepare('UPDATE product_variants SET sort_order = ?, updated_at = ? WHERE id = ?')->execute([$order, $now, $vid]);
                }
                continue;
            }
            // new combination
            $startStock = $row['stock_new'] ?? 0;
            $this->pdo->prepare(
                'INSERT INTO product_variants (product_id, sku, price, sale_price, cost_price, stock_quantity, image_id, is_active, sort_order, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$productId, $row['sku'] ?? null, Money::toDb($row['price'] ?? null), Money::toDb($row['sale'] ?? null), Money::toDb($row['cost'] ?? null), $track ? $startStock : 0,
                $row['image_id'] ?? null, ($row['active'] ?? true) ? 1 : 0, $order, $now, $now]);
            $vid = (int) $this->pdo->lastInsertId();
            foreach ($valueIds as $valueId) {
                $this->pdo->prepare('INSERT INTO variant_option_values (variant_id, option_value_id, created_at, updated_at) VALUES (?, ?, ?, ?)')->execute([$vid, $valueId, $now, $now]);
            }
            if ($track && $startStock > 0) {
                $stock->movement($productId, $vid, $startStock, 'manual', null, 'Starting stock', $adminId);
            }
        }

        // 4) variants that no longer exist: write off their stock (history stays), then remove
        $moved = 0;
        foreach ($variants as $v) {
            $vid = (int) $v['id'];
            if (isset($matched[$vid])) {
                continue;
            }
            $qty = (int) $v['stock_quantity'];
            if ($track && $qty !== 0) {
                $stock->movement($productId, $vid, -$qty, 'correction', null, 'Variant removed', $adminId);
                $moved += (int) $v['is_active'] === 1 ? $qty : 0;
            }
            $this->pdo->prepare('DELETE FROM variant_option_values WHERE variant_id = ?')->execute([$vid]);
            $this->pdo->prepare('DELETE FROM product_variants WHERE id = ?')->execute([$vid]);
        }

        // 5) product flag and the stock that must never be counted twice
        $hasNow = $optCount > 0;
        if ($hasNow && !$wasVariants && $track && (int) $product['stock_quantity'] !== 0) {
            $stock->movement($productId, null, -(int) $product['stock_quantity'], 'correction', null, 'Moved to variants', $adminId);
            $this->pdo->prepare('UPDATE products SET stock_quantity = 0 WHERE id = ?')->execute([$productId]);
        }
        if (!$hasNow && $wasVariants && $track && $moved > 0) {
            $stock->movement($productId, null, $moved, 'correction', null, 'Moved from removed variants', $adminId);
            $this->pdo->prepare('UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?')->execute([$moved, $productId]);
        }
        $this->pdo->prepare('UPDATE products SET has_variants = ?, updated_at = ? WHERE id = ?')->execute([$hasNow ? 1 : 0, $now, $productId]);
    }

    private function removeValues(string $where, bool $byValue = false): void
    {
        if ($byValue) {
            $this->pdo->exec("DELETE FROM variant_option_values WHERE $where");
            return;
        }
        // $where is "option_id IN (...)": links of every value of those options
        $this->pdo->exec("DELETE FROM variant_option_values WHERE option_value_id IN (SELECT id FROM product_option_values WHERE $where)");
        $this->pdo->exec("DELETE FROM product_option_values WHERE $where");
    }

    /** Every combination of the options' values, first option changes slowest. Each combo is a list of value texts. */
    private function matrix(array $options): \Generator
    {
        if (!$options) {
            return;
        }
        $lists = array_map(static fn($o) => array_map(static fn($v) => $v['value'], $o['values']), $options);
        $idx = array_fill(0, count($lists), 0);
        while (true) {
            $combo = [];
            foreach ($lists as $i => $l) {
                $combo[$i] = $l[$idx[$i]];
            }
            yield $combo;
            $i = count($lists) - 1;
            while ($i >= 0) {
                $idx[$i]++;
                if ($idx[$i] < count($lists[$i])) {
                    break;
                }
                $idx[$i] = 0;
                $i--;
            }
            if ($i < 0) {
                return;
            }
        }
    }

    private function idOrNull(mixed $v): ?int
    {
        if (is_int($v) && $v > 0) {
            return $v;
        }
        if (is_string($v) && ctype_digit($v) && $v !== '0') {
            return (int) $v;
        }
        return null;
    }
}

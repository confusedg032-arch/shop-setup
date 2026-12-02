<?php
declare(strict_types=1);

// Run: php private/tests/costs_test.php     (no web server, no MySQL: SQLite in memory, real migrations)
// Foundation F5: product and variant cost, the one rule that picks one, and the cost kept on an order line.
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Catalog\Costs;
use App\Catalog\Products;
use App\Catalog\Variants;
use App\Http\ApiException;
use App\Orders\DbCatalog;
use App\Orders\DbStock;
use App\Orders\OrderCosts;
use App\Orders\OrderService;
use App\Orders\OrderSettings;

date_default_timezone_set('UTC');

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : "  [$extra]") . "\n";
    $fails += $ok ? 0 : 1;
}
function fieldError(callable $fn, string $field): bool
{
    try {
        $fn();
    } catch (ApiException $e) {
        return isset($e->fields[$field]);
    }
    return false;
}
function newDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $mig = dirname(__DIR__) . '/migrations/';
    MysqlToSqlite::apply($pdo, array_map(static fn(string $f): string => $mig . $f, [
        '0200_create_admin_users.sql', '0400_create_categories.sql', '0401_create_products.sql',
        '0402_create_product_options.sql', '0403_create_product_option_values.sql', '0404_create_product_images.sql',
        '0405_create_product_variants.sql', '0406_create_variant_option_values.sql', '0407_create_stock_movements.sql',
        '0500_create_orders.sql', '0501_create_order_items.sql', '0502_create_order_events.sql',
        '0503_create_order_flags.sql', '0504_add_orders_source_facts.sql', '1501_add_cost_fields.sql', '1502_create_order_costs.sql',
    ]));
    return $pdo;
}
function seedProduct(PDO $pdo, array $o = []): int
{
    $now = gmdate('Y-m-d H:i:s');
    $o += ['name' => 'Cotton Shirt', 'price' => '500.00', 'cost' => null, 'stock' => 10];
    $pdo->prepare('INSERT INTO products (name, slug, sku, price, cost_price, status, track_stock, stock_quantity, allow_backorder, has_variants, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$o['name'], 'p-' . bin2hex(random_bytes(6)), null, $o['price'], $o['cost'], 'published', 1, $o['stock'], 0, 0, $now, $now]);
    return (int) $pdo->lastInsertId();
}
function order(PDO $pdo, array $lines): array
{
    return (new OrderService($pdo, new DbCatalog($pdo), new DbStock($pdo), new OrderSettings(static fn(string $k): ?string => null)))->create([
        'lines' => $lines, 'customer_name' => 'Rahim Uddin', 'phone' => '01712345678',
        'address_line' => 'House 4, Road 2', 'area' => 'Dhanmondi', 'district' => 'Dhaka',
        'payment_method' => 'cod', 'payment_mode' => 'none',
    ]);
}
function itemCost(PDO $pdo, int $orderId): ?int
{
    $st = $pdo->prepare('SELECT cost_price FROM order_items WHERE order_id = ? ORDER BY id LIMIT 1');
    $st->execute([$orderId]);
    return \App\Catalog\Money::fromDb($st->fetchColumn());
}

$mig = dirname(__DIR__) . '/migrations/1501_add_cost_fields.sql';

// ============================================================ 1. the migration
echo "\n1. The migration\n";
$sql = (string) file_get_contents($mig);
check('one ALTER TABLE per table adds a cost to products, variants and order items', substr_count($sql, 'ALTER TABLE') === 3
    && preg_match('/ALTER TABLE products\s+ADD COLUMN cost_price/', $sql) === 1
    && preg_match('/ALTER TABLE product_variants\s+ADD COLUMN cost_price/', $sql) === 1
    && preg_match('/ALTER TABLE order_items\s+ADD COLUMN cost_price/', $sql) === 1);
check('every cost is a nullable DECIMAL(12,2), so "unknown" is not 0', substr_count($sql, 'cost_price DECIMAL(12,2) NULL DEFAULT NULL') === 3);
$pdo = newDb();
$cols = static fn(string $t): array => array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
check('the three tables carry cost_price after the real files are applied', in_array('cost_price', $cols('products'), true)
    && in_array('cost_price', $cols('product_variants'), true) && in_array('cost_price', $cols('order_items'), true));
$before = $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn();
MysqlToSqlite::apply($pdo, [$mig]);
check('applying it a second time changes nothing', $before === $pdo->query('SELECT group_concat(sql) FROM sqlite_master')->fetchColumn());

// ============================================================ 2. which cost applies
echo "\n2. Which cost applies\n";
check('no cost anywhere stays unknown, not zero', Costs::of(['cost_price' => null]) === null);
check('the product cost applies on its own', Costs::of(['cost_price' => '250.00']) === 25000);
check('a variant cost wins over the product cost', Costs::of(['cost_price' => '250.00'], ['cost_price' => '199.50']) === 19950);
check('a variant without a cost falls back to the product cost', Costs::of(['cost_price' => '250.00'], ['cost_price' => null]) === 25000);

// ============================================================ 3. product cost
echo "\n3. Product cost\n";
$products = new Products($pdo);
$p = $products->create(['name' => 'Cotton Panjabi', 'price' => '1200', 'cost_price' => '700.50'], 1);
check('a new product keeps the cost it was given', ($p['cost_price'] ?? null) === '700.50', (string) ($p['cost_price'] ?? 'missing'));
check('the list shows the cost too', ($products->list([], 1, 10)['items'][0]['cost_price'] ?? null) === '700.50');
$p = $products->update($p['id'], ['cost_price' => '710']);
check('the cost can be changed', ($p['cost_price'] ?? null) === '710.00');
$p = $products->update($p['id'], ['cost_price' => null]);
check('clearing the cost means unknown, not free', $p['cost_price'] === null && Costs::of($products->row($p['id'])) === null);
check('a negative cost is refused', fieldError(static fn() => $products->update($p['id'], ['cost_price' => '-5']), 'cost_price'));
check('a cost that is not an amount is refused', fieldError(static fn() => $products->create(['name' => 'Bad', 'price' => '10', 'cost_price' => 'abc'], 1), 'cost_price'));
check('the price is untouched by the cost', ($products->update($p['id'], ['cost_price' => '50', 'price' => '1300'])['price'] ?? '') === '1300.00');

// ============================================================ 4. variant cost
echo "\n4. Variant cost\n";
$v = $products->create(['name' => 'Tee', 'price' => '500', 'cost_price' => '250'], 1);
$v = (new Variants($pdo))->save($v['id'], [
    'options' => [['name' => 'Size', 'values' => ['S', 'M']]],
    'variants' => [
        ['values' => ['S'], 'cost_price' => '199.50'],
        ['values' => ['M']],
    ],
], 1);
$variants = array_column($v['variants'], null, 'id');
check('a variant keeps its own cost', ($v['variants'][0]['cost_price'] ?? null) === '199.50', json_encode($v['variants'][0] ?? null));
check('a variant with no cost stays unknown even when the product has one', $v['variants'][1]['cost_price'] === null);
$rows = $pdo->query('SELECT id, cost_price FROM product_variants ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
check('both variant rows were saved with their cost (one real value, one NULL)', \App\Catalog\Money::fromDb($rows[0]['cost_price']) === 19950 && $rows[1]['cost_price'] === null, json_encode($rows));
check('a variant cost that is not an amount is a field error', fieldError(static fn() => (new Variants($pdo))->save($v['id'], [
    'options' => [['name' => 'Size', 'values' => ['S', 'M']]],
    'variants' => [['values' => ['S'], 'cost_price' => '-1'], ['values' => ['M']]],
], 1), 'variants.0.cost_price'));

// ============================================================ 5. the order keeps the cost of the day
echo "\n5. The order keeps the cost of the day\n";
$simple = seedProduct($pdo, ['cost' => '250.00']);
$r = order($pdo, [['product_id' => $simple, 'quantity' => 2]]);
check('the order is placed', ($r['ok'] ?? false) === true, json_encode($r['problems'] ?? []));
check('the order line keeps the cost of the moment of sale', itemCost($pdo, (int) $r['order']['id']) === 25000, (string) itemCost($pdo, (int) $r['order']['id']));
check('the cost does not change what the customer pays', ($r['order']['total'] ?? '') === '1000.00', (string) ($r['order']['total'] ?? ''));
$products->update($simple, ['cost_price' => '900']);
check('changing the cost later does not rewrite an old order', itemCost($pdo, (int) $r['order']['id']) === 25000);
$noCost = seedProduct($pdo, ['cost' => null]);
$r = order($pdo, [['product_id' => $noCost, 'quantity' => 1]]);
check('an order of a product with no cost stores an empty cost, not 0', itemCost($pdo, (int) $r['order']['id']) === null);

// A variant's own cost is the one that reaches the order line.
$pid = seedProduct($pdo, ['cost' => '250.00']);
$now = gmdate('Y-m-d H:i:s');
$pdo->prepare('UPDATE products SET has_variants = 1 WHERE id = ?')->execute([$pid]);
$pdo->prepare('INSERT INTO product_variants (product_id, price, cost_price, stock_quantity, is_active, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$pid, '500.00', '199.50', 5, 1, $now, $now]);
$vid = (int) $pdo->lastInsertId();
$pdo->prepare('UPDATE products SET stock_quantity = 0 WHERE id = ?')->execute([$pid]);
$r = order($pdo, [['product_id' => $pid, 'variant_id' => $vid, 'quantity' => 1]]);
check('a variant order is placed', ($r['ok'] ?? false) === true, json_encode($r['problems'] ?? []));
check("a variant's cost is the one kept on the order line", itemCost($pdo, (int) $r['order']['id']) === 19950, (string) itemCost($pdo, (int) $r['order']['id']));

// ============================================================ 6. costs of a whole order
echo "\n6. Extra costs of a whole order\n";
$r = order($pdo, [['product_id' => seedProduct($pdo), 'quantity' => 1]]);
$oid = (int) $r['order']['id'];
$costs = new OrderCosts($pdo);
$c = $costs->add($oid, ['kind' => 'packaging', 'amount' => '35.50', 'label' => 'Box and tape', 'note' => 'One parcel'], 3);
check('an order keeps a packaging cost with who added it', $c['amount'] === '35.50' && $c['kind'] === 'packaging' && $c['created_by'] === 3, json_encode($c));
$costs->add($oid, ['kind' => 'other', 'amount' => 10]);
check('costs of a whole order add up', $costs->total($oid) === 4550, (string) $costs->total($oid));
check('each cost is listed with its amount', count($costs->rows($oid)) === 2 && $costs->rows($oid)[1]['amount'] === '10.00');
check('a cost kind outside the list is refused', fieldError(static fn() => $costs->add($oid, ['kind' => 'ads', 'amount' => 5]), 'kind'));
check('a negative or missing amount is refused', fieldError(static fn() => $costs->add($oid, ['kind' => 'other', 'amount' => '-1']), 'amount')
    && fieldError(static fn() => $costs->add($oid, ['kind' => 'other']), 'amount'));
check('costs belong to their own order', $costs->total((int) order($pdo, [['product_id' => seedProduct($pdo), 'quantity' => 1]])['order']['id']) === 0);
check('removing a cost of another order does nothing', $costs->remove((int) $r['order']['id'] + 999, $c['id']) === false && count($costs->rows($oid)) === 2);
check('a cost can be removed', $costs->remove($oid, $c['id']) === true && count($costs->rows($oid)) === 1 && $costs->total($oid) === 1000);
check('an order that does not exist is refused', (function () use ($costs): bool {
    try { $costs->add(999999, ['kind' => 'other', 'amount' => 1]); } catch (ApiException $e) { return $e->status === 404; }
    return false;
})());

echo "\n" . ($fails === 0 ? 'ALL PASSED' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);

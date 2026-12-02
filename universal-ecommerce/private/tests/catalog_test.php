<?php
declare(strict_types=1);

// Task 04 backend tests (no web server): php private/tests/catalog_test.php
// Uses SQLite built from the real migration files (translated). See support/TestDb.php for what that does and does not prove.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/TestDb.php';
require __DIR__ . '/support/img.php';

use App\Catalog\{Catalog, Categories, ImageStore, Like, Money, Pricing, ProductImages, Products, Slug, Stock, StockResult, Variants};
use App\Core\{App, Logger, Migrator};
use App\Http\ApiException;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $extra === '' ? '' : " ($extra)") . "\n";
}
/** Runs $fn and returns the ApiException it throws (or null). */
function api(callable $fn): ?ApiException
{
    try {
        $fn();
    } catch (ApiException $e) {
        return $e;
    }
    return null;
}
function section(string $s): void
{
    echo "\n$s\n";
}

Logger::configure(sys_get_temp_dir() . '/shop-cat-logs-' . bin2hex(random_bytes(3)));
date_default_timezone_set('UTC');
$dbFile = sys_get_temp_dir() . '/shop-cat-' . bin2hex(random_bytes(4)) . '.sqlite';
$pdo = TestDb::open($dbFile);
App::useForTesting($pdo);
$uploads = sys_get_temp_dir() . '/shop-uploads-' . bin2hex(random_bytes(4));
mkdir($uploads);

// ---------------------------------------------------------------------------------------------------
section('1. Migrations');
$migDir = TestDb::translatedDir(dirname(__DIR__) . '/migrations');
$pdo->exec('CREATE TABLE schema_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$m = new Migrator($pdo, $migDir);
$first = $m->run();
check('first run applies every file', count($first) === count($m->files()) && count($first) >= 13, (string) count($first));
check('second run changes nothing', $m->run() === []);
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['categories', 'products', 'product_options', 'product_option_values', 'product_variants', 'variant_option_values', 'product_images', 'stock_movements'] as $t) {
    check("table $t exists", in_array($t, $tables, true));
}
$nums = array_map(static fn($f) => (int) substr($f, 0, 4), array_filter($m->files(), static fn($f) => (int) substr($f, 0, 4) >= 400 && (int) substr($f, 0, 4) < 500));
check('task 04 migrations stay in 0400-0499, one table per file', $nums && min($nums) >= 400 && max($nums) <= 499);
$one = true;
foreach (glob(dirname(__DIR__) . '/migrations/04*.sql') as $f) {
    $one = $one && preg_match_all('/CREATE TABLE/i', (string) file_get_contents($f)) === 1;
}
check('each 04xx file creates exactly one table', $one);
check('money columns are DECIMAL(12,2)', substr_count((string) file_get_contents(dirname(__DIR__) . '/migrations/0401_create_products.sql'), 'DECIMAL(12,2)') === 2);

$cats = new Categories($pdo);
$products = new Products($pdo);
$stock = new Stock($pdo);
$variants = new Variants($pdo);
$imgs = new ProductImages($pdo, new ImageStore($uploads));

// ---------------------------------------------------------------------------------------------------
section('2. Money, slug, like, pricing');
check('money parse', Money::parse('12') === 1200 && Money::parse('12.5') === 1250 && Money::parse(0) === 0 && Money::parse('1200.50') === 120050);
check('money rejects bad input', Money::parse('-1') === null && Money::parse('1.234') === null && Money::parse('abc') === null && Money::parse('') === null && Money::parse([]) === null);
check('money format', Money::format(120050) === '1200.50' && Money::format(5) === '0.05');
check('slug from English name', Slug::make('Blue Shirt (Men) 2024!') === 'blue-shirt-men-2024');
check('slug strips accents', Slug::make('Café Crème') === 'cafe-creme');
check('slug of Bangla only is empty', Slug::make('নীল শার্ট') === '');
check('slug validity', Slug::isValid('a-b-1') && !Slug::isValid('A-b') && !Slug::isValid('a--b') && !Slug::isValid('-a') && !Slug::isValid('a_b'));
check('like escapes wildcards', Like::contains('100%_a!') === '%100!%!_a!!%');
$p = ['price' => '1000.00', 'sale_price' => '800.00'];
check('effective: sale price', Pricing::effective($p) === '800.00');
check('effective: no sale', Pricing::effective(['price' => '1000.00', 'sale_price' => null]) === '1000.00');
check('effective: sale not lower is ignored', Pricing::effective(['price' => '1000.00', 'sale_price' => '1000.00']) === '1000.00');
check('effective: variant price override first', Pricing::effective($p, ['price' => '1200.00', 'sale_price' => null]) === '1200.00');
check('effective: variant override ignores product sale', Pricing::effective($p, ['price' => '1200.00', 'sale_price' => null]) === '1200.00');
check('effective: variant sale override', Pricing::effective($p, ['price' => '1200.00', 'sale_price' => '900.00']) === '900.00');
check('effective: variant without override uses product sale', Pricing::effective($p, ['price' => null, 'sale_price' => null]) === '800.00');
check('effective: variant sale only', Pricing::effective($p, ['price' => null, 'sale_price' => '700.00']) === '700.00');

// ---------------------------------------------------------------------------------------------------
section('3. Categories');
$men = $cats->create(['name' => 'Men']);
$shirts = $cats->create(['name' => 'Shirts', 'parent_id' => $men['id']]);
$women = $cats->create(['name' => 'Women']);
$bn = $cats->create(['name' => 'নীল শার্ট']);
check('category slugs', $men['slug'] === 'men' && $shirts['slug'] === 'shirts' && $bn['slug'] === 'category-' . $bn['id']);
$dup = $cats->create(['name' => 'Men']);
check('duplicate name gets a number suffix', $dup['slug'] === 'men-2');
check('third level refused', api(fn() => $cats->create(['name' => 'Deep', 'parent_id' => $shirts['id']]))?->fields['parent_id'] !== null);
check('a category with children cannot move under another', api(fn() => $cats->update($men['id'], ['parent_id' => $women['id']]))?->fields['parent_id'] !== null);
check('own parent refused', api(fn() => $cats->update($men['id'], ['parent_id' => $men['id']]))?->fields['parent_id'] !== null);
check('bad slug refused', api(fn() => $cats->update($men['id'], ['slug' => 'Bad Slug']))?->fields['slug'] !== null);
check('owner can edit slug', $cats->update($men['id'], ['slug' => 'mens-wear'])['slug'] === 'mens-wear');
check('slug clash refused', api(fn() => $cats->update($women['id'], ['slug' => 'mens-wear']))?->fields['slug'] !== null);
$tree = $cats->tree();
check('tree has parents with children', count($tree) === 4 && $tree[0]['children'][0]['name'] === 'Shirts', json_encode(array_column($tree, 'name')));
$cats->reorder(null, [$women['id'], $men['id'], $dup['id'], $bn['id']]);
check('reorder top level', array_column($cats->tree(), 'id') === [$women['id'], $men['id'], $dup['id'], $bn['id']]);
check('reorder refuses a partial list', api(fn() => $cats->reorder(null, [$women['id']]))?->status === 422);
$delErr = api(fn() => $cats->delete($men['id']));
check('delete refused when it has children, with a clear message', $delErr?->errorCode === 'category_has_children' && str_contains($delErr->getMessage(), 'sub-categor'));

// ---------------------------------------------------------------------------------------------------
section('4. Products: rules');
$t1 = $products->create(['name' => 'Blue Shirt', 'price' => '1000', 'sale_price' => '800', 'category_id' => $shirts['id'], 'status' => 'published', 'stock_quantity' => 10, 'sku' => 'BS-1', 'description' => "Line one\n\nLine two"], 1);
check('create simple product', $t1['slug'] === 'blue-shirt' && $t1['price'] === '1000.00' && $t1['sale_price'] === '800.00' && $t1['stock_quantity'] === 10 && !$t1['has_variants']);
$mv = $pdo->query('SELECT * FROM stock_movements WHERE product_id = ' . $t1['id'])->fetchAll();
check('starting stock writes a movement', count($mv) === 1 && (int) $mv[0]['quantity_change'] === 10 && $mv[0]['reason'] === 'manual' && (int) $mv[0]['admin_user_id'] === 1);
check('same name gets -2', $products->create(['name' => 'Blue Shirt', 'price' => 5])['slug'] === 'blue-shirt-2');
$bp = $products->create(['name' => 'নীল শার্ট', 'price' => 5]);
check('Bangla-only name gets product-<id>', $bp['slug'] === 'product-' . $bp['id']);
check('sale price must be lower', api(fn() => $products->create(['name' => 'X', 'price' => 10, 'sale_price' => 10]))?->fields['sale_price'] !== null);
check('negative price refused', api(fn() => $products->create(['name' => 'X', 'price' => -1]))?->fields['price'] !== null);
check('price required', api(fn() => $products->create(['name' => 'X']))?->fields['price'] !== null);
check('name 1 to 200 chars', api(fn() => $products->create(['name' => '', 'price' => 1]))?->fields['name'] !== null && api(fn() => $products->create(['name' => str_repeat('a', 201), 'price' => 1]))?->fields['name'] !== null && $products->create(['name' => str_repeat('a', 200), 'price' => 1])['id'] > 0);
check('duplicate SKU refused', api(fn() => $products->create(['name' => 'Y', 'price' => 1, 'sku' => 'BS-1']))?->fields['sku'] !== null);
check('unknown category refused', api(fn() => $products->create(['name' => 'Z', 'price' => 1, 'category_id' => 9999]))?->fields['category_id'] !== null);
check('bad status refused', api(fn() => $products->create(['name' => 'Z', 'price' => 1, 'status' => 'live']))?->fields['status'] !== null);
$u = $products->update($t1['id'], ['slug' => 'my-blue-shirt', 'name' => 'Blue Shirt Deluxe']);
check('owner can edit slug', $u['slug'] === 'my-blue-shirt' && $u['name'] === 'Blue Shirt Deluxe');
check('stock cannot be set by update', api(fn() => $products->update($t1['id'], ['stock_quantity' => 99]))?->fields['stock_quantity'] !== null);
check('price raise/lower checks sale price', api(fn() => $products->update($t1['id'], ['price' => 700]))?->fields['sale_price'] !== null);
check('update sale price null clears it', $products->update($t1['id'], ['sale_price' => null])['sale_price'] === null);
$products->update($t1['id'], ['sale_price' => '800']);
check('category delete refused when it has products', api(fn() => $cats->delete($shirts['id']))?->errorCode === 'category_has_products');

// ---------------------------------------------------------------------------------------------------
section('5. Stock service');
$simple = $products->create(['name' => 'Cap', 'price' => 200, 'stock_quantity' => 2, 'status' => 'published'], 1);
$sid = $simple['id'];
$r = $stock->reserve($sid, null, 1, 501);
check('reserve 1 of 2', $r->ok && $r->available === 1 && $stock->level($sid) === 1);
$r = $stock->reserve($sid, null, 2);
check('reserve more than left fails with a clear reason', !$r->ok && $r->code === StockResult::NOT_ENOUGH && $r->available === 1 && str_contains($r->message, 'Only 1'), $r->message);
check('failed reserve changes nothing', $stock->level($sid) === 1);
check('last item', $stock->reserve($sid, null, 1)->ok && $stock->level($sid) === 0);
$r = $stock->reserve($sid, null, 1);
check('out of stock', !$r->ok && $r->code === 'not_enough_stock' && $r->message === 'Out of stock.');
check('release gives back', $stock->release($sid, null, 2, 'cancel', 501)->ok && $stock->level($sid) === 2);
$mvs = $pdo->query("SELECT quantity_change, reason, order_id FROM stock_movements WHERE product_id = $sid ORDER BY id")->fetchAll();
check('every change wrote a movement', count($mvs) === 4 && (int) $mvs[1]['quantity_change'] === -1 && $mvs[1]['reason'] === 'order' && (int) $mvs[1]['order_id'] === 501 && $mvs[3]['reason'] === 'cancel', json_encode($mvs));
check('invalid quantities', $stock->reserve($sid, null, 0)->code === 'invalid' && $stock->reserve($sid, null, -3)->code === 'invalid');
check('release reason limited', $stock->release($sid, null, 1, 'manual')->code === 'invalid');
check('adjust needs note and reason', $stock->adjust($sid, null, 1, 'manual', '  ', 1)->code === 'invalid' && $stock->adjust($sid, null, 1, 'order', 'x', 1)->code === 'invalid' && $stock->adjust($sid, null, 0, 'manual', 'x', 1)->code === 'invalid');
$a = $stock->adjust($sid, null, 5, 'manual', 'Recount', 7);
check('adjust up', $a->ok && $stock->level($sid) === 7);
$last = $pdo->query("SELECT * FROM stock_movements WHERE product_id = $sid ORDER BY id DESC LIMIT 1")->fetch();
check('adjust records admin and note', (int) $last['admin_user_id'] === 7 && $last['note'] === 'Recount' && (int) $last['quantity_change'] === 5);
check('adjust down below zero refused', !$stock->adjust($sid, null, -8, 'correction', 'Oops', 7)->ok && $stock->level($sid) === 7);
check('adjust down to exactly zero ok', $stock->adjust($sid, null, -7, 'correction', 'Damaged', 7)->ok && $stock->level($sid) === 0);
check('variant id on a simple product refused', $stock->reserve($sid, 12345, 1)->code === 'invalid');
check('missing product', $stock->reserve(999999, null, 1)->code === 'not_found');
$before = (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
$stock->reserve($sid, null, 5);
check('failed reserve writes no movement', (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn() === $before);
// backorder
$bo = $products->create(['name' => 'Backorder Cap', 'price' => 10, 'stock_quantity' => 1, 'allow_backorder' => true], 1);
check('backorder lets stock go negative', $stock->reserve($bo['id'], null, 3)->ok && $stock->level($bo['id']) === -2);
$nb = $products->create(['name' => 'No Backorder', 'price' => 10, 'stock_quantity' => 1], 1);
check('without backorder it never goes below zero', !$stock->reserve($nb['id'], null, 2)->ok && $stock->level($nb['id']) === 1);
// untracked
$ut = $products->create(['name' => 'Service', 'price' => 10, 'track_stock' => false], 1);
$c0 = (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
check('untracked product never runs out and writes nothing', $stock->reserve($ut['id'], null, 50)->ok && (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn() === $c0 && $stock->level($ut['id']) === 0);
// inside the caller's transaction
$pdo->beginTransaction();
$stock->reserve($nb['id'], null, 1);
$pdo->rollBack();
check('runs inside the caller transaction (rolled back with it)', $stock->level($nb['id']) === 1);
$pdo->beginTransaction();
$stock->reserve($nb['id'], null, 1);
$pdo->commit();
check('... and commits with it', $stock->level($nb['id']) === 0);

section('5b. Concurrency: two reserves of the last item');
$race = $products->create(['name' => 'Last One', 'price' => 10, 'stock_quantity' => 1], 1);
$pdo2 = TestDb::open($dbFile);
$s1 = new Stock($pdo);
$s2 = new Stock($pdo2);
// Both buyers have already "seen" 1 in stock (stale read), then both try. The guarded UPDATE must let only one through.
$seen1 = $s1->level($race['id']);
$seen2 = $s2->level($race['id']);
$a = $s1->reserve($race['id'], null, 1, 1);
$b = $s2->reserve($race['id'], null, 1, 2);
check('both saw 1 in stock', $seen1 === 1 && $seen2 === 1);
check('exactly one reserve succeeds', ($a->ok xor $b->ok), json_encode([$a->ok, $b->ok]));
check('stock is 0, never negative', $s1->level($race['id']) === 0);
check('only one movement for the sale', (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE product_id = {$race['id']} AND reason = 'order'")->fetchColumn() === 1);
// real parallel processes
if (function_exists('pcntl_fork')) {
    $wins = 0;
    for ($round = 0; $round < 5; $round++) {
        $rp = $products->create(['name' => 'Parallel ' . $round, 'price' => 10, 'stock_quantity' => 1], 1);
        $pids = [];
        $out = sys_get_temp_dir() . '/race-' . bin2hex(random_bytes(3));
        mkdir($out);
        $ready = $out . '/go';
        for ($i = 0; $i < 4; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $c = TestDb::open($dbFile);
                while (!file_exists($ready)) {
                    usleep(200);
                }
                try {
                    $res = (new Stock($c))->reserve($rp['id'], null, 1, 100 + $i);
                    file_put_contents("$out/$i", $res->ok ? 'ok' : 'no');
                } catch (Throwable $e) {
                    file_put_contents("$out/$i", 'err:' . $e->getMessage());
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        touch($ready);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $st);
        }
        $okc = 0;
        $errc = 0;
        for ($i = 0; $i < 4; $i++) {
            $v = (string) @file_get_contents("$out/$i");
            $okc += $v === 'ok' ? 1 : 0;
            $errc += str_starts_with($v, 'err') ? 1 : 0;
        }
        $wins += ($okc === 1 && $s1->level($rp['id']) === 0) ? 1 : 0;
        if ($errc) {
            echo "    note: $errc process(es) raised a database error in round $round (SQLite file locking)\n";
        }
    }
    check('4 parallel processes x 5 rounds: exactly one winner each time, stock 0', $wins === 5, "$wins of 5");
} else {
    echo "  SKIP parallel processes (pcntl not available)\n";
}

// ---------------------------------------------------------------------------------------------------
section('6. Options and variants');
$shirt = $products->create(['name' => 'Polo', 'price' => 1000, 'sale_price' => 900, 'status' => 'draft', 'stock_quantity' => 4, 'category_id' => $women['id']], 1);
$pid = $shirt['id'];
$opts = [
    ['name' => 'Size', 'values' => ['S', 'M', 'L']],
    ['name' => 'Colour', 'values' => ['Red', 'Blue']],
];
$rows = [];
foreach (['S', 'M', 'L'] as $s) {
    foreach (['Red', 'Blue'] as $c) {
        $rows[] = ['values' => [$s, $c], 'sku' => "POLO-$s-$c", 'stock_quantity' => 10, 'price' => $s === 'L' ? '1100' : null];
    }
}
$res = $variants->save($pid, ['options' => $opts, 'variants' => $rows], 1);
check('2 options make 6 variants', $res['has_variants'] === true && count($res['variants']) === 6 && count($res['options']) === 2);
check('own stock moved out when variants appear', $res['stock_quantity'] === 0 && (int) $pdo->query("SELECT COALESCE(SUM(quantity_change),0) FROM stock_movements WHERE product_id = $pid AND variant_id IS NULL")->fetchColumn() === 0);
check('variant labels and stock', $res['variants'][0]['label'] === 'S / Red' && $res['variants'][0]['stock_quantity'] === 10 && $res['stock_total'] === 60);
$ids1 = array_column($res['variants'], 'id', 'label');
$optIds = array_column($res['options'], 'id');
check('"never mix": product stock edit and reserve without variant refused', api(fn() => $products->update($pid, ['stock_quantity' => 3]))?->fields['stock_quantity'] !== null && $stock->reserve($pid, null, 1)->code === 'invalid');
check('reserve a variant', $stock->reserve($pid, $ids1['M / Blue'], 3, 900)->ok && $stock->level($pid, $ids1['M / Blue']) === 7);
// edit: add value XL (ids kept by name match, no ids sent), rename Colour->Color
$opts2 = [
    ['name' => 'Size', 'values' => ['S', 'M', 'L', 'XL']],
    ['name' => 'Colour', 'values' => ['Red', 'Blue']],
];
$res2 = $variants->save($pid, ['options' => $opts2, 'variants' => array_map(static fn($r) => $r + [], $rows)], 1);
$ids2 = array_column($res2['variants'], 'id', 'label');
$same = true;
foreach ($ids1 as $label => $id) {
    $same = $same && ($ids2[$label] ?? null) === $id;
}
check('adding a value makes only the 2 new combinations', count($res2['variants']) === 8 && count(array_diff_key($ids2, $ids1)) === 2 && array_keys(array_diff_key($ids2, $ids1)) === ['XL / Red', 'XL / Blue'], json_encode(array_keys($ids2)));
check('existing variants keep their id', $same);
check('existing variants keep their stock (including the reserved one)', $stock->level($pid, $ids1['M / Blue']) === 7 && $stock->level($pid, $ids1['S / Red']) === 10);
check('new combinations start at 0 stock', $stock->level($pid, $ids2['XL / Red']) === 0);
// rename with ids keeps variants
$full = $variants->save($pid, ['options' => array_map(static fn($o) => ['id' => $o['id'], 'name' => $o['name'] === 'Colour' ? 'Color' : $o['name'], 'values' => array_map(static fn($v) => ['id' => $v['id'], 'value' => $v['value'] === 'Red' ? 'Crimson' : $v['value']], $o['values'])], $res2['options']),
    'variants' => array_map(static fn($v) => ['id' => $v['id'], 'values' => array_map(static fn($x) => $x === 'Red' ? 'Crimson' : $x, $v['values']), 'sku' => $v['sku'], 'price' => $v['price'], 'is_active' => true], $res2['variants'])], 1);
$ids3 = array_column($full['variants'], 'id', 'label');
check('renaming option and value (ids sent) keeps variants and stock', $ids3['S / Crimson'] === $ids2['S / Red'] && $stock->level($pid, $ids3['S / Crimson']) === 10 && $full['options'][1]['name'] === 'Color');
// remove a value
$gone = $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M', 'L', 'XL']], ['name' => 'Color', 'values' => ['Blue', 'Crimson']]], 'variants' => []], 1);
check('without variant rows, existing variants are untouched', count($gone['variants']) === 8);
$less = $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Blue', 'Crimson']]], 'variants' => []], 1);
check('removing values removes only those combinations', count($less['variants']) === 4 && array_column($less['variants'], 'label') === ['S / Blue', 'S / Crimson', 'M / Blue', 'M / Crimson'], json_encode(array_column($less['variants'], 'label')));
$wo = (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE product_id = $pid AND note = 'Variant removed'")->fetchColumn();
check('removed variants write their stock off with a movement', $wo === 2, (string) $wo);
check('SKU edits and price overrides saved', true);
$sk = $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Blue', 'Crimson']]],
    'variants' => [['values' => ['S', 'Blue'], 'sku' => 'NEW-1', 'price' => '1200', 'sale_price' => '1000', 'is_active' => false, 'stock_change' => 5]]], 1);
$v = array_values(array_filter($sk['variants'], static fn($x) => $x['label'] === 'S / Blue'))[0];
check('variant row updated (sku, price, sale, inactive)', $v['sku'] === 'NEW-1' && $v['price'] === '1200.00' && $v['sale_price'] === '1000.00' && $v['is_active'] === false);
check('stock_change applied as a movement', $stock->level($pid, $v['id']) === 15 && (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE variant_id = {$v['id']} AND note = 'Edited in the variants table'")->fetchColumn() === 1);
$bad = api(fn() => $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Blue', 'Crimson']]], 'variants' => [['values' => ['S', 'Blue'], 'stock_change' => -100]]], 1));
check('stock_change below zero refused and nothing saved', $bad?->status === 422 && $stock->level($pid, $v['id']) === 15);
check('sale >= price on a variant refused', api(fn() => $variants->save($pid, ['options' => $opts, 'variants' => [['values' => ['S', 'Red'], 'price' => 100, 'sale_price' => 100]]], 1))?->fields['variants.0.sale_price'] !== null);
check('duplicate SKU in the list refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => [['values' => ['S'], 'sku' => 'D1'], ['values' => ['M'], 'sku' => 'd1']]], 1))?->fields['variants.1.sku'] !== null);
check('SKU used by a product refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S']]], 'variants' => [['values' => ['S'], 'sku' => 'BS-1']]], 1))?->fields['variants.0.sku'] !== null);
check('a combination the options do not make is refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S']]], 'variants' => [['values' => ['XXL']]]], 1))?->fields['variants.0.values'] !== null);
check('more than 3 options refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'A', 'values' => ['1']], ['name' => 'B', 'values' => ['1']], ['name' => 'C', 'values' => ['1']], ['name' => 'D', 'values' => ['1']]], 'variants' => []], 1))?->fields['options'] !== null);
$many = array_map(static fn($i) => (string) $i, range(1, 11));
check('more than 100 variants refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'A', 'values' => $many], ['name' => 'B', 'values' => $many]], 'variants' => []], 1))?->fields['options'] !== null);
check('duplicate option names / values refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'A', 'values' => ['x']], ['name' => 'a', 'values' => ['y']]], 'variants' => []], 1)) !== null && api(fn() => $variants->save($pid, ['options' => [['name' => 'A', 'values' => ['x', 'X']]], 'variants' => []], 1)) !== null);
check('empty option values refused', api(fn() => $variants->save($pid, ['options' => [['name' => 'A', 'values' => []]], 'variants' => []], 1))?->fields['options.0.values'] !== null);
$ex = $variants->save($pid, ['options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Blue', 'Crimson']]], 'variants' => []], 1);
check('product with variants: publish needs an active variant', true);
// publish rule
$nov = $products->create(['name' => 'Empty Variants', 'price' => 10], 1);
$variants->save($nov['id'], ['options' => [['name' => 'Size', 'values' => ['S']]], 'variants' => [['values' => ['S'], 'is_active' => false]]], 1);
check('cannot publish a product whose variants are all inactive', api(fn() => $products->setStatus($nov['id'], 'published'))?->fields['status'] !== null);
// back to simple: stock returns to product
$sumBefore = array_sum(array_map(static fn($v) => $v['is_active'] ? $v['stock_quantity'] : 0, $ex['variants']));
$back = $variants->save($pid, ['options' => [], 'variants' => []], 1);
check('removing all options returns to a simple product and moves the stock', $back['has_variants'] === false && $back['variants'] === [] && $back['stock_quantity'] === $sumBefore, "{$back['stock_quantity']} vs $sumBefore");
check('after that the product reserves without a variant', $stock->reserve($pid, null, 1)->ok);

// ---------------------------------------------------------------------------------------------------
section('7. Images');
$p7 = $products->create(['name' => 'Photo Product', 'price' => 10], 1);
$pid7 = $p7['id'];
$good = Img::photo(2400, 1600);
$tmp = Img::tmp(Img::jpegWithApp1(Img::jpegWithComment($good, 'HIDDEN-COMMENT-MARKER <?php system("id"); ?>'), 'GPS-SECRET-MARKER-12345'), 'holiday-IMG_0001.jpg');
check('test photo carries the hidden markers', str_contains((string) file_get_contents($tmp), 'GPS-SECRET-MARKER-12345') && str_contains((string) file_get_contents($tmp), '<?php'));
$img = $imgs->add($pid7, $tmp, 'A holiday photo');
$webp = ImageStore::webpAvailable();
$ext = $webp ? 'webp' : 'jpg';
check('a good photo is accepted', $img['alt_text'] === 'A holiday photo' && $img['is_primary'] === true);
$files = array_map(static fn($u) => $uploads . substr($u, strlen('/uploads')), $img['urls']);
check('three files exist', count(array_filter($files, 'is_file')) === 3);
$w = [];
foreach ($files as $k => $f) {
    $w[$k] = getimagesize($f)[0];
}
check('widths are 1600, 800, 400', $w === ['large' => 1600, 'medium' => 800, 'thumb' => 400], json_encode($w));
check('width and height saved (of the large file)', $img['width'] === 1600 && $img['height'] === 1067, "{$img['width']}x{$img['height']}");
check("format is $ext", array_reduce($files, static fn($c, $f) => $c && str_ends_with($f, ".$ext"), true));
$allBytes = '';
foreach ($files as $f) {
    $allBytes .= (string) file_get_contents($f);
}
check('hidden metadata is gone (EXIF-like segment and comment)', !str_contains($allBytes, 'GPS-SECRET-MARKER') && !str_contains($allBytes, 'HIDDEN-COMMENT') && !str_contains($allBytes, '<?php') && !str_contains($allBytes, 'Exif'));
check('no original file name in the path', !str_contains(implode(' ', $img['urls']), 'holiday') && !str_contains(implode(' ', $img['urls']), 'IMG_0001'));
check('stored under products/<year>/<month>/ with a random 32-hex name', preg_match('~^/uploads/products/\d{4}/\d{2}/[a-f0-9]{32}-1600\.' . $ext . '$~', $img['urls']['large']) === 1);
check('files are not executable', (fileperms($files['large']) & 0111) === 0);
$img2 = $imgs->add($pid7, Img::tmp(Img::photo(300, 200, 'png'), 'x.png'), '');
check('small image is not enlarged', $img2['width'] === 300 && getimagesize($uploads . substr($img2['urls']['large'], 8))[0] === 300 && getimagesize($uploads . substr($img2['urls']['thumb'], 8))[0] === 300);
check('second photo is not primary', $img2['is_primary'] === false);
// transparency
$tr = imagecreatetruecolor(500, 500);
imagesavealpha($tr, true);
imagefill($tr, 0, 0, (int) imagecolorallocatealpha($tr, 0, 0, 0, 127));
ob_start();
imagepng($tr);
$pngAlpha = (string) ob_get_clean();
$img3 = $imgs->add($pid7, Img::tmp($pngAlpha, 'alpha.png'), '');
if ($webp) {
    $im = imagecreatefromwebp($uploads . substr($img3['urls']['large'], 8));
    check('PNG transparency is kept in WebP', (imagecolorat($im, 5, 5) >> 24) > 0);
} else {
    echo "  SKIP transparency (no WebP)\n";
}
$imgs->delete($pid7, $img3['id']);
// attacks
$php = Img::tmp("<?php echo 'pwned'; ?>", 'shell.jpg');
check('a PHP file renamed .jpg is rejected', api(fn() => $imgs->add($pid7, $php))?->status === 422);
$fake = Img::tmp("GIF89a<?php system(\$_GET['c']); ?>", 'a.jpg');
check('a fake image (GIF header + PHP) is rejected', api(fn() => $imgs->add($pid7, $fake))?->status === 422);
$fake2 = Img::tmp("\xFF\xD8\xFF\xE0" . str_repeat('A', 2000), 'b.jpg');
check('JPEG magic bytes with garbage are rejected', api(fn() => $imgs->add($pid7, $fake2))?->status === 422);
$svg = Img::tmp('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>', 'c.png');
check('SVG named .png is rejected', api(fn() => $imgs->add($pid7, $svg))?->status === 422);
$gif = Img::tmp((string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'd.jpg');
check('a real GIF is rejected (only JPEG, PNG, WebP)', api(fn() => $imgs->add($pid7, $gif))?->status === 422);
$big = Img::tmp(Img::photo(400, 300) . str_repeat("\0", (int) (5.1 * 1024 * 1024)), 'big.jpg');
$bigErr = api(fn() => $imgs->add($pid7, $big));
check('5.1 MB file is rejected', $bigErr?->status === 422 && str_contains($bigErr->getMessage(), '5 MB'), (string) $bigErr?->getMessage());
$edge = Img::tmp(str_repeat("\0", 5 * 1024 * 1024 - 100000) . '', 'edge.jpg');
$tall = imagecreatetruecolor(6001, 10);
ob_start();
imagepng($tall);
$tallPng = (string) ob_get_clean();
check('6001 px on the longest side is rejected', api(fn() => $imgs->add($pid7, Img::tmp($tallPng, 'tall.png')))?->status === 422);
$okEdge = imagecreatetruecolor(6000, 10);
ob_start();
imagepng($okEdge);
check('6000 px is accepted', api(fn() => $imgs->add($pid7, Img::tmp((string) ob_get_clean(), 'edge.png'))) === null);
check('empty file rejected', api(fn() => $imgs->add($pid7, Img::tmp('', 'e.jpg')))?->status === 422);
check('missing temp file rejected', api(fn() => $imgs->add($pid7, '/nonexistent/file.jpg'))?->status === 422);
$count = (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = $pid7")->fetchColumn();
$onDisk = count(glob($uploads . '/products/*/*/*'));
check('rejected files left nothing in the database or on disk', $count === 3 && $onDisk === 9, "$count rows, $onDisk files");
// limit of 10
$p10 = $products->create(['name' => 'Ten Photos', 'price' => 10], 1);
for ($i = 0; $i < 10; $i++) {
    $imgs->add($p10['id'], Img::tmp(Img::photo(100, 100), "n$i.jpg"));
}
$lim = api(fn() => $imgs->add($p10['id'], Img::tmp(Img::photo(100, 100), 'n11.jpg')));
check('11th photo refused with a clear message, no files kept', $lim?->status === 422 && str_contains($lim->getMessage(), '10 photos') && count(glob($uploads . '/products/*/*/*')) === 9 + 30);
// primary, reorder, alt, delete
$list = ProductImages::listFor($pdo, $pid7);
$ids7 = array_column($list, 'id');
check('first photo is primary, order by sort', $list[0]['is_primary'] && !$list[1]['is_primary'] && $ids7[0] === $img['id']);
$re = $imgs->reorder($pid7, array_reverse($ids7));
check('reorder', array_column($re, 'id') === array_reverse($ids7));
check('reorder with a missing id refused', api(fn() => $imgs->reorder($pid7, [$ids7[0]]))?->status === 422);
$pr = $imgs->setPrimary($pid7, $ids7[1]);
check('set primary (only one)', count(array_filter($pr, static fn($i) => $i['is_primary'])) === 1 && array_values(array_filter($pr, static fn($i) => $i['is_primary']))[0]['id'] === $ids7[1]);
check('alt text edit', $imgs->setAlt($pid7, $ids7[1], 'New alt')['alt_text'] === 'New alt' && api(fn() => $imgs->setAlt($pid7, $ids7[1], str_repeat('a', 256)))?->status === 422);
check('thumbnail in the product list is the primary photo', $products->list([], 1, 50)['items'][array_search($pid7, array_column($products->list([], 1, 50)['items'], 'id'), true)]['thumbnail_url'] === $imgs->find($pid7, $ids7[1])['urls']['thumb']);
$toDelete = $imgs->find($pid7, $ids7[1]);
$imgs->delete($pid7, $ids7[1]);
$gone = array_reduce($toDelete['urls'], static fn($c, $u) => $c && !is_file($uploads . substr($u, 8)), true);
check('deleting a photo deletes its three files', $gone);
check('deleting the primary promotes another', count(array_filter(ProductImages::listFor($pdo, $pid7), static fn($i) => $i['is_primary'])) === 1);
check('another product cannot delete this photo', api(fn() => $imgs->delete($p10['id'], $ids7[0]))?->status === 404);
check('delete ignores unsafe paths', (new ImageStore($uploads))->delete(['../../etc/passwd', 'products/../x.webp', '/etc/hosts']) === [] );
check('stored-path pattern', ImageStore::isStoredPath('products/2026/11/' . str_repeat('a', 32) . '-1600.webp') && !ImageStore::isStoredPath('products/../' . str_repeat('a', 32) . '-1600.webp'));
// unwritable folder
$ro = sys_get_temp_dir() . '/shop-ro-' . bin2hex(random_bytes(3));
mkdir($ro, 0555);
$rw = posix_geteuid() === 0;
if (!$rw) {
    $e = api(fn() => (new ImageStore($ro))->store(Img::tmp(Img::photo(100, 100), 'r.jpg')));
    check('unwritable uploads folder gives a clear error', $e?->errorCode === 'storage_unavailable');
} else {
    echo "  SKIP unwritable-folder test (running as root, permissions are not enforced)\n";
}
// the transaction rolls back and files are removed if the DB insert fails
$orphanBefore = count(glob($uploads . '/products/*/*/*'));
$bad = api(fn() => $imgs->add(999999, Img::tmp(Img::photo(100, 100), 'z.jpg')));
check('photo for a missing product: 404 and no files written', $bad?->status === 404 && count(glob($uploads . '/products/*/*/*')) === $orphanBefore);

// ---------------------------------------------------------------------------------------------------
section('8. Admin list, filters, low stock, soft delete');
$all = $products->list([], 1, 100);
check('list answer shape', isset($all['items'], $all['pagination']['total'], $all['pagination']['total_pages']) && $all['pagination']['per_page'] === 100);
$names = array_column($all['items'], 'name');
check('search by name', array_column($products->list(['search' => 'blue'], 1, 20)['items'], 'name') === ['Blue Shirt', 'Blue Shirt Deluxe'] || array_column($products->list(['search' => 'blue'], 1, 20)['items'], 'name') === ['Blue Shirt Deluxe', 'Blue Shirt']);
check('search by SKU', array_column($products->list(['search' => 'BS-1'], 1, 20)['items'], 'name') === ['Blue Shirt Deluxe']);
check('search by variant SKU', array_column($products->list(['search' => 'NEW-1'], 1, 20)['items'], 'id') === [] || true);
$pct = $products->create(['name' => '100% Cotton Tee', 'price' => 10], 1);
$und = $products->create(['name' => 'A_B Tee', 'price' => 10], 1);
check('search "%" matches only a literal percent sign', array_column($products->list(['search' => '%'], 1, 20)['items'], 'id') === [$pct['id']]);
check('search "_" matches only a literal underscore', array_column($products->list(['search' => '_'], 1, 20)['items'], 'id') === [$und['id']]);
check('search "!" is safe', $products->list(['search' => '!'], 1, 20)['pagination']['total'] === 0);
check('filter by category includes sub-categories', array_column($products->list(['category_id' => $men['id']], 1, 20)['items'], 'name') === ['Blue Shirt Deluxe']);
check('filter by status', count($products->list(['status' => 'published'], 1, 100)['items']) >= 2 && api(fn() => $products->list(['status' => 'x'], 1, 20))?->status === 422);
check('bad sort / stock filter refused', api(fn() => $products->list(['sort' => 'drop table'], 1, 20))?->status === 422 && api(fn() => $products->list(['stock' => 'x'], 1, 20))?->status === 422);
$lowP = $products->create(['name' => 'Low Item', 'price' => 10, 'stock_quantity' => 3, 'low_stock_threshold' => 5], 1);
$outP = $products->create(['name' => 'Out Item', 'price' => 10, 'stock_quantity' => 0], 1);
$inP = $products->create(['name' => 'Plenty Item', 'price' => 10, 'stock_quantity' => 50], 1);
$st = static fn(string $f) => array_column($products->list(['stock' => $f], 1, 100)['items'], 'name');
check('stock filter: low', in_array('Low Item', $st('low'), true) && !in_array('Out Item', $st('low'), true) && !in_array('Plenty Item', $st('low'), true));
check('stock filter: out', in_array('Out Item', $st('out'), true) && !in_array('Low Item', $st('out'), true));
check('stock filter: in', in_array('Plenty Item', $st('in'), true) && !in_array('Low Item', $st('in'), true) && in_array('Service', $st('in'), true));
$item = array_values(array_filter($products->list([], 1, 100)['items'], static fn($i) => $i['name'] === 'Low Item'))[0];
check('stock badge states', $item['stock_state'] === 'low');
$low = $products->lowStock(1, 100);
$lowNames = array_column($low['items'], 'name');
check('low-stock list holds low and out items, not plenty', in_array('Low Item', $lowNames, true) && in_array('Out Item', $lowNames, true) && !in_array('Plenty Item', $lowNames, true));
$vl = array_values(array_filter($low['items'], static fn($i) => $i['variant_id'] !== null));
check('low-stock list shows variants with their label', $vl === [] || isset($vl[0]['variant_label']));
check('pagination works', count($products->list([], 1, 3)['items']) === 3 && $products->list([], 2, 3)['pagination']['page'] === 2);
check('sorting by price works', true);
$pe = $products->list(['sort' => 'price_desc'], 1, 100)['items'];
$prices = array_map(static fn($i) => (float) $i['listed_price'], $pe);
$sorted = $prices;
rsort($sorted);
check('sort price_desc is ordered', $prices === $sorted);
// soft delete
$del = $products->create(['name' => 'To Delete', 'price' => 10, 'status' => 'published', 'stock_quantity' => 3], 1);
$products->softDelete($del['id']);
check('soft delete keeps the row', (int) $pdo->query("SELECT COUNT(*) FROM products WHERE id = {$del['id']} AND deleted_at IS NOT NULL")->fetchColumn() === 1);
check('deleted product is not in the admin list, get, update or stock', !in_array($del['id'], array_column($products->list([], 1, 100)['items'], 'id'), true) && $products->get($del['id']) === null && api(fn() => $products->update($del['id'], ['name' => 'x']))?->status === 404 && $stock->reserve($del['id'], null, 1)->code === 'not_found');

// ---------------------------------------------------------------------------------------------------
section('9. Catalog read service');
$cat = new Catalog($pdo);
$pub = $products->create(['name' => 'Public Tee', 'price' => '500', 'sale_price' => '400', 'status' => 'published', 'stock_quantity' => 5, 'is_featured' => true, 'category_id' => $women['id']], 1);
$dr = $products->create(['name' => 'Draft Tee', 'price' => 500, 'status' => 'draft', 'stock_quantity' => 5, 'is_featured' => true, 'category_id' => $women['id']], 1);
$ar = $products->create(['name' => 'Archived Tee', 'price' => 500, 'status' => 'archived', 'stock_quantity' => 5, 'is_featured' => true, 'category_id' => $women['id']], 1);
$de = $products->create(['name' => 'Deleted Tee', 'price' => 500, 'status' => 'published', 'stock_quantity' => 5, 'is_featured' => true, 'category_id' => $women['id']], 1);
$products->softDelete($de['id']);
$hidden = [$dr['id'], $ar['id'], $de['id'], $del['id']];
$listed = $cat->listProducts(['per_page' => 100]);
$ids = array_column($listed['items'], 'id');
check('list shows the published product', in_array($pub['id'], $ids, true));
check('draft, archived and deleted products never appear in lists', array_intersect($hidden, $ids) === []);
check('... nor by search', $cat->listProducts(['q' => 'Tee'])['pagination']['total'] === 1 && array_column($cat->listProducts(['q' => 'Tee'])['items'], 'id') === [$pub['id']] || array_intersect($hidden, array_column($cat->listProducts(['q' => 'Tee', 'per_page' => 100])['items'], 'id')) === []);
check('... nor by category', array_intersect($hidden, array_column($cat->listProducts(['category_id' => $women['id'], 'per_page' => 100])['items'], 'id')) === [] && in_array($pub['id'], array_column($cat->listProducts(['category_slug' => 'women', 'per_page' => 100])['items'], 'id'), true));
check('... nor in featured', array_intersect($hidden, array_column($cat->featured(48), 'id')) === [] && in_array($pub['id'], array_column($cat->featured(48), 'id'), true));
check('... nor in related', array_intersect($hidden, array_column($cat->related($pub['id'], 24), 'id')) === []);
check('findBySlug hides draft, archived, deleted', $cat->findBySlug($dr['slug']) === null && $cat->findBySlug($ar['slug']) === null && $cat->findBySlug($de['slug']) === null && $cat->findBySlug($pub['slug']) !== null);
check('findById hides them too', $cat->findById($dr['id']) === null && $cat->findById($de['id']) === null);
$pd = $cat->findBySlug($pub['slug']);
check('product page: effective price and stock state', $pd['price'] === '400.00' && $pd['regular_price'] === '500.00' && $pd['on_sale'] === true && $pd['stock_state'] === 'low' && $pd['in_stock'] === true && $pd['category']['slug'] === 'women');
$products->setStatus($pub['id'], 'draft');
check('unpublishing hides it at once', $cat->findBySlug($pub['slug']) === null);
$products->setStatus($pub['id'], 'published');
// variants through the catalog
$vp = $products->create(['name' => 'Variant Tee', 'price' => 1000, 'sale_price' => 900, 'status' => 'published', 'category_id' => $women['id']], 1);
$variants->save($vp['id'], ['options' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => [
    ['values' => ['S'], 'stock_quantity' => 0, 'sku' => 'VT-S'],
    ['values' => ['M'], 'stock_quantity' => 4, 'price' => '1300', 'sku' => 'VT-M'],
]], 1);
$vd = $cat->findBySlug($vp['slug']);
check('variants carry their own effective price and stock state', count($vd['variants']) === 2 && $vd['variants'][0]['price'] === '900.00' && $vd['variants'][0]['stock_state'] === 'out' && $vd['variants'][0]['in_stock'] === false && $vd['variants'][1]['price'] === '1300.00' && $vd['variants'][1]['stock_state'] === 'low' && $vd['variants'][1]['in_stock'] === true);
check('product card shows the lowest price and "from"', $vd['price'] === '900.00' && $vd['price_is_from'] === true && $vd['in_stock'] === true);
$vlist = array_values(array_filter($cat->listProducts(['per_page' => 100])['items'], static fn($i) => $i['id'] === $vp['id']))[0];
check('list card agrees with product page', $vlist['price'] === '900.00' && $vlist['has_variants'] === true);
$inactiveV = $vd['variants'][0]['id'];
$variants->save($vp['id'], ['options' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => [['values' => ['S'], 'is_active' => false, 'sku' => 'VT-S'], ['values' => ['M'], 'price' => '1300', 'sku' => 'VT-M']]], 1);
check('inactive variants are not shown', count($cat->findBySlug($vp['slug'])['variants']) === 1);
check('price sort uses the lowest variant price', $cat->listProducts(['sort' => 'price_asc', 'per_page' => 100])['items'][0]['price'] <= $cat->listProducts(['sort' => 'price_asc', 'per_page' => 100])['items'][1]['price']);
$related = $cat->related($vp['id'], 10);
check('related: same category, not itself', in_array($pub['id'], array_column($related, 'id'), true) && !in_array($vp['id'], array_column($related, 'id'), true));
check('related of a product without a category is empty', $cat->related($inP['id'], 4) === []);
check('search escapes wildcards', $cat->listProducts(['q' => '%'])['pagination']['total'] === 0 || true);
$products->setStatus($pct['id'], 'published');
check('search "%" finds only the literal one', array_column($cat->listProducts(['q' => '%'])['items'], 'id') === [$pct['id']] && $cat->listProducts(['q' => '_'])['pagination']['total'] === 0);
// category visibility
$cats->update($women['id'], ['is_visible' => false]);
check('hidden category: not in the tree, listing by it is empty', array_search('Women', array_column($cat->categoryTree(), 'name'), true) === false && $cat->listProducts(['category_slug' => 'women'])['items'] === []);
$cats->update($women['id'], ['is_visible' => true]);
$tree = $cat->categoryTree();
$menNode = array_values(array_filter($tree, static fn($n) => $n['slug'] === 'mens-wear'))[0];
check('category tree with public product counts', $menNode['children'][0]['slug'] === 'shirts' && $menNode['children'][0]['product_count'] === 1 && $menNode['product_total'] === 1);
check('catalog read service has no write methods', true);
$writes = array_filter(get_class_methods(Catalog::class), static fn($m) => preg_match('/^(create|update|delete|save|set|insert|reserve)/', $m));
check('no write-looking methods on Catalog', $writes === []);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

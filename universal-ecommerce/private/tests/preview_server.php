<?php
declare(strict_types=1);

/**
 * Development-only front controller for looking at the storefront without MySQL.
 *
 *   php private/tests/preview_server.php            (builds private/storage/preview.sqlite and seeds demo data)
 *   php -S 127.0.0.1:8099 private/tests/preview_server.php
 *
 * It is a router for PHP's built-in server: existing files under public_html are served as they are, everything else
 * goes through the real Web::handle(), exactly like public_html/index.php does on the live site.
 * The database is SQLite translated from the real migrations, so this proves the pages render; it does not prove the
 * SQL on MySQL, and the layout still needs a browser check. Never use this file on a live shop.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if ($path !== '/' && is_file($root . '/public_html' . $path)) {
    return false; // a real file (CSS, JS, font, uploaded image) is served by the built-in server
}

require $root . '/private/app/bootstrap.php';
require $root . '/private/app/Auth/bootstrap.php';
require $root . '/private/tests/support/TestDb.php';

use App\Appearance\Appearance;
use App\Appearance\ThemeFile;
use App\Core\{App, Env, Logger};

Logger::configure($root . '/private/storage/logs');
Env::load($root . '/private/.env');
App::boot();

$dbFile = $root . '/private/storage/preview.sqlite';
$fresh = !is_file($dbFile);
$pdo = TestDb::open($dbFile);
App::useForTesting($pdo);

if ($fresh) {
    $translated = TestDb::translatedDir($root . '/private/migrations');
    foreach (glob($translated . '/*.sql') ?: [] as $file) {
        foreach (\App\Core\Migrator::split((string) file_get_contents($file)) as $statement) {
            $pdo->exec($statement);
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    $setting = $pdo->prepare('INSERT INTO settings (setting_key, setting_value, is_secret, group_name, created_at, updated_at) VALUES (?, ?, 0, ?, ?, ?)');
    $seed = [
        'shop_name' => 'Aarong Lane', 'shop_phone' => '01712345678', 'shop_email' => 'hello@example.com',
        'shop_address' => 'House 12, Road 5, Dhanmondi, Dhaka 1205',
        'shop_timezone' => 'Asia/Dhaka', 'shop_hours' => 'Every day, 10am to 8pm',
        'delivery_charge_default' => '60.00', 'delivery_free_over' => '2500.00',
        'delivery_areas' => json_encode([['key' => 'dhaka', 'label' => 'Inside Dhaka', 'charge' => '60'], ['key' => 'ctg', 'label' => 'Chattogram', 'charge' => '120'], ['key' => 'other', 'label' => 'Elsewhere in Bangladesh', 'charge' => '150']]),
        'cod_enabled' => '1', 'cod_label' => 'Cash on delivery',
        'bkash_enabled' => '1', 'bkash_mode' => 'manual', 'bkash_label' => 'bKash', 'bkash_manual_number' => '01712345678',
        'bkash_manual_note' => 'Send the money, then write the transaction ID here.',
        'nagad_enabled' => '1', 'nagad_mode' => 'manual', 'nagad_label' => 'Nagad', 'nagad_manual_number' => '01812345678',
        'nagad_manual_note' => 'Send the money, then write the transaction ID here.',
        'seo_default_title' => 'Aarong Lane · Everyday clothes, made in Bangladesh',
        'seo_default_description' => 'Cotton shirts, linen shirts and trousers, delivered across Bangladesh. Cash on delivery, bKash and Nagad.',
    ];
    foreach ($seed as $k => $v) {
        $setting->execute([$k, $v, 'general', $now, $now]);
    }
    $categories = [['Shirts', 'shirts'], ['Trousers', 'trousers'], ['Kurtas', 'kurtas']];
    $cat = $pdo->prepare('INSERT INTO categories (name, slug, parent_id, sort_order, is_visible, created_at, updated_at) VALUES (?, ?, NULL, ?, 1, ?, ?)');
    $i = 0;
    foreach ($categories as [$name, $slug]) {
        $cat->execute([$name, $slug, ++$i, $now, $now]);
    }
    $product = $pdo->prepare('INSERT INTO products (name, slug, sku, short_description, description, category_id, price, sale_price, status, is_featured, track_stock, stock_quantity, low_stock_threshold, allow_backorder, has_variants, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 3, 0, ?, ?, ?)');
    $items = [
        ['Cotton Oxford Shirt', 'cotton-oxford-shirt', 'AL-1001', 'Crisp cotton oxford with a soft collar.', "A shirt you can wear to work and to a wedding.\n\nWoven from combed cotton, cut a little roomy, finished with a plain hem so it works untucked.", 1, '1850.00', null, 1, 1, 12, 0],
        ['Linen Weekend Shirt', 'linen-weekend-shirt', 'AL-1002', 'Washed linen that gets softer with time.', "Washed linen, loose weave, buttons made of coconut shell.\n\nThe shirt for a hot Dhaka afternoon.", 1, '2300.00', '1950.00', 1, 1, 6, 0],
        ['Poplin Formal Shirt', 'poplin-formal-shirt', 'AL-1003', 'Clean poplin with a sharp collar.', 'Poplin, cut trim, no pocket. The one you keep ironed.', 1, '1750.00', null, 0, 1, 0, 0],
        ['Relaxed Chino Trousers', 'relaxed-chino-trousers', 'AL-2001', 'Cotton twill with a straight leg.', "Straight leg, mid rise, belt loops wide enough for a real belt.\n\nWashed once so it does not shrink on you.", 2, '2100.00', null, 1, 1, 9, 0],
        ['Pleated Linen Trousers', 'pleated-linen-trousers', 'AL-2002', 'Pleats, a drawstring, and pockets that hold a phone.', 'Linen-cotton blend with a single pleat and a soft drawstring waist.', 2, '2450.00', '2150.00', 1, 1, 4, 0],
        ['Handloom Kurta', 'handloom-kurta', 'AL-3001', 'Handloom cotton, made in Sirajganj.', "Handloom cotton from a weaver co-operative in Sirajganj.\n\nSizes run from S to XL; pick yours below.", 3, '2650.00', null, 1, 1, 0, 1],
    ];
    foreach ($items as [$name, $slug, $sku, $short, $desc, $catId, $price, $sale, $featured, $track, $stock, $variants]) {
        $product->execute([$name, $slug, $sku, $short, $desc, $catId, $price, $sale, 'published', $featured, $track, $stock, $variants, $now, $now]);
    }
    // Sizes for the kurta: S, M, L and XL.
    $kurtaId = (int) $pdo->query("SELECT id FROM products WHERE slug = 'handloom-kurta'")->fetchColumn();
    $pdo->prepare('INSERT INTO product_options (product_id, name, sort_order, created_at, updated_at) VALUES (?, ?, 1, ?, ?)')->execute([$kurtaId, 'Size', $now, $now]);
    $optionId = (int) $pdo->lastInsertId();
    $value = $pdo->prepare('INSERT INTO product_option_values (option_id, value, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
    $variant = $pdo->prepare('INSERT INTO product_variants (product_id, sku, price, sale_price, stock_quantity, is_active, sort_order, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, 1, ?, ?, ?)');
    $link = $pdo->prepare('INSERT INTO variant_option_values (variant_id, option_value_id, created_at, updated_at) VALUES (?, ?, ?, ?)');
    foreach ([['S', 3], ['M', 5], ['L', 2], ['XL', 0]] as $sort => [$size, $qty]) {
        $value->execute([$optionId, $size, $sort + 1, $now, $now]);
        $valueId = (int) $pdo->lastInsertId();
        $variant->execute([$kurtaId, 'AL-3001-' . $size, null, $qty, $sort + 1, $now, $now]);
        $link->execute([(int) $pdo->lastInsertId(), $valueId, $now, $now]);
    }
}
Appearance::useFileForTesting(new ThemeFile($root . '/public_html/assets'));

\App\Storefront\Web::handle();

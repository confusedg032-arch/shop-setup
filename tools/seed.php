<?php
declare(strict_types=1);

/**
 * Seed the local shop with sample content, using the application's own services
 * (validation, slugs, stock movements and image resizing all stay consistent).
 *
 * Run with: tools/phpbulk/php tools/seed.php
 */

require __DIR__ . '/../universal-ecommerce/private/app/bootstrap.php';

use App\Catalog\Categories;
use App\Catalog\ProductImages;
use App\Catalog\Products;
use App\Catalog\Slug;
use App\Catalog\Variants;
use App\Content\HomeSections;
use App\Core\App;
use App\Settings\SettingsService;

App::boot();

$pdo = App::db();
$adminId = $pdo->query('SELECT id FROM admin_users ORDER BY id LIMIT 1')->fetchColumn();
$adminId = $adminId === false ? null : (int) $adminId;

function say(string $line): void
{
    echo $line . PHP_EOL;
}

/** Id of the row with the slug this name produces, or null. $table comes from this file, never from a request. */
function existingId(PDO $pdo, string $table, string $name): ?int
{
    $st = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE slug = ?');
    $st->execute([Slug::make($name)]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

// ---------------------------------------------------------------- categories
$categories = new Categories($pdo);
$categoryTree = [
    ['name' => 'Apparel', 'description' => 'Everyday clothing made from natural fabrics.'],
    ['name' => 'Home & Living', 'description' => 'Small things that make a room feel finished.'],
    ['name' => 'Accessories', 'description' => 'Bags, wallets and the details in between.'],
];
$categoryIds = [];
foreach ($categoryTree as $row) {
    $existing = existingId($pdo, 'categories', $row['name']);
    if ($existing !== null) {
        $categoryIds[$row['name']] = $existing;
        say('category exists: ' . $row['name']);
        continue;
    }
    $created = $categories->create($row + ['is_visible' => true]);
    $categoryIds[$row['name']] = (int) $created['id'];
    say('category created: ' . $created['name'] . ' (/' . $created['slug'] . ')');
}

// ---------------------------------------------------------------- products
$products = new Products($pdo);
$variants = new Variants($pdo);
$images = ProductImages::make();

$seedProducts = [
    [
        'name' => 'Everyday Cotton Tee',
        'category' => 'Apparel',
        'price' => '890',
        'sale_price' => '690',
        'sku' => 'TEE-COTTON',
        'short_description' => 'Heavyweight combed cotton, soft from the first wash.',
        'description' => "A relaxed everyday tee in 220 gsm combed cotton. Pre-shrunk, with a ribbed neck that keeps its shape. Cut a little longer in the body so it stays tucked in.",
        'is_featured' => true,
        'photo' => 'tee.jpg',
        'photo_alt' => 'Folded white cotton t-shirt',
        'options' => [
            ['name' => 'Size', 'values' => ['S', 'M', 'L']],
            ['name' => 'Colour', 'values' => ['White', 'Black']],
        ],
        'variants' => [
            ['values' => ['S', 'White'], 'sku' => 'TEE-S-WHT', 'stock_quantity' => 12],
            ['values' => ['S', 'Black'], 'sku' => 'TEE-S-BLK', 'stock_quantity' => 8],
            ['values' => ['M', 'White'], 'sku' => 'TEE-M-WHT', 'stock_quantity' => 20],
            ['values' => ['M', 'Black'], 'sku' => 'TEE-M-BLK', 'stock_quantity' => 15],
            ['values' => ['L', 'White'], 'sku' => 'TEE-L-WHT', 'stock_quantity' => 10],
            ['values' => ['L', 'Black'], 'sku' => 'TEE-L-BLK', 'stock_quantity' => 5],
        ],
    ],
    [
        'name' => 'Denim Jacket',
        'category' => 'Apparel',
        'price' => '4200',
        'sku' => 'JKT-DENIM',
        'short_description' => 'Mid-wash indigo denim with a soft, broken-in hand.',
        'description' => "A classic trucker jacket in 12 oz indigo denim. Two chest pockets, adjustable waist tabs and a slightly boxy fit that layers well over a tee.",
        'is_featured' => true,
        'photo' => 'jacket.jpg',
        'photo_alt' => 'Indigo denim jacket',
        'options' => [
            ['name' => 'Size', 'values' => ['M', 'L', 'XL']],
        ],
        'variants' => [
            ['values' => ['M'], 'sku' => 'JKT-M', 'stock_quantity' => 6],
            ['values' => ['L'], 'sku' => 'JKT-L', 'stock_quantity' => 4],
            ['values' => ['XL'], 'sku' => 'JKT-XL', 'stock_quantity' => 3],
        ],
    ],
    [
        'name' => 'Canvas Tote Bag',
        'category' => 'Accessories',
        'price' => '1200',
        'sku' => 'BAG-TOTE',
        'short_description' => 'Sturdy 16 oz canvas with an inside pocket.',
        'description' => "A plain, hard-wearing tote in 16 oz natural canvas. Long handles sit comfortably on the shoulder, and a small inside pocket keeps keys and cards in place.",
        'photo' => 'tote.jpg',
        'photo_alt' => 'Natural canvas tote bag',
        'stock_quantity' => 40,
        'low_stock_threshold' => 8,
    ],
    [
        'name' => 'Ceramic Mug',
        'category' => 'Home & Living',
        'price' => '550',
        'sku' => 'MUG-CERAMIC',
        'short_description' => 'Stoneware mug with a matte glaze, 350 ml.',
        'description' => "A 350 ml stoneware mug with a soft matte glaze and a comfortable handle. Dishwasher and microwave safe.",
        'photo' => 'mug.jpg',
        'photo_alt' => 'Sand-coloured ceramic mug',
        'options' => [
            ['name' => 'Colour', 'values' => ['Sand', 'Charcoal']],
        ],
        'variants' => [
            ['values' => ['Sand'], 'sku' => 'MUG-SAND', 'stock_quantity' => 18],
            ['values' => ['Charcoal'], 'sku' => 'MUG-CHAR', 'stock_quantity' => 12],
        ],
    ],
    [
        'name' => 'Linen Cushion Cover',
        'category' => 'Home & Living',
        'price' => '780',
        'sku' => 'CUS-LINEN',
        'short_description' => 'Stone-washed linen, 45 x 45 cm, cover only.',
        'description' => "A 45 x 45 cm cushion cover in stone-washed linen with a hidden zip. Gets softer with every wash. Insert not included.",
        'photo' => 'cushion.jpg',
        'photo_alt' => 'Oatmeal linen cushion cover',
        'stock_quantity' => 25,
    ],
    [
        'name' => 'Leather Card Wallet',
        'category' => 'Accessories',
        'price' => '1650',
        'sale_price' => '1390',
        'sku' => 'WLT-CARD',
        'short_description' => 'Full-grain leather, four card slots and a note pocket.',
        'description' => "A slim card wallet in full-grain vegetable-tanned leather. Four card slots, a centre note pocket and a shape that settles into your pocket after a week or two.",
        'is_featured' => true,
        'photo' => 'wallet.jpg',
        'photo_alt' => 'Tan leather card wallet',
        'stock_quantity' => 14,
        'low_stock_threshold' => 5,
    ],
];

foreach ($seedProducts as $p) {
    if (existingId($pdo, 'products', $p['name']) !== null) {
        say('product exists: ' . $p['name']);
        continue;
    }
    $payload = [
        'name' => $p['name'],
        'sku' => $p['sku'],
        'short_description' => $p['short_description'],
        'description' => $p['description'],
        'category_id' => $categoryIds[$p['category']],
        'price' => $p['price'],
        'status' => 'published',
        'is_featured' => !empty($p['is_featured']),
        'track_stock' => true,
        'stock_quantity' => $p['stock_quantity'] ?? 0,
        'low_stock_threshold' => $p['low_stock_threshold'] ?? 5,
        'seo_title' => $p['name'] . ' | Atelier & Co.',
        'seo_description' => $p['short_description'],
    ];
    if (!empty($p['sale_price'])) {
        $payload['sale_price'] = $p['sale_price'];
    }
    $created = $products->create($payload, $adminId);
    $pid = (int) $created['id'];

    if (!empty($p['options'])) {
        $variants->save($pid, [
            'options' => $p['options'],
            'variants' => $p['variants'] ?? [],
        ], $adminId);
    }

    $photo = __DIR__ . '/seed-images/' . $p['photo'];
    if (is_file($photo)) {
        $images->add($pid, $photo, $p['photo_alt']);
    }
    say('product created: ' . $created['name'] . ' (/' . $created['slug'] . ')');
}

// ---------------------------------------------------------------- settings
$settings = SettingsService::make();
$settingGroups = [
    'shop' => [
        'shop_name' => 'Atelier & Co.',
        'shop_phone' => '01712345678',
        'shop_email' => 'hello@atelier.example',
        'shop_address' => "House 12, Road 7, Dhanmondi\nDhaka 1205, Bangladesh",
        'shop_timezone' => 'Asia/Dhaka',
    ],
    'delivery' => [
        'delivery_charge_default' => '120',
        'delivery_free_over' => '2000',
        'delivery_areas' => [
            ['key' => 'dhaka-city', 'label' => 'Dhaka city', 'charge' => '60'],
            ['key' => 'outside-dhaka', 'label' => 'Outside Dhaka', 'charge' => '120'],
        ],
    ],
    'seo' => [
        'seo_default_title' => 'Atelier & Co. | Everyday goods, made to last',
        'seo_default_description' => 'Thoughtful clothing, bags and home pieces from a small studio in Dhaka. Cash on delivery across Bangladesh.',
        'seo_share_text' => 'Everyday goods, made to last.',
    ],
    'appearance' => [
        'announcement_enabled' => '1',
        'announcement_text' => 'Free delivery on orders over ৳2,000',
        'announcement_link' => '/shop',
        'footer_about' => 'Atelier & Co. is a small studio in Dhaka making everyday clothing, bags and home pieces in natural materials.',
        'footer_copyright' => '© 2026 Atelier & Co. All rights reserved.',
    ],
    'payments' => [
        'cod_enabled' => '1',
        'cod_label' => 'Cash on delivery',
    ],
];

foreach ($settingGroups as $group => $values) {
    [$clean, $clear, $errors] = $settings->validateGroup($group, $values, null);
    if ($errors) {
        say('settings errors in ' . $group . ': ' . json_encode($errors));
        continue;
    }
    $changed = $settings->apply($group, $clean, $clear, $adminId);
    say('settings saved: ' . $group . ' (' . count($changed) . ' changed)');
}

// ---------------------------------------------------------------- homepage
$sections = new HomeSections($pdo, \App\Content\ContentImages::make());
$hasSections = (int) $pdo->query('SELECT COUNT(*) FROM home_sections')->fetchColumn();
if ($hasSections > 0) {
    say('homepage sections already exist (' . $hasSections . '), leaving them alone');
} else {
    $home = [
        [
            'type' => 'hero',
            'config' => [
                'headline' => 'Everyday goods, made to last',
                'subtitle' => 'Thoughtful clothing, bags and home pieces, made in small batches in Dhaka.',
                'button_label' => 'Shop new arrivals',
                'button_link' => '/new',
            ],
        ],
        [
            'type' => 'featured_products',
            'config' => ['title' => 'Featured this week', 'source' => 'featured', 'count' => 8],
        ],
        [
            'type' => 'category_grid',
            'config' => [
                'title' => 'Browse the shop',
                'category_ids' => [
                    $categoryIds['Apparel'],
                    $categoryIds['Home & Living'],
                    $categoryIds['Accessories'],
                ],
            ],
        ],
        [
            'type' => 'promo_banner',
            'config' => ['text' => 'Free delivery on orders over ৳2,000', 'link' => '/shop'],
        ],
        [
            'type' => 'trust_row',
            'config' => [
                'items' => [
                    ['icon' => 'truck', 'text' => 'Delivery in 2-4 days'],
                    ['icon' => 'wallet', 'text' => 'Cash on delivery'],
                    ['icon' => 'refresh', 'text' => '7-day easy returns'],
                    ['icon' => 'shield', 'text' => 'Secure checkout'],
                ],
            ],
        ],
        [
            'type' => 'text_block',
            'config' => [
                'title' => 'A small studio, a simple promise',
                'body' => "We make a short list of things and try to make them properly: natural fabrics, honest hardware, and finishes that survive daily use.\n\nIf something is not right, write to us and we will sort it out.",
            ],
        ],
    ];
    foreach ($home as $section) {
        $made = $sections->create($section + ['is_visible' => true]);
        say('homepage section created: ' . $made['type']);
    }
}

say('done');

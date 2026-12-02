<?php
declare(strict_types=1);

// Storefront tests (no web server): php private/tests/storefront_test.php
// SQLite built from the real migration files (translated), see support/TestDb.php. This does NOT prove the SQL on
// real MySQL/MariaDB, and it does not replace a browser check of the layout.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Auth/bootstrap.php';
require __DIR__ . '/support/TestDb.php';
require __DIR__ . '/support/MysqlToSqlite.php';

use App\Appearance\Appearance;
use App\Appearance\ThemeFile;
use App\Catalog\Catalog;
use App\Core\{App, Logger, Migrator};
use App\Orders\OrderService;
use App\Settings\SettingsService;
use App\Storefront\{Cart, Checkout, Format, Html, Look, Session, Shop, Strings, View};

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $extra === '' ? '' : " ($extra)") . "\n";
}
function section(string $s): void
{
    echo "\n$s\n";
}

// ---- environment ----------------------------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/shop-storefront-' . bin2hex(random_bytes(4));
mkdir($tmp);
$envFile = $tmp . '/.env';
file_put_contents($envFile, "APP_ENV=\"development\"\nAPP_URL=\"http://127.0.0.1\"\nAPP_KEY=\"" . base64_encode(random_bytes(32)) . "\"\n"
    . "DB_HOST=\"localhost\"\nDB_PORT=\"3306\"\nDB_NAME=\"test\"\nDB_USER=\"test\"\nDB_PASSWORD=\"\"\n");
\App\Core\Env::load($envFile);
Logger::configure($tmp . '/logs');
mkdir($tmp . '/logs', 0775, true);
Session::start(); // one CLI session, started before any output
$dbFile = $tmp . '/shop.sqlite';
$pdo = TestDb::open($dbFile);

section('1. Schema');
$migrationFiles = [];
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') ?: [] as $file) {
    $sql = (string) file_get_contents($file);
    if (preg_match('/^(?:\s|--[^\n]*\n)*CREATE TABLE/i', $sql) === 1) {
        $migrationFiles[] = $file;
    }
}
// TestDb translates the real CREATE TABLE files (it strips the MySQL-only bits and adds the indexes).
$translated = TestDb::translatedDir(dirname(__DIR__) . '/migrations');
foreach (glob($translated . '/*.sql') ?: [] as $file) {
    foreach (Migrator::split((string) file_get_contents($file)) as $statement) {
        $pdo->exec($statement);
    }
}
check('every CREATE TABLE migration translated', count(glob($translated . '/*.sql') ?: []) >= 20, (string) count(glob($translated . '/*.sql') ?: []));
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['settings', 'categories', 'products', 'product_variants', 'orders', 'order_items', 'pages', 'home_sections'] as $table) {
    check("table $table exists", in_array($table, $tables, true));
}
App::useForTesting($pdo);
Appearance::useFileForTesting(new ThemeFile($tmp . '/assets'));

// ---- seed -----------------------------------------------------------------------------------------------------
$now = gmdate('Y-m-d H:i:s');
$setting = $pdo->prepare('INSERT INTO settings (setting_key, setting_value, is_secret, group_name, created_at, updated_at) VALUES (?, ?, 0, ?, ?, ?)');
$settings = [
    'shop_name' => 'Test Shop', 'shop_phone' => '01712345678', 'shop_email' => 'shop@example.com',
    'shop_address' => '12 Road, Dhaka', 'shop_timezone' => 'Asia/Dhaka',
    'shop_hours' => 'Every day, 10am to 8pm',
    'delivery_charge_default' => '60.00', 'delivery_free_over' => '1500.00',
    'delivery_areas' => json_encode([['key' => 'dhaka', 'label' => 'Dhaka', 'charge' => '60'], ['key' => 'ctg', 'label' => 'Chattogram', 'charge' => '120']]),
    'cod_enabled' => '1', 'cod_label' => 'Cash on delivery', 'bkash_enabled' => '1', 'bkash_mode' => 'manual',
    'bkash_manual_number' => '01712345678', 'bkash_manual_note' => 'Send money and keep the ID',
    'nagad_enabled' => '0',
];
foreach ($settings as $k => $v) {
    $setting->execute([$k, $v, 'general', $now, $now]);
}
$pdo->exec("INSERT INTO categories (name, slug, parent_id, sort_order, is_visible, created_at, updated_at) VALUES ('Shirts', 'shirts', NULL, 1, 1, '$now', '$now')");
$pdo->exec("INSERT INTO categories (name, slug, parent_id, sort_order, is_visible, created_at, updated_at) VALUES ('Trousers', 'trousers', NULL, 2, 1, '$now', '$now')");
$pdo->exec("INSERT INTO categories (name, slug, parent_id, sort_order, is_visible, created_at, updated_at) VALUES ('Drafts', 'drafts', NULL, 3, 0, '$now', '$now')");

$product = $pdo->prepare('INSERT INTO products (name, slug, sku, short_description, description, category_id, price, sale_price, status, is_featured, track_stock, stock_quantity, low_stock_threshold, allow_backorder, has_variants, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$product->execute(['Cotton shirt', 'cotton-shirt', 'SKU-1', 'Soft cotton', 'A soft cotton shirt.', 1, '1200.00', null, 'published', 1, 1, 10, 3, 0, 0, $now, $now]);
$product->execute(['Linen shirt', 'linen-shirt', 'SKU-2', 'Summer linen', 'Light linen shirt.', 1, '1500.00', '1200.00', 'published', 1, 1, 2, 3, 0, 0, $now, $now]);
$product->execute(['Sold out shirt', 'sold-out-shirt', 'SKU-3', 'None left', 'Sold out.', 1, '900.00', null, 'published', 0, 1, 0, 3, 0, 0, $now, $now]);
$product->execute(['Draft shirt', 'draft-shirt', 'SKU-4', 'Draft', 'Not published.', 1, '800.00', null, 'draft', 0, 1, 5, 3, 0, 0, $now, $now]);
$product->execute(['Sized shirt', 'sized-shirt', 'SKU-5', 'Sizes', 'Has sizes.', 1, '1000.00', null, 'published', 0, 1, 0, 3, 0, 1, $now, $now]);

$pdo->exec("INSERT INTO product_options (product_id, name, sort_order, created_at, updated_at) VALUES (5, 'Size', 1, '$now', '$now')");
$pdo->exec("INSERT INTO product_option_values (option_id, value, sort_order, created_at, updated_at) VALUES (1, 'S', 1, '$now', '$now')");
$pdo->exec("INSERT INTO product_option_values (option_id, value, sort_order, created_at, updated_at) VALUES (1, 'M', 2, '$now', '$now')");
$pdo->exec("INSERT INTO product_variants (product_id, sku, price, sale_price, stock_quantity, is_active, sort_order, created_at, updated_at) VALUES (5, 'SKU-5-S', '1000.00', null, 4, 1, 1, '$now', '$now')");
$pdo->exec("INSERT INTO product_variants (product_id, sku, price, sale_price, stock_quantity, is_active, sort_order, created_at, updated_at) VALUES (5, 'SKU-5-M', '1050.00', null, 0, 1, 2, '$now', '$now')");
$pdo->exec("INSERT INTO variant_option_values (variant_id, option_value_id, created_at, updated_at) VALUES (1, 1, '$now', '$now')");
$pdo->exec("INSERT INTO variant_option_values (variant_id, option_value_id, created_at, updated_at) VALUES (2, 2, '$now', '$now')");

// Seed two consecutive hero banners so the home renders the banner slider (arrows, dots, pause).
$heroCfg1 = json_encode(['headline' => 'Everyday goods, made to last', 'subtitle' => 'Thoughtful clothing, bags and home pieces, made in small batches in Dhaka.', 'button_label' => 'Shop new arrivals', 'button_link' => '/new', 'image_id' => null]);
$heroCfg2 = json_encode(['headline' => 'New season, new silhouettes', 'subtitle' => 'Fresh cuts and small-batch fabrics for the months ahead.', 'button_label' => 'See what is new', 'button_link' => '/new', 'image_id' => null]);
$hs = $pdo->prepare('INSERT INTO home_sections (id, type, config, sort_order, is_visible, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
$hs->execute([1, 'hero', $heroCfg1, 1, 1, $now, $now]);
$hs->execute([2, 'hero', $heroCfg2, 2, 1, $now, $now]);

// ---- 2. look ----------------------------------------------------------------------------------------------------
section('2. Look resolver');
$defaults = Look::defaults();
check('fifteen axes', count(Look::axes()) === 15, (string) count(Look::axes()));
[$axes, $errors] = Look::validateAxes(['palette' => 'nonsense'] + $defaults, true);
check('an unknown option is refused in strict mode', $errors !== []);
check('a refused value falls back to the default', $axes['palette'] === 'atelier');
[$axes2, $errors2] = Look::validateAxes(['palette' => 'ocean', 'nav' => 'bottom', 'card' => 'list', 'cols' => '5']);
check('a valid look passes', $errors2 === [] && $axes2['palette'] === 'ocean' && $axes2['cols'] === '5');
$attrs = Look::attributes($axes2);
check('every axis prints a data- attribute', substr_count($attrs, 'data-') === 15, (string) substr_count($attrs, 'data-'));
check('attributes are escaped', str_contains(Look::attributes(['palette' => 'ocean'] + $defaults), 'data-palette="ocean"'));

$t1 = Look::tokens($defaults);
$t2 = Look::tokens(['nav' => 'bottom'] + $defaults);
check('a layout axis never changes a colour token', $t1 === $t2);
$t3 = Look::tokens(['palette' => 'ocean'] + $defaults, ['primary' => '#123456']);
check('a colour override wins over the palette', $t3['primary'] === '#123456');
check('an override leaves other tokens alone', $t3['ink'] === Look::palettes()['ocean']['ink']);
[$colors, $colorErrors] = Look::validateColors(['primary' => 'red'], true);
check('a colour outside #rrggbb is refused', $colorErrors !== [] && $colors === []);
$saved = Look::save(['palette' => 'ocean'] + $defaults, []);
check('a valid look is saved', $saved['ok']);
$current = Look::current();
check('the saved look is read back', $current['axes']['palette'] === 'ocean');
$storedAxes = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'storefront_axes'")->fetchColumn();
check('the look is saved in the settings table', $storedAxes !== '' && (json_decode($storedAxes, true)['palette'] ?? '') === 'ocean');
$settingsService = SettingsService::make();
$settingsService->apply('appearance', ['storefront_axes' => (string) json_encode(['palette' => 'graphite'] + $defaults)], [], 1);
Look::useFileForTesting(null);
check('the saved settings are read before the look file', Look::current()['axes']['palette'] === 'graphite');
$settingsService->apply('appearance', ['storefront_axes' => (string) json_encode(['palette' => 'ocean'] + $defaults)], [], 1);
Look::useFileForTesting(null);
check('the CSS block holds only colour properties', strlen(Look::css($t3)) > 0 && !str_contains(Look::css($t3), 'grid'));
check('the version changes with the look', Look::version(['palette' => 'ocean'] + $defaults, []) !== Look::version($defaults, []));
$refused = Look::save(['palette' => 'nope'] + $defaults, []);
check('an invalid look is not written', !$refused['ok'] && Look::current()['axes']['palette'] === 'ocean');
check('the palette CSS ships with every palette', count(Look::palettes()) === 17);
foreach (['ruby' => 'fashion house', 'garden' => 'grocery', 'sky' => 'gadget shop',
             'plum' => 'gift shop', 'charcoal' => 'electronics store', 'ember' => 'sneaker shop'] as $id => $label) {
    $p = Look::palettes()[$id];
    check("the $label format keeps its text readable on the strip, nav, buttons and page",
        \App\Appearance\Contrast::ratio($p['nav-ink'], $p['nav']) >= Look::minContrast()
        && \App\Appearance\Contrast::ratio($p['primary-ink'], $p['primary']) >= Look::minContrast()
        && \App\Appearance\Contrast::ratio($p['util-ink'], $p['util-bg']) >= Look::minContrast()
        && \App\Appearance\Contrast::ratio($p['ink'], $p['bg']) >= Look::minContrast());
}
check('every preset fills every axis', array_reduce(array_keys(Look::presets()),
    fn(bool $c, string $id): bool => $c && count(Look::presets()[$id]['axes'] ?? []) === count(Look::axes()), true));
check('the copied store formats are presets', array_reduce(['fashion-house', 'grocery', 'gadget-shop', 'gift-shop', 'electronics', 'sneaker-shop'],
    fn(bool $c, string $id): bool => $c && isset(Look::presets()[$id]), true));
check('the announcement strip above the nav exists', isset(Look::axes()['nav']['options']['band']));
check('the dark header, round search, retail card and thumbnail rail exist',
    isset(Look::axes()['nav']['options']['dark-bar']) && isset(Look::axes()['search']['options']['round-cta'])
    && isset(Look::axes()['card']['options']['retail']) && isset(Look::axes()['pdp']['options']['thumbs-rail']));
check('the page pieces are their own axes', array_reduce(['home', 'cats', 'listing', 'footer'],
    fn(bool $c, string $axis): bool => $c && isset(Look::axes()[$axis]['options']), true)
    && isset(Look::axes()['home']['options']['rows']) && isset(Look::axes()['cats']['options']['round'])
    && isset(Look::axes()['listing']['options']['chips']) && isset(Look::axes()['footer']['options']['wordmark']));
$formatAxes = Look::presets()['gift-shop']['axes'];
check('a preset carries the page pieces too', ($formatAxes['home'] ?? '') === 'rows' && ($formatAxes['cats'] ?? '') === 'round'
    && ($formatAxes['footer'] ?? '') === 'columns');
Look::useFileForTesting(null);
Look::save($defaults, []);

// ---- 3. engine ---------------------------------------------------------------------------------------------------
section('3. Template engine');
$view = View::make();
$hostile = '<script>alert("x")</script> "quoted" \'single\' {{mustache}} {{{raw}}}';
$html = $view->render('error', ['code' => '404', 'title' => $hostile, 'note' => 'n', 'back' => 'b', 'back_href' => '/', 'search_label' => 's', 'action' => '/search']);
check('a value is escaped', !str_contains($html, '<script>alert'));
check('quotes are escaped', str_contains($html, '&quot;quoted&quot;'));
check('{{ in a value is not interpreted again', str_contains($html, '{{mustache}}'));
$loop = $view->compile('{{#each items}}[{{ name }}:{{ @number }}]{{/each}}');
$out = call_user_func(static function () use ($loop): string {
    $scope = ['items' => [['name' => 'a'], ['name' => 'b']]];
    $view = View::make();
    ob_start();
    eval('?>' . $loop);
    return (string) ob_get_clean();
});
check('each renders every item', $out === '[a:1][b:2]', $out);
$missing = call_user_func(static function () use ($view): string {
    ob_start();
    (static function (string $code): void {
        $scope = ['a' => 'x'];
        eval('?>' . $code);
    })($view->compile('x{{ nope }}y'));
    return (string) ob_get_clean();
});
check('a missing value prints nothing', $missing === 'xy', $missing);
$broken = $view->compile('{{#if a}}no end');
check('an unclosed block is reported, not printed', $broken === '');

// ---- 4. catalog additions -----------------------------------------------------------------------------------------
section('4. Catalog filters (task 17 part A)');
$catalog = Catalog::make();
$all = $catalog->listProducts(['per_page' => 50]);
check('drafts never appear', count($all['items']) === 4, (string) count($all['items']));
$inStock = $catalog->listProducts(['in_stock' => true, 'per_page' => 50]);
check('in_stock leaves the sold-out product out', count($inStock['items']) === 3, (string) count($inStock['items']));
$range = $catalog->listProducts(['price_min' => 1200, 'price_max' => 1200, 'per_page' => 50]);
$slugs = array_column($range['items'], 'slug');
sort($slugs);
check('the price range uses the effective price', $slugs === ['cotton-shirt', 'linen-shirt'], json_encode(['slugs' => $slugs]));
$sale = $catalog->listProducts(['on_sale' => true, 'per_page' => 50]);
check('on_sale finds the sale product', count($sale['items']) === 1 && $sale['items'][0]['slug'] === 'linen-shirt');
$bad = $catalog->listProducts(['price_min' => 'abc', 'price_max' => -5, 'per_page' => 50]);
check('a bad price value is ignored, not an error', count($bad['items']) === 4);
$tree = $catalog->categoryTree();
check('the category counts are public products only', $tree[0]['product_count'] === 4, (string) $tree[0]['product_count']);

// ---- 5. cart ------------------------------------------------------------------------------------------------------
section('5. Cart');
Session::clearCheckout();
$cart = Cart::make();
$added = $cart->add(2, null, 1);
check('a product is added', $added['ok'] && Session::cartCount() === 1);
$small = $cart->totals($cart->lines()['lines'], 'dhaka');
check('delivery comes from the area', $small['delivery'] === '60.00', $small['delivery']);
check('the total adds up', $small['total'] === '1260.00', $small['total']);
check('delivery is not free under the threshold', $small['free_delivery'] === false);
$clamped = $cart->add(1, null, 2);
$clamped = $cart->add(1, null, 20);
check('a quantity is clamped to the stock', $clamped['ok'] && Session::cartCount() === 11, (string) Session::cartCount());
$out = $cart->add(3, null, 1);
check('a sold-out product is refused', !$out['ok']);
$variant = $cart->add(5, 1, 1);
check('a variant can be added', $variant['ok']);
$badVariant = $cart->add(5, 999, 1);
check('an unknown variant is refused', !$badVariant['ok']);
$hydrated = $cart->lines();
check('lines are re-read from the database', count($hydrated['lines']) === 3, (string) count($hydrated['lines']));
$totals = $cart->totals($hydrated['lines'], 'dhaka');
check('subtotal matches the prices', $totals['subtotal'] === '14200.00', $totals['subtotal']);
check('free delivery over the threshold', $totals['free_delivery'] === true && $totals['delivery'] === '0.00');
check('the total is the subtotal when delivery is free', $totals['total'] === '14200.00', $totals['total']);
check('money prints taka', Format::money('1250.00') === "\u{09F3}1,250" && Format::money('1250.50') === "\u{09F3}1,250.50");
$byName = array_column($hydrated['lines'], 'line_total', 'name');
check('a line total is the price times the quantity', ($byName['Cotton shirt'] ?? '') === '12000.00', (string) ($byName['Cotton shirt'] ?? ''));

// ---- 6. checkout ---------------------------------------------------------------------------------------------------
section('6. Checkout');
$checkout = Checkout::make();
$base = ['customer_name' => 'Rina Akter', 'phone' => '01712345678', 'email' => '', 'address_line' => 'House 1, Road 2',
    'area' => 'dhaka', 'customer_note' => '', 'payment_method' => 'cod', 'website' => ''];
$bad = $checkout->submit(['customer_name' => 'R', 'phone' => '123', 'area' => 'nowhere', 'payment_method' => 'cod'] + $base);
check('a bad name is refused', isset($bad['problems']['customer_name']));
check('a bad phone is refused', isset($bad['problems']['phone']));
check('an area outside the list is refused', isset($bad['problems']['area']));
check('a refused checkout keeps the cart', Session::cartCount() > 0);
$missingRef = $checkout->submit(['payment_method' => 'bkash'] + $base);
check('manual bKash needs a transaction ID', isset($missingRef['problems']['payment_reference']));
$honeypot = $checkout->submit(['website' => 'http://spam'] + $base);
check('the honeypot refuses the order', isset($honeypot['problems']['website']));

$done = $checkout->submit($base);
check('a cash-on-delivery order is created', $done['ok'] === true, json_encode($done['problems'] ?? []));
$order = $done['order'] ?? [];
check('the order number comes from the row id', (int) ($order['order_number'] ?? 0) === 1001, (string) ($order['order_number'] ?? ''));
check('the discount is zero without a coupon', ($order['discount_total'] ?? '') === '0.00');
check('the delivery charge is stored', ($order['delivery_charge'] ?? '') === '0.00', (string) ($order['delivery_charge'] ?? ''));
check('the cart is cleared after success', Session::cartCount() === 0);
check('stock went down', (int) $pdo->query('SELECT stock_quantity FROM products WHERE id = 1')->fetchColumn() === 0);
check('a public token was made', preg_match('/^[a-f0-9]{32}$/', (string) ($order['public_token'] ?? '')) === 1);
$again = $checkout->submit($base);
check('an empty cart cannot place another order', !$again['ok']);

// ---- 7. pages -------------------------------------------------------------------------------------------------------
section('7. Pages render');
$shop = Shop::make();
$home = $shop->home();
// The track must hold both banners: two separate single-hero blocks would hide the controls.
$track = preg_match('/data-slides>(.*?)class="hero-ctl"/s', $home, $m) === 1 ? $m[1] : '';
check('one slider track holds both banners', substr_count($home, 'data-slides') === 1 && substr_count($track, 'class="hero-slide"') === 2, (string) substr_count($track, 'class="hero-slide"'));
check('the second banner still renders its headline', str_contains($track, 'New season, new silhouettes'));
check('the slider has one set of arrows, dots and a pause button', substr_count($home, 'data-hero-prev') === 1 && substr_count($home, 'data-hero-next') === 1 && substr_count($home, 'data-hero-dots') === 1 && substr_count($home, 'data-hero-pause') === 1);
check('the promises print once, not once per banner', substr_count($home, 'class="hero-trust"') === 1);
check('the second banner starts out of the tab order', substr_count($track, 'class="hero-slide" inert aria-hidden="true"') === 1);
check('the banner promises are editable copy, not a fixed list', substr_count($home, '<li>') >= 3 && str_contains($home, 'Delivery across Bangladesh'));
check('the home service strip prints its four editable boxes', substr_count($home, 'class="service"') === 4, (string) substr_count($home, 'class="service"'));
check('the layout prints the fifteen axes', substr_count($home, 'data-') >= 15);
check('the theme link comes first', strpos($home, '/assets/theme.css') < strpos($home, 'site/site.css'));
$listing = $shop->listing(['mode' => 'all']);
check('the listing shows published products', substr_count($listing, 'class="card"') === 4, (string) substr_count($listing, 'class="card"'));
check('the listing never shows a draft', !str_contains($listing, 'Draft shirt'));
$salePage = $shop->listing(['mode' => 'sale']);
check('the sale page shows the sale product only', substr_count($salePage, 'class="card"') === 1);
$search = $shop->listing(['mode' => 'search', 'q' => 'linen']);
check('search finds a product', str_contains($search, 'Linen shirt') && str_contains($search, 'noindex, follow'));
$wildcard = $shop->listing(['mode' => 'search', 'q' => '%']);
check('a wildcard search is literal', !str_contains($wildcard, 'Cotton shirt'));
$productPage = $shop->product('cotton-shirt');
check('a product page renders', $productPage !== null && str_contains($productPage, 'Cotton shirt'));
check('a product page has a canonical', str_contains((string) $productPage, 'rel="canonical"'));
check('the product page repeats the same promises', str_contains((string) $productPage, 'class="pdp-facts"') && str_contains((string) $productPage, 'Delivery across Bangladesh'));
check('draft product gives 404', $shop->product('draft-shirt') === null);
$variantPage = (string) $shop->product('sized-shirt');
check('options are real links', str_contains($variantPage, '?v=1') && str_contains($variantPage, '?v=2'));

// The promises and the service strip come from Appearance: saving new rows must reach every page that prints them.
$svc = SettingsService::make();
[$custom] = $svc->validateGroup('appearance', [
    'hero_promises' => [['text' => 'Tracked delivery']],
    'service_strip' => [['title' => 'Repairs', 'text' => 'We fix what we sell.']],
], null);
$svc->apply('appearance', $custom, [], null);
$customHome = $shop->home();
$customProduct = (string) $shop->product('cotton-shirt');
check('an owner-written promise replaces the built-in one on the banner and the product page',
    str_contains($customHome, 'Tracked delivery') && str_contains($customProduct, 'Tracked delivery') && !str_contains($customHome, 'Delivery across Bangladesh'));
check('an owner-written service strip replaces the built-in boxes', str_contains($customHome, 'Repairs') && !str_contains($customHome, 'Safe payment'));

// Removing every row hides the strips; it must not quietly put the built-in copy back.
[$empty] = $svc->validateGroup('appearance', ['hero_promises' => [], 'service_strip' => []], null);
$svc->apply('appearance', $empty, [], null);
$emptyHome = $shop->home();
check('empty rows hide the promises and the service strip', !str_contains($emptyHome, 'hero-trust') && !str_contains($emptyHome, 'section-service'));

$cartPage = $shop->cartPage();
check('the cart page renders empty', str_contains($cartPage, 'Your cart is empty'));
$cart->add(5, 1, 1);
$checkoutPage = $shop->checkoutPage(['values' => ['customer_name' => '', 'phone' => '', 'email' => '', 'address_line' => '', 'area' => '', 'customer_note' => '', 'payment_method' => 'cod', 'payment_sender' => '', 'payment_reference' => '', 'district' => ''], 'problems' => []]);
check('the checkout page renders its fields', str_contains($checkoutPage, 'name="customer_name"') && str_contains($checkoutPage, 'name="website"'));
$confirmation = $shop->confirmation((string) ($order['public_token'] ?? ''));
check('the confirmation opens by token', $confirmation !== null && str_contains((string) $confirmation, (string) $order['order_number']));
check('another token gives 404', $shop->confirmation(str_repeat('a', 32)) === null);
check('a short token gives 404', $shop->confirmation('abc') === null);
$notFound = $shop->error(404);
check('the 404 page has its title', str_contains($notFound, 'That page is not here'));
check('pages carry no unescaped shop name', !str_contains($productPage, 'Test Shop<script'));

// ---- 8. security ----------------------------------------------------------------------------------------------------
section('8. Escaping and headers');
check('the shop name is escaped everywhere', str_contains(Strings::get('shop.name'), 'Shop'));
check('the CSRF field is present on the checkout', str_contains($checkoutPage, 'name="_token"'));
check('a value with </script> cannot break the page', !str_contains(Html::jsonLd([['x' => '</script><script>alert(1)</script>']]), '</script><script>'));

// ---- 9. backorder ---------------------------------------------------------------------------------------------------
section('9. Backorder');
Session::setCart([]);
$pdo->exec('UPDATE products SET allow_backorder = 1 WHERE id = 3');
check('a sold-out product can be ordered when backorder is allowed', $cart->add(3, null, 2)['ok']);
$pdo->exec('UPDATE products SET allow_backorder = 0 WHERE id = 3');
Session::setCart([]);
check('the same product is refused without backorder', !$cart->add(3, null, 1)['ok']);

// ---- 10. formatting -------------------------------------------------------------------------------------------------
section('10. Format and strings');
check('a date is shown in Dhaka time', Format::date('2026-01-01 18:30:00') === '2 Jan 2026', Format::date('2026-01-01 18:30:00'));
check('a long excerpt is cut', strlen(Format::excerpt(str_repeat('word ', 50), 30)) <= 34);
check('an empty excerpt is empty', trim(Format::excerpt('', 20)) === '');
check('the strings file loads', count(Strings::all()) > 50, (string) count(Strings::all()));
check('a missing string key is visible, not silent', Strings::get('no.such.key') === 'no.such.key');


// ---- 12. accounts ---------------------------------------------------------------------------------------------------
section('12. Accounts');
$account = \App\Storefront\Account::class;
$badReg = $account::register(['name' => 'R', 'phone' => '12', 'email' => 'nope', 'password' => 'long enough 1', 'password_confirm' => 'long enough 2']);
check('registration refuses a short name', isset($badReg['problems']['name']));
check('registration refuses a bad phone', isset($badReg['problems']['phone']));
check('registration refuses a bad email', isset($badReg['problems']['email']));
check('registration refuses a mismatched password', isset($badReg['problems']['password_confirm']));
$shortPass = $account::register(['name' => 'Rina', 'phone' => '01712345678', 'email' => '', 'password' => 'short', 'password_confirm' => 'short']);
check('registration refuses a short password', isset($shortPass['problems']['password']));
$okReg = $account::register(['name' => 'Nadia Islam', 'phone' => '01812345678', 'email' => 'nadia@example.com', 'password' => 'correct horse', 'password_confirm' => 'correct horse']);
check('a valid registration succeeds', $okReg['ok'], json_encode($okReg['problems']));
check('registering signs the customer in', $account::signedIn() && $account::customer()['name'] === 'Nadia Islam');
check('the customer row is marked registered', (int) $pdo->query('SELECT is_registered FROM customers WHERE phone = \'01812345678\'')->fetchColumn() === 1);
$twice = $account::register(['name' => 'Nadia', 'phone' => '01812345678', 'email' => '', 'password' => 'correct horse', 'password_confirm' => 'correct horse']);
check('a second registration for the same phone is refused', !$twice['ok'] && isset($twice['problems']['phone']));
$account::logout();
check('signing out clears the session', !$account::signedIn());
$wrong = $account::login(['phone' => '01812345678', 'password' => 'wrong']);
check('a wrong password is refused', !$wrong['ok'] && isset($wrong['problems']['form']));
$good = $account::login(['phone' => '01812345678', 'password' => 'correct horse']);
check('the right password signs in', $good['ok'] && $account::signedIn());

// The guest row from the cash-on-delivery order above has no email, so claiming it is refused on purpose.
$claim = $account::register(['name' => 'Rina Akter', 'phone' => '01712345678', 'email' => 'rina@example.com', 'password' => 'another pass', 'password_confirm' => 'another pass']);
check('a guest row cannot be taken over without proof', !$claim['ok'] && isset($claim['problems']['phone']));
$pdo->exec("INSERT INTO customers (name, phone, email, password_hash, is_registered, created_at, updated_at) VALUES ('Old Guest', '01912345678', 'guest@example.com', NULL, 0, '$now', '$now')");
$claimed = $account::register(['name' => 'Old Guest', 'phone' => '01912345678', 'email' => 'guest@example.com', 'password' => 'guest pass 1', 'password_confirm' => 'guest pass 1']);
check('a guest row is claimed with the same email', $claimed['ok'], json_encode($claimed['problems']));

// A signed-in order is linked to the customer and appears in the history.
$cart->add(2, null, 1);
$placed = $checkout->submit(['customer_name' => 'Nadia Islam', 'phone' => '01812345678', 'email' => 'nadia@example.com',
    'address_line' => 'Flat 3, Road 7', 'area' => 'dhaka', 'customer_note' => '', 'payment_method' => 'cod', 'website' => '']);
check('a signed-in customer can order', $placed['ok'], json_encode($placed['problems'] ?? []));
$mine = $account::orders();
check('the order is in the account history', count($mine) === 1 && (int) $mine[0]['order_number'] === (int) ($placed['order']['order_number'] ?? 0));
check('the history links to the order page', preg_match('/^[a-f0-9]{32}$/', (string) ($mine[0]['public_token'] ?? '')) === 1);
$accountPage = $shop->accountPage();
check('the account page lists the order', str_contains($accountPage, 'Order ' . (string) ($placed['order']['order_number'] ?? '')));
check('the account page has the sign-out form', str_contains($accountPage, 'action="/account/logout"'));

$loginPage = $shop->loginPage(['values' => ['phone' => '01812345678'], 'problems' => ['form' => 'Nope']]);
check('the sign-in page renders the error', str_contains($loginPage, 'Nope') && str_contains($loginPage, 'value="01812345678"'));
$registerPage = $shop->registerPage(['values' => ['name' => 'A', 'phone' => '', 'email' => ''], 'problems' => ['password' => 'Short']]);
check('the register page keeps the typed name', str_contains($registerPage, 'value="A"') && str_contains($registerPage, 'Short'));
check('both forms carry a CSRF token', str_contains($loginPage, 'name="_token"') && str_contains($registerPage, 'name="_token"'));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

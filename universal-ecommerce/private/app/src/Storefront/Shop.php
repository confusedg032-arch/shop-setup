<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Appearance\Appearance;
use App\Catalog\Catalog;
use App\Content\Content;
use App\Core\Logger;
use App\Orders\Money;
use App\Orders\OrderRepository;
use App\Orders\OrderSettings;
use App\Payments\PaymentSettings;
use App\Settings\SettingsService;

/**
 * View data builders and the page shell. Data comes only through the existing services (public
 * settings, appearance, content, catalog); there is no SQL in here and none in a view.
 */
final class Shop
{
    public function __construct(private View $view, private Catalog $catalog, private Cart $cart)
    {
    }

    public static function make(): self
    {
        return new self(View::make(), Catalog::make(), Cart::make());
    }

    // ---- pages ---------------------------------------------------------------------------------------------------

    public function home(): string
    {
        $ctx = $this->context('home');
        $sections = Content::home();
        $html = '';
        if ($sections === []) {
            $html = $this->view->render('home-empty', ['shop_name' => $ctx['shop_name']]);
        } else {
            $heroes = [];
            foreach ($sections as $section) {
                if (($section['type'] ?? '') === 'hero') {
                    $heroes[] = $section;
                    continue;
                }
                if ($heroes !== []) {
                    $html .= $this->heroBlock($heroes, $ctx);
                    $heroes = [];
                }
                $html .= $this->section($section, $ctx);
            }
            if ($heroes !== []) {
                $html .= $this->heroBlock($heroes, $ctx);
            }
            $html = '<div class="container page-shell home">' . $html . '</div>';
            $html .= $this->view->render('home-tail', ['items' => $ctx['services']]);
        }
        return $this->shell($ctx, [
            'title' => $this->seoTitle($ctx['shop_name'], $ctx['tagline']),
            'description' => $ctx['description'],
            'canonical' => '/',
            'robots' => 'index, follow',
            'jsonld' => [$this->websiteLd($ctx)],
            'og_type' => 'website',
        ], $html);
    }

    /** @param array{mode:string,slug?:string,q?:string,sort?:string,min?:string,max?:string,in_stock?:bool,cat?:string,page?:int} $o */
    public function listing(array $o): string
    {
        $mode = $o['mode'];
        $slug = (string) ($o['slug'] ?? '');
        $category = null;
        $tree = $this->catalog->categoryTree();
        if ($slug !== '') {
            $category = $this->findCategory($tree, $slug);
        }
        $q = trim((string) ($o['q'] ?? ''));
        $sort = (string) ($o['sort'] ?? 'newest');
        $sorts = ['newest', 'oldest', 'name', 'price_asc', 'price_desc', 'featured'];
        if (!in_array($sort, $sorts, true)) {
            $sort = 'newest';
        }
        $min = (string) ($o['min'] ?? '');
        $max = (string) ($o['max'] ?? '');
        $inStock = (bool) ($o['in_stock'] ?? false);
        $page = max(1, (int) ($o['page'] ?? 1));
        $catFilter = (string) ($o['cat'] ?? '');

        $query = ['category_slug' => $slug !== '' ? $slug : null, 'q' => $q, 'sort' => $sort, 'page' => $page, 'per_page' => 24,
            'in_stock' => $inStock, 'price_min' => $min !== '' ? $min : null, 'price_max' => $max !== '' ? $max : null,
            'on_sale' => $mode === 'sale'];
        if ($mode === 'search' && $catFilter !== '' && $slug === '') {
            $query['category_slug'] = $catFilter;
        }
        $result = $this->catalog->listProducts($query);
        $pages = (int) $result['pagination']['total_pages'];
        if ($pages > 0 && $page > $pages) {
            return $this->error(404);
        }

        $base = match ($mode) {
            'new' => '/new',
            'sale' => '/sale',
            'search' => '/search',
            'category' => '/category/' . $slug,
            default => '/shop',
        };
        $title = match ($mode) {
            'new' => Strings::get('listing.title_new'),
            'sale' => Strings::get('listing.title_sale'),
            'search' => $q !== '' ? Strings::t('search.results_for', [$q]) : Strings::get('listing.title_search'),
            'category' => $category['name'] ?? Strings::get('listing.title_all'),
            default => Strings::get('listing.title_all'),
        };
        $note = match ($mode) {
            'new' => Strings::get('listing.note_new'),
            'sale' => Strings::get('listing.note_sale'),
            'search' => Strings::get('listing.note_search'),
            'category' => Strings::get('listing.note_category'),
            default => Strings::get('listing.note_all'),
        };
        $filtered = $min !== '' || $max !== '' || $inStock || $sort !== 'newest' || $catFilter !== '';
        $robots = ($mode === 'search' || $filtered || $page > 1) ? 'noindex, follow' : 'index, follow';

        $crumbs = [['label' => Strings::get('product.home'), 'href' => '/']];
        if ($category !== null) {
            $crumbs[] = ['label' => (string) $category['name']];
        } else {
            $crumbs[] = ['label' => $title];
        }

        $total = (int) $result['pagination']['total'];
        $from = $total === 0 ? 0 : (($page - 1) * 24) + 1;
        $to = min($total, $page * 24);

        $keep = [];
        foreach (['q' => $q, 'cat' => $catFilter, 'min' => $min, 'max' => $max] as $k => $v) {
            if ($v !== '') {
                $keep[$k] = $v;
            }
        }
        if ($inStock) {
            $keep['in_stock'] = '1';
        }
        if ($sort !== 'newest') {
            $keep['sort'] = $sort;
        }

        $ctx = $this->context($category !== null ? 'c:' . $slug : ($mode === 'new' ? 'new' : ($mode === 'sale' ? 'sale' : 'shop')), $q);
        $content = $this->view->render('listing', [
            'title' => $title,
            'note' => $note,
            'crumbs' => Html::breadcrumbs($crumbs),
            'kicker' => $category !== null ? Strings::get('nav.categories') : ($mode === 'search' ? Strings::get('search.label') : $ctx['shop_name']),
            'is_search' => $mode === 'search',
            'q' => $q,
            'base' => $base,
            'action' => Html::url($base),
            'show_category_filter' => $mode === 'search',
            'categories' => array_map(static fn (array $c): array => ['slug' => $c['slug'], 'name' => $c['name'], 'selected' => $c['slug'] === $catFilter], $this->flatCategories($tree)),
            'min' => $min,
            'max' => $max,
            'in_stock' => $inStock,
            'sorts' => $this->sortOptions($sort),
            'showing' => $total === 0 ? '' : Strings::t('listing.showing', [$from, $to, $total]),
            'cards' => Html::cards($result['items'], $mode === 'search' ? Strings::get('search.empty') : Strings::get('listing.empty')),
            'pager' => Html::pager($result['pagination'], $base, $keep),
            'clear_href' => Html::url($base) . ($mode === 'search' && $q !== '' ? '?q=' . rawurlencode($q) : ''),
            'has_results' => $result['items'] !== [],
        ]);
        return $this->shell($ctx, [
            'title' => $title . ' · ' . $ctx['shop_name'],
            'description' => Format::excerpt($note . ' ' . $ctx['description'], 155),
            'canonical' => $base,
            'robots' => $robots,
            'jsonld' => [Html::breadcrumbJsonLd($crumbs)],
            'og_type' => 'website',
        ], $content);
    }

    public function product(string $slug): ?string
    {
        $product = $this->catalog->findBySlug($slug);
        if ($product === null) {
            return null;
        }
        $ctx = $this->context('shop');
        $crumbs = [['label' => Strings::get('product.home'), 'href' => '/']];
        if (is_array($product['category'])) {
            $crumbs[] = ['label' => (string) $product['category']['name'], 'href' => '/category/' . $product['category']['slug']];
        }
        $crumbs[] = ['label' => (string) $product['name']];

        $stockText = match ($product['stock_state']) {
            'out' => Strings::get('product.out_note'),
            'low' => ($product['stock_quantity'] ?? null) !== null ? Strings::t('product.low_stock', [(int) $product['stock_quantity']]) : Strings::get('product.in_stock'),
            default => ($product['stock_quantity'] ?? null) !== null ? Strings::t('product.in_stock_n', [(int) $product['stock_quantity']]) : Strings::get('product.in_stock'),
        };
        $images = [];
        foreach ($product['images'] as $image) {
            $images[] = [
                'large' => $image['urls']['large'], 'medium' => $image['urls']['medium'], 'thumb' => $image['urls']['thumb'],
                'alt' => $image['alt_text'] !== '' ? $image['alt_text'] : (string) $product['name'],
                'width' => $image['width'], 'height' => $image['height'],
            ];
        }
        $options = [];
        foreach ($product['options'] as $option) {
            $values = [];
            foreach ($option['values'] as $value) {
                $values[] = ['id' => (int) $value['id'], 'value' => (string) $value['value']];
            }
            $options[] = ['id' => (int) $option['id'], 'name' => (string) $option['name'], 'values' => $values];
        }
        $variants = [];
        foreach ($product['variants'] as $variant) {
            $variants[] = [
                'id' => (int) $variant['id'],
                'label' => (string) $variant['label'],
                'value_ids' => $variant['option_value_ids'],
                'price' => (string) $variant['price'],
                'price_text' => Format::money($variant['price']),
                'in_stock' => (bool) $variant['in_stock'],
                'stock_quantity' => $variant['stock_quantity'],
            ];
        }
        // The chosen variant comes from the address (?v=<id>), so the page works with JavaScript off:
        // each option is a real link and the page shows that variant's price and stock.
        $chosen = null;
        $requested = isset($_GET['v']) && is_scalar($_GET['v']) ? (int) $_GET['v'] : 0;
        foreach ($variants as $variant) {
            if ($requested > 0 && $variant['id'] === $requested) {
                $chosen = $variant;
                break;
            }
        }
        if ($chosen === null && $variants !== []) {
            foreach ($variants as $variant) {
                if ($variant['in_stock']) {
                    $chosen = $variant;
                    break;
                }
            }
            $chosen ??= $variants[0];
        }
        $priceText = $chosen !== null ? $chosen['price_text'] : Format::money($product['price']);
        $maxQty = $chosen !== null
            ? max(1, min(20, (int) ($chosen['stock_quantity'] ?? 20) ?: 20))
            : max(1, min(20, (int) ($product['stock_quantity'] ?? 20) ?: 20));
        $sellable = $chosen !== null ? (bool) $chosen['in_stock'] : (bool) $product['in_stock'];
        $productLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => (string) $product['name'],
            'description' => Format::excerpt((string) $product['description'], 300),
            'url' => Html::absolute('/product/' . $product['slug']),
            'sku' => (string) ($product['sku'] ?? ''),
            'offers' => [
                '@type' => 'Offer',
                'price' => rtrim(rtrim((string) $product['price'], '0'), '.'),
                'priceCurrency' => 'BDT',
                'availability' => $product['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'url' => Html::absolute('/product/' . $product['slug']),
            ],
        ];
        if ($images !== []) {
            $productLd['image'] = Html::absolute($images[0]['large']);
        }
        $content = $this->view->render('product', [
            'crumbs' => Html::breadcrumbs($crumbs),
            'name' => (string) $product['name'],
            'category_name' => is_array($product['category']) ? (string) $product['category']['name'] : '',
            'category_href' => is_array($product['category']) ? Html::url('category/' . $product['category']['slug']) : '',
            'price_text' => $priceText,
            'regular_price_text' => Format::money($product['regular_price']),
            'on_sale' => (bool) $product['on_sale'],
            'save_text' => (bool) $product['on_sale'] ? Strings::t('product.save', [Format::money((Money::cents($product['regular_price']) ?? 0) - (Money::cents($product['price']) ?? 0))]) : '',
            'stock_state' => (string) $product['stock_state'],
            'stock_text' => $stockText,
            'short_description' => (string) ($product['short_description'] ?? ''),
            'description' => (string) $product['description'],
            'sku' => (string) ($product['sku'] ?? ''),
            'in_stock' => (bool) $product['in_stock'],
            'sellable' => $sellable,
            'has_variants' => (bool) $product['has_variants'],
            'images' => $images,
            'has_gallery' => count($images) > 1,
            'options' => $options,
            'variants' => $variants,
            'variant_links' => array_map(static fn (array $v): array => [
                'id' => $v['id'], 'label' => $v['label'], 'price_text' => $v['price_text'],
                'href' => Html::url('product/' . $product['slug']) . '?v=' . $v['id'],
                'selected' => $chosen !== null && $chosen['id'] === $v['id'], 'in_stock' => $v['in_stock'],
            ], $variants),
            'selected_variant_id' => $chosen['id'] ?? 0,
            'selected_variant_label' => $chosen['label'] ?? '',
            'option_json' => json_encode($variants, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]',
            'csrf' => Session::csrfField(),
            'add_action' => Html::url('cart/add'),
            'shop_short' => Strings::get('shop.short'),
            'product_id' => (int) $product['id'],
            'max_qty' => $maxQty,
            'related' => Html::cards($this->catalog->related((int) $product['id'], 4)),
            'has_related' => $this->catalog->related((int) $product['id'], 1) !== [],
            'delivery_note' => $this->deliveryNote(),
            'promises' => $ctx['promises'],
        ]);
        return $this->shell($ctx, [
            'title' => $product['seo_title'] !== null && trim((string) $product['seo_title']) !== ''
                ? (string) $product['seo_title']
                : Format::excerpt((string) $product['name'], 45) . ' | ' . $ctx['shop_name'],
            'description' => $product['seo_description'] !== null && trim((string) $product['seo_description']) !== ''
                ? (string) $product['seo_description']
                : Format::excerpt((string) ($product['short_description'] ?? $product['description']), 155),
            'canonical' => '/product/' . $product['slug'],
            'robots' => 'index, follow',
            'jsonld' => [Html::breadcrumbJsonLd($crumbs), $productLd],
            'og_type' => 'product',
        ], $content);
    }

    public function page(string $slug): ?string
    {
        $page = Content::page($slug);
        if ($page === null) {
            return null;
        }
        $ctx = $this->context('');
        $crumbs = [['label' => Strings::get('product.home'), 'href' => '/'], ['label' => $page['title']]];
        $content = $this->view->render('page', [
            'crumbs' => Html::breadcrumbs($crumbs),
            'title' => $page['title'],
            'html' => $page['html'],
        ]);
        return $this->shell($ctx, [
            'title' => $page['seo_title'] . ' · ' . $ctx['shop_name'],
            'description' => Format::excerpt($page['seo_description'], 155),
            'canonical' => '/page/' . $page['slug'],
            'robots' => 'index, follow',
            'jsonld' => [Html::breadcrumbJsonLd($crumbs)],
            'og_type' => 'article',
        ], $content);
    }

    public function cartPage(): string
    {
        $ctx = $this->context('cart');
        $hydrated = $this->cart->lines();
        $totals = $this->cart->totals($hydrated['lines']);
        foreach ($hydrated['messages'] as $message) {
            Session::flash('warn', $message);
        }
        $area = '';
        $content = $this->view->render('cart', [
            'csrf' => Session::csrfField(),
            'lines' => $hydrated['lines'],
            'has_lines' => $hydrated['lines'] !== [],
            'totals' => $totals,
            'coupon' => Session::coupon(),
            'coupon_message' => $totals['coupon_message'],
            'free_over_text' => $totals['free_over_text'],
            'free_delivery' => $totals['free_delivery'],
            'empty_title' => Strings::get('cart.empty'),
        ]);
        return $this->shell($ctx, [
            'title' => Strings::get('cart.title') . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('cart.title'),
            'canonical' => '/cart',
            'robots' => 'noindex, nofollow',
            'no_store' => true,
            'floats' => '',
        ], $content);
    }

    /** @param array{values:array,problems:array} $state */
    public function checkoutPage(array $state): string
    {
        $ctx = $this->context('cart');
        $hydrated = $this->cart->lines();
        if ($hydrated['lines'] === []) {
            Session::flash('warn', Strings::get('cart.empty'));
            return $this->cartPage();
        }
        $values = $state['values'];
        $area = (string) ($values['area'] ?? '');
        if (($values['district'] ?? '') === '' && $area !== '') {
            foreach ($this->deliveryAreas() as $row) {
                if ($row['key'] === $area) {
                    $values['district'] = $row['label'];
                }
            }
        }
        $totals = $this->cart->totals($hydrated['lines'], $area, (string) ($values['phone'] ?? ''));
        $methods = $this->paymentMethods();
        $methodsView = [];
        foreach ($methods as $method) {
            $id = (string) $method['id'];
            $mode = (string) $method['mode'];
            $note = match (true) {
                $id === 'cod' => Strings::get('checkout.payment_cod_note'),
                $mode === 'manual' => Strings::t('checkout.payment_manual_note', [
                    Format::money($totals['total']), (string) ($method['number'] ?? ''),
                ]),
                default => Strings::get('checkout.payment_gateway_note'),
            };
            $methodsView[] = [
                'id' => $id,
                'label' => (string) $method['label'],
                'mode' => $mode,
                'note' => $note,
                'number' => (string) ($method['number'] ?? ''),
                'checked' => ($values['payment_method'] ?? ($methods[0]['id'] ?? '')) === $id,
                'needs_manual' => $mode === 'manual',
            ];
        }
        $content = $this->view->render('checkout', [
            'csrf' => Session::csrfField(),
            'idempotency' => Session::idempotencyKey(),
            'values' => $values,
            'problems' => $state['problems'],
            'has_problems' => $state['problems'] !== [],
            'areas' => array_map(static fn (array $a): array => $a + ['selected' => $a['key'] === $area], $this->deliveryAreas()),
            'methods' => $methodsView,
            'has_methods' => $methodsView !== [],
            'lines' => $hydrated['lines'],
            'totals' => $totals,
            'honeypot_label' => Strings::get('checkout.honeypot'),
        ]);
        return $this->shell($ctx, [
            'title' => Strings::get('checkout.title') . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('checkout.title'),
            'canonical' => '/checkout',
            'robots' => 'noindex, nofollow',
            'no_store' => true,
            'floats' => '',
        ], $content);
    }

    public function confirmation(string $token, string $result = ''): ?string
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $order = (new OrderRepository(\App\Core\App::db()))->viewByPublicToken($token);
        if ($order === null) {
            return null;
        }
        $ctx = $this->context('');
        $items = [];
        foreach (($order['items'] ?? []) as $item) {
            $items[] = [
                'name' => (string) $item['name'],
                'variant' => (string) ($item['variant_label'] ?? ''),
                'quantity' => (int) $item['quantity'],
                'line_total_text' => Format::money($item['line_total']),
            ];
        }
        $resultText = match ($result) {
            'paid' => Strings::get('order.paid'),
            'failed' => Strings::get('order.paid_failed'),
            'cancelled' => Strings::get('order.paid_cancelled'),
            'pending' => Strings::get('order.paid_pending'),
            default => '',
        };
        $payment = $this->orderPaymentNote($order, $ctx);
        $content = $this->view->render('confirmation', [
            'number' => (string) $order['order_number'],
            'title' => Strings::t('order.title', [(string) $order['order_number']]),
            'placed' => Format::datetime((string) $order['created_at']),
            'status' => (string) $order['order_status'],
            'payment_status' => (string) $order['payment_status'],
            'result' => $result,
            'result_text' => $resultText,
            'payment_note' => $payment['note'],
            'can_pay' => $payment['can_pay'],
            'pay_href' => $payment['href'],
            'items' => $items,
            'subtotal_text' => Format::money($order['subtotal']),
            'discount_text' => Format::money($order['discount_total']),
            'delivery_text' => Format::money($order['delivery_charge']),
            'total_text' => Format::money($order['total']),
            'customer_name' => (string) $order['customer_name'],
            'address' => trim((string) $order['address_line'] . ', ' . (string) $order['area'] . ', ' . (string) $order['district'], ', '),
            'phone' => (string) $order['phone'],
            'is_paid' => (string) $order['payment_status'] === 'paid',
        ]);
        return $this->shell($ctx, [
            'title' => Strings::t('order.title', [(string) $order['order_number']]) . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('order.thanks'),
            'canonical' => '/order/' . $token,
            'robots' => 'noindex, nofollow',
            'no_store' => true,
        ], $content);
    }

    public function error(int $status): string
    {
        $status = in_array($status, [404, 419, 500], true) ? $status : 500;
        $title = Strings::get('error.' . $status . '_title');
        $note = Strings::get('error.' . $status . '_note');
        $ctx = $this->context('');
        $content = $this->view->render('error', [
            'code' => (string) $status,
            'title' => $title,
            'note' => $note,
            'back' => Strings::get('error.back'),
            'back_href' => Html::url('/'),
            'search_label' => Strings::get('error.search'),
            'action' => Html::url('search'),
        ]);
        if (!headers_sent()) {
            http_response_code($status);
        }
        return $this->shell($ctx, [
            'title' => $title . ' · ' . $ctx['shop_name'],
            'description' => $note,
            'canonical' => '/',
            'robots' => 'noindex, nofollow',
            'status' => $status,
        ], $content);
    }

    // ---- account -------------------------------------------------------------------------------------------------

    /** The account page. The caller (Web) has already checked that somebody is signed in. */
    public function accountPage(): string
    {
        $ctx = $this->context('account');
        $customer = Account::customer();
        if ($customer === null) {
            Session::flash('warn', Strings::get('account.err_login'));
            return $this->loginPage(['values' => ['phone' => ''], 'problems' => []]);
        }
        $orders = [];
        foreach (Account::orders() as $order) {
            $orders[] = [
                'order_number' => (int) $order['order_number'],
                'public_token' => (string) $order['public_token'],
                'date_text' => Format::datetime($order['created_at']),
                'total_text' => Format::money($order['total']),
                'status_text' => self::humanStatus($order['order_status']) . ' · ' . self::humanStatus($order['payment_status']),
            ];
        }
        $content = $this->view->render('account', [
            'csrf' => Session::csrfField(),
            'name' => $customer['name'],
            'phone' => $customer['phone'],
            'email' => $customer['email'],
            'orders' => $orders,
            'has_orders' => $orders !== [],
        ]);
        return $this->shell($ctx, [
            'title' => Strings::get('account.title') . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('account.title'),
            'canonical' => '/account',
            'robots' => 'noindex, nofollow',
            'no_store' => true,
            'status' => 200,
        ], $content);
    }

    /** @param array{values:array<string,string>,problems:array<string,string>} $state */
    public function loginPage(array $state): string
    {
        $ctx = $this->context('account');
        $content = $this->view->render('account-login', [
            'csrf' => Session::csrfField(),
            'phone' => (string) ($state['values']['phone'] ?? ''),
            'problems' => $state['problems'],
            'error' => (string) ($state['problems']['form'] ?? ''),
        ]);
        return $this->shell($ctx, [
            'title' => Strings::get('account.login_title') . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('account.login_lead'),
            'canonical' => '/account/login',
            'robots' => 'noindex, nofollow',
            'no_store' => true,
        ], $content);
    }

    /** @param array{values:array<string,string>,problems:array<string,string>} $state */
    public function registerPage(array $state): string
    {
        $ctx = $this->context('account');
        $values = $state['values'] + ['name' => '', 'phone' => '', 'email' => ''];
        $content = $this->view->render('account-register', [
            'csrf' => Session::csrfField(),
            'values' => $values,
            'problems' => $state['problems'],
            'error' => (string) ($state['problems']['form'] ?? ''),
        ]);
        return $this->shell($ctx, [
            'title' => Strings::get('account.register_title') . ' · ' . $ctx['shop_name'],
            'description' => Strings::get('account.register_lead'),
            'canonical' => '/account/register',
            'robots' => 'noindex, nofollow',
            'no_store' => true,
        ], $content);
    }

    private static function humanStatus(string $status): string
    {
        return ucfirst(str_replace('_', ' ', $status));
    }

    // ---- shell ---------------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $meta */
    private function shell(array $ctx, array $meta, string $content): string
    {
        // The command-line tests render pages after printing; there are no real headers to set there.
        if (!headers_sent()) {
            if (!empty($meta['no_store'])) {
                header('Cache-Control: no-store, max-age=0');
            }
            if (!empty($meta['status']) && http_response_code() !== (int) $meta['status']) {
                http_response_code((int) $meta['status']);
            }
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header('Content-Type: text/html; charset=utf-8');
        }

        $look = Look::current();
        $lookHead = Look::head();
        $appearance = $this->appearance();
        $canonicalPath = (string) ($meta['canonical'] ?? '/');
        $canonical = str_starts_with($canonicalPath, 'http') ? $canonicalPath : Html::absolute($canonicalPath);
        $jsonld = (array) ($meta['jsonld'] ?? []);
        $jsonld = array_values(array_filter($jsonld, static fn ($b): bool => is_array($b) && $b !== []));
        return $this->view->render('layout', [
            'title' => (string) ($meta['title'] ?? $ctx['shop_name']),
            'description' => (string) ($meta['description'] ?? $ctx['description']),
            'canonical' => $canonical,
            'robots' => (string) ($meta['robots'] ?? 'index, follow'),
            'og_type' => (string) ($meta['og_type'] ?? 'website'),
            'shop_name' => $ctx['shop_name'],
            'theme_color' => (string) ($look['tokens']['primary'] ?? '#1c1a16'),
            'look_attrs' => Look::attributes($look['axes']),
            'theme_link' => $appearance['css_url'] !== '' ? '<link rel="stylesheet" href="' . Html::e($appearance['css_url']) . '">' : '',
            'look_head' => $lookHead['html'],
            'font_preload' => (string) ($appearance['preload'][0]['href'] ?? ''),
            'site_css' => Html::asset('site/site.css'),
            'site_extra' => Html::asset('site/shop.css'),
            'site_js' => Html::asset('site/site.js'),
            'sprite' => Html::sprite(),
            'header' => Html::header($ctx),
            'footer' => Html::footer($ctx),
            'floats' => (string) ($meta['floats'] ?? Html::floats($ctx)),
            'flash' => Html::flash(),
            'content' => $content,
            'jsonld' => Html::jsonLd($jsonld),
        ]);
    }

    /** @return array<string,mixed> */
    private function context(string $active, string $query = ''): array
    {
        $settings = $this->settings();
        $public = $this->appearance();
        $name = $settings['shop_name'];
        $phone = $settings['shop_phone'];
        return [
            'shop_name' => $name,
            'phone' => $phone,
            'phone_href' => Format::tel($phone),
            'hours' => $settings['shop_hours'],
            'email' => $settings['shop_email'],
            'address' => $settings['shop_address'],
            'tagline' => $settings['tagline'],
            'description' => $settings['description'],
            'promises' => $settings['promises'],
            'services' => $settings['services'],
            'categories' => $this->flatCategories($this->catalog->categoryTree()),
            'cart_count' => $this->cart->count(),
            'account_name' => (string) (Account::customer()['name'] ?? ''),
            'active' => $active,
            'query' => $query,
            'announcement' => $public['announcement'],
            'social' => $public['social'],
            'footer' => $public['footer'],
            'menus' => $public['menus'],
        ];
    }

    /** @return array{shop_name:string,shop_phone:string,shop_email:string,shop_address:string,shop_hours:string,tagline:string,description:string,promises:list<string>,services:list<array{title:string,text:string}>} */
    private function settings(): array
    {
        try {
            $s = SettingsService::make()->publicSettings();
        } catch (\Throwable $e) {
            Logger::warning('Storefront settings could not be read: ' . $e->getMessage());
            $s = [];
        }
        $name = trim((string) ($s['shop_name'] ?? ''));
        return [
            'shop_name' => $name !== '' ? $name : Strings::get('shop.name'),
            'shop_phone' => trim((string) ($s['shop_phone'] ?? '')),
            'shop_email' => trim((string) ($s['shop_email'] ?? '')),
            'shop_address' => trim((string) ($s['shop_address'] ?? '')),
            'shop_hours' => trim((string) ($s['shop_hours'] ?? '')),
            'tagline' => trim((string) ($s['seo_default_title'] ?? '')) ?: Strings::get('shop.tagline'),
            'description' => trim((string) ($s['seo_default_description'] ?? '')) ?: Strings::get('shop.description'),
            // The owner's own copy once it can be read; the built-in lines only when settings failed to load.
            'promises' => array_key_exists('hero_promises', $s)
                ? $this->rowText((array) $s['hero_promises'], 'text')
                : [Strings::get('service.delivery'), Strings::get('service.cod'), Strings::get('service.returns')],
            'services' => array_key_exists('service_strip', $s)
                ? $this->serviceList((array) $s['service_strip'])
                : [
                    ['title' => 'Cash on delivery', 'text' => 'Pay the courier when the order arrives.'],
                    ['title' => 'Delivery across Bangladesh', 'text' => 'We deliver to every district.'],
                    ['title' => 'Easy returns', 'text' => 'Tell us within 24 hours of delivery.'],
                    ['title' => 'Safe payment', 'text' => 'bKash, Nagad and cash on delivery.'],
                ],
        ];
    }

    /**
     * One column of the owner's rows as plain text; empty cells are skipped.
     * @param array<int,mixed> $rows
     * @return list<string>
     */
    private function rowText(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) {
            $text = is_array($row) ? trim((string) ($row[$key] ?? '')) : '';
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }

    /**
     * @param array<int,mixed> $rows
     * @return list<array{title:string,text:string}>
     */
    private function serviceList(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $text = trim((string) ($row['text'] ?? ''));
            if ($title !== '' || $text !== '') {
                $out[] = ['title' => $title, 'text' => $text];
            }
        }
        return $out;
    }

    /** Appearance data with safe defaults: a broken theme file must never blank the page. */
    private function appearance(): array
    {
        try {
            $a = Appearance::make()->storefront();
            $p = Appearance::make()->publicData();
            return $a + $p + ['announcement' => ['enabled' => false, 'text' => '', 'link' => ''], 'social' => [], 'footer' => ['about' => '', 'copyright' => ''], 'menus' => []];
        } catch (\Throwable $e) {
            Logger::warning('Storefront appearance could not be read: ' . $e->getMessage());
            return ['tokens' => [], 'vars' => [], 'css_url' => '/assets/theme.css', 'version' => '0', 'file_ready' => false, 'preload' => [],
                'variants' => [], 'notices' => [], 'announcement' => ['enabled' => false, 'text' => '', 'link' => ''],
                'social' => [], 'footer' => ['about' => '', 'copyright' => ''], 'menus' => []];
        }
    }

    private function seoTitle(string $shop, string $tagline): string
    {
        $title = $shop . ' · ' . $tagline;
        return mb_strlen($title) <= 60 ? $title : $shop;
    }

    private function websiteLd(array $ctx): array
    {
        return ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $ctx['shop_name'],
            'url' => Html::absolute('/'), 'potentialAction' => ['@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => Html::absolute('/search') . '?q={search_term_string}'],
                'query-input' => 'required name=search_term_string']];
    }

    // ---- home sections ---------------------------------------------------------------------------------------------

    private function section(array $section, array $ctx): string
    {
        $type = (string) $section['type'];
        $d = (array) $section['data'];
        $html = match ($type) {
            'hero' => $this->heroBlock([$section], $ctx),
            'featured_products' => $this->featuredSection($d),
            'category_grid' => $this->categorySection($d),
            'promo_banner' => $this->view->render('sections/promo', [
                'text' => (string) ($d['text'] ?? ''),
                'link' => (string) ($d['link'] ?? ''),
                'image' => $d['image'] ?? null,
            ]),
            'text_block' => $this->view->render('sections/text', [
                'title' => (string) ($d['title'] ?? ''),
                'html' => (string) ($d['html'] ?? ''),
            ]),
            'trust_row' => $this->view->render('sections/trust', [
                'items' => array_map(static fn (array $i): array => [
                    'icon' => Html::icon((string) ($i['icon'] ?? 'truck')),
                    'text' => (string) ($i['text'] ?? ''),
                ], (array) ($d['items'] ?? [])),
            ]),
            default => '',
        };
        return $html;
    }

    /**
     * Consecutive banner sections become one slider: the same markup serves a single banner
     * (the controls hide themselves) or a set the owner can swipe, arrow through or pause.
     * @param array<int,array{data?:array}> $sections
     */
    private function heroBlock(array $sections, array $ctx): string
    {
        $slides = [];
        foreach ($sections as $section) {
            $d = (array) ($section['data'] ?? []);
            $slides[] = [
                'headline' => (string) ($d['headline'] ?? ''),
                'subtitle' => (string) ($d['subtitle'] ?? ''),
                'button_label' => (string) ($d['button_label'] ?? ''),
                'button_link' => (string) ($d['button_link'] ?? ''),
                'image' => $d['image'] ?? null,
            ];
        }
        // The promises are the shop's own words (Appearance, Banner promises); the icons repeat in a fixed order.
        $icons = ['truck', 'wallet', 'return', 'shield'];
        $trust = [];
        foreach (array_slice($ctx['promises'], 0, count($icons)) as $i => $text) {
            $trust[] = ['icon' => Html::icon($icons[$i]), 'text' => $text];
        }
        return $this->view->render('sections/hero', [
            'slides' => $slides,
            'trust' => $trust,
            'prev_label' => Strings::get('banner.prev'),
            'next_label' => Strings::get('banner.next'),
            'pause_label' => Strings::get('banner.pause'),
            'play_label' => Strings::get('banner.play'),
            'icon_prev' => Html::icon('chev-l'),
            'icon_next' => Html::icon('chev-r'),
            'icon_pause' => Html::icon('pause'),
        ]);
    }

    private function featuredSection(array $d): string
    {
        $source = (string) ($d['source'] ?? 'featured');
        $count = max(1, min(12, (int) ($d['count'] ?? 8)));
        $items = match ($source) {
            'newest' => $this->catalog->listProducts(['sort' => 'newest', 'per_page' => $count])['items'],
            'category' => $this->catalog->listProducts(['category_id' => (int) ($d['category_id'] ?? 0), 'per_page' => $count])['items'],
            default => $this->catalog->featured($count),
        };
        if ($items === []) {
            return '';
        }
        return '<section class="section section-products"><div class="container">'
            . Html::sectionHead((string) ($d['title'] ?? ''), '', '/shop', Strings::get('nav.all'))
            . Html::cards($items) . '</div></section>';
    }

    private function categorySection(array $d): string
    {
        $ids = array_map('intval', (array) ($d['category_ids'] ?? []));
        if ($ids === []) {
            return '';
        }
        $tree = $this->catalog->categoryTree();
        $flat = $this->flatCategories($tree);
        $chosen = [];
        foreach ($ids as $id) {
            foreach ($flat as $category) {
                if ((int) $category['id'] === $id) {
                    $chosen[] = $category;
                }
            }
        }
        if ($chosen === []) {
            return '';
        }
        return $this->view->render('sections/categories', [
            'title' => (string) ($d['title'] ?? ''),
            'categories' => array_map(static fn (array $c): array => [
                'name' => $c['name'], 'slug' => $c['slug'], 'count' => Strings::t('search.count', [(int) ($c['product_count'] ?? 0)]),
                'href' => Html::url('category/' . $c['slug']), 'image' => $c['image_url'] ?? null,
            ], $chosen),
        ]);
    }

    // ---- small helpers ---------------------------------------------------------------------------------------------

    private function flatCategories(array $tree): array
    {
        $out = [];
        foreach ($tree as $category) {
            $out[] = ['id' => (int) $category['id'], 'name' => (string) $category['name'], 'slug' => (string) $category['slug'],
                'product_count' => (int) ($category['product_total'] ?? $category['product_count'] ?? 0), 'image_url' => $category['image_url'] ?? null];
            foreach (($category['children'] ?? []) as $child) {
                $out[] = ['id' => (int) $child['id'], 'name' => (string) $child['name'], 'slug' => (string) $child['slug'],
                    'product_count' => (int) ($child['product_count'] ?? 0), 'image_url' => $child['image_url'] ?? null];
            }
        }
        return $out;
    }

    private function findCategory(array $tree, string $slug): ?array
    {
        foreach ($this->flatCategories($tree) as $category) {
            if ($category['slug'] === $slug) {
                return $category;
            }
        }
        return null;
    }

    private function sortOptions(string $current): array
    {
        $map = ['newest' => 'listing.sort_new', 'oldest' => 'listing.sort_oldest', 'name' => 'listing.sort_name',
            'price_asc' => 'listing.sort_price_asc', 'price_desc' => 'listing.sort_price_desc', 'featured' => 'listing.sort_featured'];
        $out = [];
        foreach ($map as $value => $key) {
            $out[] = ['value' => $value, 'label' => Strings::get($key), 'selected' => $value === $current];
        }
        return $out;
    }

    /** The enabled payment methods from the payments group, never a secret. */
    private function paymentMethods(): array
    {
        try {
            return PaymentSettings::default()->publicMethods();
        } catch (\Throwable $e) {
            Logger::warning('Storefront payment settings could not be read: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array<int,array{key:string,label:string,charge:string,charge_text:string,selected:bool}> */
    private function deliveryAreas(): array
    {
        try {
            $raw = (string) SettingsService::make()->raw('delivery_areas');
            $rows = json_decode($raw, true);
        } catch (\Throwable) {
            $rows = null;
        }
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = trim((string) ($row['key'] ?? $row['label'] ?? ''));
            if ($key === '') {
                continue;
            }
            $label = trim((string) ($row['label'] ?? $key));
            $charge = Money::dec(max(0, (int) (Money::cents(is_scalar($row['charge'] ?? null) ? (string) $row['charge'] : '') ?? 0)));
            $out[] = ['key' => $key, 'label' => $label, 'charge' => $charge, 'charge_text' => Format::money($charge)];
        }
        return $out;
    }

    private function deliveryNote(): string
    {
        try {
            $settings = new OrderSettings();
            $charge = $settings->deliveryCharge(0, '');
            return $charge > 0 ? Strings::get('product.delivery_note') : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** @return array{note:string,can_pay:bool,href:string} */
    private function orderPaymentNote(array $order, array $ctx): array
    {
        $method = (string) $order['payment_method'];
        $mode = (string) $order['payment_mode'];
        $paid = (string) $order['payment_status'] === 'paid';
        if ($paid) {
            return ['note' => '', 'can_pay' => false, 'href' => ''];
        }
        if ($method === 'cod') {
            return ['note' => Strings::get('order.cod_note'), 'can_pay' => false, 'href' => ''];
        }
        if ($mode === 'manual') {
            $number = '';
            try {
                $settings = PaymentSettings::default();
                $number = $method === 'nagad' ? trim((string) \App\Settings\SettingsService::make()->raw('nagad_manual_number')) : $settings->manualNumber();
            } catch (\Throwable) {
            }
            $note = $number !== ''
                ? Strings::t('order.manual_send', [Format::money($order['total']), $number]) . ' ' . Strings::get('order.manual_waiting')
                : Strings::get('order.manual_waiting');
            return ['note' => $note, 'can_pay' => false, 'href' => ''];
        }
        return ['note' => Strings::get('order.unpaid_note'), 'can_pay' => true, 'href' => Html::url('order/' . $order['public_token'])];
    }
}

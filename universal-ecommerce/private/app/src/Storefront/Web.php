<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Catalog\Catalog;
use App\Content\Content;
use App\Core\App;
use App\Core\Logger;

/**
 * The storefront front controller: clean URLs, one dispatch, no framework.
 * Unknown routes give the shop's 404; every POST needs the session's CSRF token.
 */
final class Web
{
    public static function handle(): void
    {
        try {
            App::boot();
        } catch (\Throwable $e) {
            Logger::error('Storefront could not boot: ' . $e->getMessage());
            self::plainError(500, Strings::get('error.500_title'), Strings::get('error.500_note'));
            return;
        }
        try {
            Session::start();
            (new self())->dispatch();
        } catch (\Throwable $e) {
            Logger::error('Storefront request failed', ['class' => get_class($e), 'message' => $e->getMessage()]);
            if (!headers_sent()) {
                self::plainError(500, Strings::get('error.500_title'), Strings::get('error.500_note'));
            }
        }
    }

    private function dispatch(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
        $path = '/' . trim(rawurldecode($path), '/');
        if ($path === '/') {
            $path = '/';
        }
        $get = static fn (string $key, string $default = ''): string => is_string($_GET[$key] ?? null) ? trim((string) $_GET[$key]) : $default;
        $shop = Shop::make();

        if ($method === 'POST') {
            if (!Session::csrfValid()) {
                echo $shop->error(419);
                return;
            }
            $this->post($path, $shop);
            return;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            echo $shop->error(404);
            return;
        }

        if ($path === '/robots.txt') {
            $this->text("User-agent: *\nAllow: /\nDisallow: /cart\nDisallow: /checkout\nDisallow: /order/\nSitemap: " . Html::absolute('/sitemap.xml') . "\n");
            return;
        }
        if ($path === '/sitemap.xml') {
            $this->sitemap();
            return;
        }

        if ($path === '/') {
            echo $shop->home();
            return;
        }
        if ($path === '/shop') {
            echo $shop->listing(['mode' => 'all', 'sort' => $get('sort', 'newest'), 'min' => $get('min'), 'max' => $get('max'),
                'in_stock' => $get('in_stock') === '1', 'page' => (int) $get('page', '1')]);
            return;
        }
        if ($path === '/new') {
            echo $shop->listing(['mode' => 'new', 'sort' => 'newest', 'page' => (int) $get('page', '1')]);
            return;
        }
        if ($path === '/sale') {
            echo $shop->listing(['mode' => 'sale', 'sort' => $get('sort', 'newest'), 'page' => (int) $get('page', '1')]);
            return;
        }
        if ($path === '/search') {
            echo $shop->listing(['mode' => 'search', 'q' => mb_substr($get('q'), 0, 80), 'cat' => $get('cat'),
                'sort' => $get('sort', 'newest'), 'min' => $get('min'), 'max' => $get('max'),
                'in_stock' => $get('in_stock') === '1', 'page' => (int) $get('page', '1')]);
            return;
        }
        if (preg_match('~^/category/([a-z0-9-]{1,100})$~', $path, $m) === 1) {
            if ($this->findCategorySlug($m[1]) === null) {
                echo $shop->error(404);
                return;
            }
            echo $shop->listing(['mode' => 'category', 'slug' => $m[1], 'sort' => $get('sort', 'newest'),
                'min' => $get('min'), 'max' => $get('max'), 'in_stock' => $get('in_stock') === '1', 'page' => (int) $get('page', '1')]);
            return;
        }
        if (preg_match('~^/product/([a-z0-9-]{1,100})$~', $path, $m) === 1) {
            $html = $shop->product($m[1]);
            echo $html ?? $shop->error(404);
            return;
        }
        if (preg_match('~^/page/([a-z0-9-]{1,100})$~', $path, $m) === 1) {
            $html = $shop->page($m[1]);
            echo $html ?? $shop->error(404);
            return;
        }
        if (preg_match('~^/order/([a-f0-9]{32})$~', $path, $m) === 1) {
            $result = $get('payment');
            $html = $shop->confirmation($m[1], in_array($result, ['paid', 'failed', 'cancelled', 'pending'], true) ? $result : '');
            echo $html ?? $shop->error(404);
            return;
        }
        if ($path === '/account') {
            if (!Account::signedIn()) {
                self::redirect('/account/login');
                return;
            }
            echo $shop->accountPage();
            return;
        }
        if ($path === '/account/login') {
            if (Account::signedIn()) {
                self::redirect('/account');
                return;
            }
            echo $shop->loginPage(['values' => ['phone' => ''], 'problems' => []]);
            return;
        }
        if ($path === '/account/register') {
            if (Account::signedIn()) {
                self::redirect('/account');
                return;
            }
            echo $shop->registerPage(['values' => ['name' => '', 'phone' => '', 'email' => ''], 'problems' => []]);
            return;
        }
        if ($path === '/cart') {
            echo $shop->cartPage();
            return;
        }
        if ($path === '/checkout') {
            echo $shop->checkoutPage(['values' => $this->checkoutValues(), 'problems' => []]);
            return;
        }
        echo $shop->error(404);
    }

    private function post(string $path, Shop $shop): void
    {
        $cart = Cart::make();
        switch ($path) {
            case '/cart/add':
                $productId = (int) ($_POST['product_id'] ?? 0);
                $variantId = isset($_POST['variant_id']) && $_POST['variant_id'] !== '' ? (int) $_POST['variant_id'] : null;
                $quantity = (int) ($_POST['quantity'] ?? 1);
                $result = $cart->add($productId, $variantId, $quantity);
                Session::flash($result['ok'] ? 'ok' : 'error', $result['message']);
                self::redirect('/cart');
                return;
            case '/cart/update':
                $result = $cart->setQuantity((string) ($_POST['key'] ?? ''), (int) ($_POST['quantity'] ?? 1));
                Session::flash($result['ok'] ? 'ok' : 'warn', $result['message']);
                self::redirect('/cart');
                return;
            case '/cart/remove':
                $cart->remove((string) ($_POST['key'] ?? ''));
                Session::flash('ok', Strings::get('cart.removed'));
                self::redirect('/cart');
                return;
            case '/cart/coupon':
                $result = $cart->applyCoupon((string) ($_POST['code'] ?? ''), $cart->lines()['lines']);
                if ($result['message'] !== '') {
                    Session::flash($result['ok'] ? 'ok' : 'error', $result['message']);
                }
                self::redirect('/cart');
                return;
            case '/cart/coupon/remove':
                $cart->removeCoupon();
                Session::flash('ok', Strings::get('cart.removed'));
                self::redirect('/cart');
                return;
            case '/account/login':
                $result = Account::login($_POST);
                if ($result['ok']) {
                    self::redirect('/account');
                    return;
                }
                echo $shop->loginPage(['values' => $result['values'], 'problems' => $result['problems']]);
                return;
            case '/account/register':
                $result = Account::register($_POST);
                if ($result['ok']) {
                    self::redirect('/account');
                    return;
                }
                echo $shop->registerPage(['values' => $result['values'], 'problems' => $result['problems']]);
                return;
            case '/account/logout':
                Account::logout();
                Session::flash('ok', Strings::get('account.logout'));
                self::redirect('/');
                return;
            case '/checkout':
                $result = Checkout::make()->submit($_POST);
                if (!$result['ok']) {
                    echo $shop->checkoutPage(['values' => $result['values'], 'problems' => $result['problems']]);
                    return;
                }
                if (!empty($result['notice'])) {
                    Session::flash('warn', (string) $result['notice']);
                }
                self::redirect((string) $result['redirect'], 303);
                return;
        }
        echo $shop->error(404);
    }

    private static function redirect(string $path, int $status = 303): never
    {
        header('Location: ' . Html::url($path), true, $status);
        exit;
    }

    private function findCategorySlug(string $slug): ?array
    {
        foreach (Catalog::make()->categoryTree() as $category) {
            if ($category['slug'] === $slug) {
                return $category;
            }
            foreach ($category['children'] as $child) {
                if ($child['slug'] === $slug) {
                    return $child;
                }
            }
        }
        return null;
    }

    private function checkoutValues(): array
    {
        $draft = Session::checkoutDraft();
        $me = Account::customer();
        return [
            'customer_name' => (string) ($draft['customer_name'] ?? '') ?: (string) ($me['name'] ?? ''),
            'phone' => (string) ($draft['phone'] ?? '') ?: (string) ($me['phone'] ?? ''),
            'email' => (string) ($draft['email'] ?? '') ?: (string) ($me['email'] ?? ''),
            'address_line' => (string) ($draft['address_line'] ?? ''),
            'area' => (string) ($draft['area'] ?? ''),
            'district' => (string) ($draft['district'] ?? ''),
            'customer_note' => (string) ($draft['customer_note'] ?? ''),
            'payment_method' => (string) ($draft['payment_method'] ?? ''),
            'payment_sender' => (string) ($draft['payment_sender'] ?? ''),
            'payment_reference' => (string) ($draft['payment_reference'] ?? ''),
        ];
    }

    private function text(string $body): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo $body;
    }

    private function sitemap(): void
    {
        $urls = ['/', '/shop'];
        try {
            foreach (Catalog::make()->categoryTree() as $category) {
                $urls[] = '/category/' . $category['slug'];
                foreach ($category['children'] as $child) {
                    $urls[] = '/category/' . $child['slug'];
                }
            }
            $page = 1;
            do {
                $result = Catalog::make()->listProducts(['per_page' => 100, 'page' => $page]);
                foreach ($result['items'] as $item) {
                    $urls[] = '/product/' . $item['slug'];
                }
                $pages = (int) $result['pagination']['total_pages'];
                $page++;
            } while ($page <= $pages && $page <= 50);
        } catch (\Throwable $e) {
            Logger::warning('Sitemap could not list the catalogue: ' . $e->getMessage());
        }
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $url) {
            echo '  <url><loc>' . Html::e(Html::absolute($url)) . '</loc></url>' . "\n";
        }
        echo '</urlset>' . "\n";
    }

    private static function plainError(int $status, string $title, string $note): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . Html::e($title) . '</title></head><body style="font:16px/1.6 system-ui,sans-serif;margin:0;padding:48px 20px;max-width:40rem">'
            . '<h1 style="font-size:1.5rem">' . Html::e($title) . '</h1><p>' . Html::e($note) . '</p>'
            . '<p><a href="/">' . Html::e(Strings::get('error.back')) . '</a></p></body></html>';
    }
}
